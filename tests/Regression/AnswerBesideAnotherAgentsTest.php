<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

// One list of answers can hold those of another agent, under ids that no
// question here has.

/** @return array{list<string>, int, ?string, bool} what ran, how many requests went out, what was thrown, and whether the model reads the result */
function besideAnotherAgentsSend(string $format, Closure $answer): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = $ran = [];
    $thrown = null;
    Http::fake(function ($request) use (&$bodies, $format) {
        $bodies[] = $request->body();

        return Http::response($format === 'anthropic'
            ? ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
            : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });

    try {
        Prism::text()->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$pay])->withMaxSteps(2)->withMessages([
            new UserMessage('GO'),
            new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Bob'])], [], [new ToolApprovalRequest('apr_1', 'c1')]),
            new ToolResultMessage([], [$answer(), new ToolApprovalResponse('apr_1', true)]),
        ])->asText();
    } catch (Throwable $exception) {
        $thrown = $exception::class;
    }

    return [$ran, count($bodies), $thrown, str_contains($bodies[0] ?? '', 'PAID Bob')];
}

// A denial whose reason is this text cannot be told from an answer that is not
// clear, once it was read back from storage. It counts as one.
it('runs no call beside a denial for another agent whose reason says that it was not clear', function (string $format, string $reason, array $wanted): void {
    $seen = besideAnotherAgentsSend($format, fn (): ToolApprovalResponse => new ToolApprovalResponse('agent_b_1', false, $reason));

    expect($seen)->toBe($wanted, (string) json_encode($seen));
})->with(['anthropic', 'chat'])->with([
    'the same text' => ['Not approved: the stored answer was not a clear yes.', [[], 1, null, false]],
    'another text' => ['Not today.', [['Bob'], 1, null, true]],
]);

// This file has strict types, so the value arrives as it is written here.
it('runs an approved call once beside a clear number for another agent, from a file with strict types', function (string $format, int|string $value): void {
    $seen = besideAnotherAgentsSend($format, fn (): ToolApprovalResponse => new ToolApprovalResponse('agent_b_1', $value));

    expect($seen)->toBe([['Bob'], 1, null, true], (string) json_encode($seen));
})->with(['anthropic', 'chat'])->with(['1' => [1], 'the text 1' => ['1'], '0' => [0], 'the text 0' => ['0']]);
