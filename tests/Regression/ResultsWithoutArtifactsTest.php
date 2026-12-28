<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// What v0.99.10 wrote for new ToolResult('call_1', 'find', ['q' => 'a'], 'find said 1')
// and for new ToolResult('fc_1', 'find', ['q' => 'a'], 'find said 1', 'call_1').
// A result had no artifacts then.
const WITHOUT_ARTIFACTS = [
    'chat' => 'O:35:"Prism\Prism\ValueObjects\ToolResult":5:{s:10:"toolCallId";s:6:"call_1";s:8:"toolName";s:4:"find";s:4:"args";a:1:{s:1:"q";s:1:"a";}s:6:"result";s:11:"find said 1";s:16:"toolCallResultId";N;}',
    'responses' => 'O:35:"Prism\Prism\ValueObjects\ToolResult":5:{s:10:"toolCallId";s:4:"fc_1";s:8:"toolName";s:4:"find";s:4:"args";a:1:{s:1:"q";s:1:"a";}s:6:"result";s:11:"find said 1";s:16:"toolCallResultId";s:6:"call_1";}',
];

/** @return array<string, mixed> the reply that ends the conversation */
function withoutArtifactsReply(string $format): array
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    return match ($format) {
        'anthropic' => ['id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage, 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'done']]],
        'responses' => ['id' => 'resp_9', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]]],
        'chat' => ['id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1], 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'done']]]],
    };
}

it('sends a stored result that has no artifacts like one with an empty list of them', function (string $format, string $state): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $format) {
        $bodies[] = $request->body();

        return Http::response(withoutArtifactsReply($format));
    });

    $text = WITHOUT_ARTIFACTS[$format === 'responses' && $state !== 'without a call id' ? 'responses' : 'chat'];
    $text = $state === 'of a call without arguments' ? str_replace('a:1:{s:1:"q";s:1:"a";}', 'a:0:{}', $text) : $text;
    $stored = unserialize($text, ['allowed_classes' => [ToolResult::class]]);
    $today = new ToolResult($stored->toolCallId, $stored->toolName, $stored->args, $stored->result, $stored->toolCallResultId);
    $call = new AssistantMessage('', [new ToolCall($stored->toolCallId, 'find', $stored->args, $stored->toolCallResultId)]);
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q', false)->using(fn (?string $q = null): string => 'found');
    $seen = [];

    foreach ([$today, $stored] as $result) {
        $sent = count($bodies);
        $thrown = null;
        $messages = [new UserMessage('go'), $call, ...match ($state) {
            'after a later turn' => [new UserMessage('and now'), new AssistantMessage('one moment'), new ToolResultMessage([$result])],
            default => [new ToolResultMessage([$result])],
        }, new UserMessage('next')];

        try {
            Prism::text()->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$find])->withMessages($messages)->asText();
        } catch (Throwable $exception) {
            $thrown = class_basename($exception).': '.$exception->getMessage();
        }

        $body = count($bodies) > $sent ? $bodies[count($bodies) - 1] : '';
        $seen[] = ['sent' => count($bodies) - $sent, 'texts' => substr_count((string) $body, 'find said 1'), 'same' => $body !== '' && $body === $bodies[0], 'thrown' => $thrown];
    }

    $wanted = ['sent' => 1, 'texts' => 1, 'same' => true, 'thrown' => null];

    expect(property_exists($stored, 'artifacts') && ! array_key_exists('artifacts', get_object_vars($stored)))->toBeTrue('the stored result has artifacts')
        ->and($seen[0])->toBe($wanted, 'with artifacts: '.json_encode($seen[0]))
        ->and($seen[1])->toBe($wanted, (string) json_encode($seen[1]));
})->with([
    'chat, of a call without arguments' => ['chat', 'of a call without arguments'],
    'responses, of a call without arguments' => ['responses', 'of a call without arguments'],
    'anthropic, of a call without arguments' => ['anthropic', 'of a call without arguments'],
    'chat, after a later turn' => ['chat', 'after a later turn'],
    'responses, after a later turn' => ['responses', 'after a later turn'],
    'anthropic, after a later turn' => ['anthropic', 'after a later turn'],
    'responses, without a call id' => ['responses', 'without a call id'],
]);
