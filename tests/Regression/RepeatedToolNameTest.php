<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

// Some servers repeat the tool's name in later pieces of one streamed call. The
// call keeps every piece of its arguments: what a person is asked, what is
// stored and what the tool receives are the whole arguments.

const REPEATED_NAME_PROVIDERS = ['azure', 'deepseek', 'qwen', 'xai', 'z', 'groq', 'mistral', 'openai', 'openrouter', 'requesty'];

/** @param  array<string, mixed>  $delta */
function repeatedNameChunk(string $provider, array $delta, ?string $finish): string
{
    return 'data: '.json_encode($provider === 'qwen'
        ? ['output' => ['choices' => [['message' => ['role' => 'assistant', ...$delta], 'finish_reason' => $finish]]], 'request_id' => 'r']
        : ['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
}

/**
 * Sends `$messages`; the reply is the call in `$pieces` (null for text only),
 * then text for every further request.
 *
 * @param  list<object>  $messages
 * @param  list<array<string, mixed>>|null  $pieces
 * @return array{events: list<object>, ran: list<string>, requests: int}
 */
function repeatedNameSend(string $provider, array $messages, ?array $pieces, bool $approval): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $requests = 0;
    $ran = [];
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function () use (&$requests, $provider, $pieces) {
        $requests++;
        $body = $requests === 1 && $pieces !== null
            ? implode('', array_map(fn (array $piece): string => repeatedNameChunk($provider, ['tool_calls' => [$piece]], null), $pieces)).repeatedNameChunk($provider, [], 'tool_calls')
            : repeatedNameChunk($provider, ['content' => 'done'], null).repeatedNameChunk($provider, [], 'stop');

        return Http::response($body.($provider === 'qwen' ? '' : "data: [DONE]\n\n"), 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')
        ->using(function (string $to) use (&$ran): string {
            $ran[] = $to;

            return 'ok';
        });
    $events = iterator_to_array(
        Prism::text()->using($provider, 'm')->withTools([$approval ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withMessages($messages)->asStream(),
        false,
    );

    return ['events' => $events, 'ran' => $ran, 'requests' => $requests];
}

it('keeps the whole arguments of a streamed call', function (string $provider, array $pieces, bool $approval): void {
    $pieces = array_map(fn (array $piece): array => [
        'index' => 0,
        ...(isset($piece['id']) ? ['id' => $piece['id']] : []),
        'type' => 'function',
        'function' => array_diff_key($piece, ['id' => true]),
    ], $pieces);
    $go = new UserMessage('go');
    $first = repeatedNameSend($provider, [$go], $pieces, $approval);
    $requests = array_values(array_filter($first['events'], fn (object $event): bool => $event instanceof ToolApprovalRequestEvent));
    $stored = StreamedMessages::fromEvents($first['events'])->all();
    $calls = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolCalls : [], $stored));

    expect(array_map(fn (ToolApprovalRequestEvent $event): array => $event->toolCall->arguments(), $requests))->toBe($approval ? [['to' => 'Ann']] : [])
        ->and(array_map(fn (object $call): array => [$call->name, $call->arguments()], $calls))->toBe([['pay', ['to' => 'Ann']]])
        ->and([$first['ran'], $first['requests']])->toBe($approval ? [[], 1] : [['Ann'], 2]);

    if ($approval) {
        $second = repeatedNameSend($provider, unserialize(serialize([
            $go, ...$stored, new ToolResultMessage([], [new ToolApprovalResponse($requests[0]->approvalId, true)]),
        ])), null, true);

        expect([$second['ran'], $second['requests']])->toBe([['Ann'], 1]);
    }
})->with(REPEATED_NAME_PROVIDERS)->with([
    'the name once' => [[['id' => 'call0000a', 'name' => 'pay', 'arguments' => '{"to":'], ['arguments' => '"Ann"}']]],
    'the name again with empty arguments' => [[['id' => 'call0000a', 'name' => 'pay', 'arguments' => '{"to":"Ann"}'], ['name' => 'pay', 'arguments' => '']]],
    'the name again with the next piece' => [[['id' => 'call0000a', 'name' => 'pay', 'arguments' => '{"to":'], ['name' => 'pay', 'arguments' => '"Ann"}']]],
    'the name and the id again with empty arguments' => [[['id' => 'call0000a', 'name' => 'pay', 'arguments' => '{"to":"Ann"}'], ['id' => 'call0000a', 'name' => 'pay', 'arguments' => '']]],
    'the name and the id again with the next piece' => [[['id' => 'call0000a', 'name' => 'pay', 'arguments' => '{"to":'], ['id' => 'call0000a', 'name' => 'pay', 'arguments' => '"Ann"}']]],
])->with(['a tool that runs by itself' => [false], 'a tool that needs approval' => [true]]);
