<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A telemetry listener reads the messages of a request when it starts. It gets
 * what the application gave, also while a call of the conversation waits for
 * its result, and only when content is captured. Every row reads what the
 * listener got, what ran and what was sent.
 */

/** @return list<object> two calls of one tool, the first waiting with a yes, the second with this many results, no two alike */
function waitingMessages(int $results = 1): array
{
    return [
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'Bob']), new ToolCall('call_2', 'pay', ['to' => 'Ann'])], [], [new ToolApprovalRequest('apr_1', 'call_1')]),
        new ToolResultMessage(array_map(fn (string $text): ToolResult => new ToolResult('call_2', 'pay', ['to' => 'Ann'], $text), array_slice(['PAID_Ann', 'PAID_Ann_AGAIN'], 0, $results))),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

/** @param  array<int, object>  $messages */
function waitingContent(array $messages): string
{
    return (string) json_encode(array_map(fn (object $message): array => $message->toArray(), $messages));
}

/**
 * @param  list<object>  $messages
 * @return array{read: list<?string>, reported: int, ran: list<string>, sent: int, code: ?string}
 */
function waitingSend(string $provider, string $mode, array $messages): array
{
    config()->set('prism.telemetry.enabled', true);
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.ollama.url', 'http://localhost:11434');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    $read = $ran = [];
    $sent = 0;
    $code = null;
    $exceptions = Exceptions::fake();
    // Read as a listener that writes the messages on a trace reads them.
    Event::listen(GenerationStarted::class, function (GenerationStarted $event) use (&$read): void {
        $read[] = $event->request === null ? null : waitingContent($event->request->messages());
    });
    Http::fake(function () use (&$sent, $provider, $mode) {
        $sent++;
        $reply = $provider === 'ollama'
            ? ['model' => 'm', 'created_at' => '2026-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => '{"a":"done"}'], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"a":"done"}']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];

        return Http::response(($mode === 'stream' && $provider !== 'ollama' ? 'data: ' : '').json_encode($reply)."\n\n", 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval();
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using($provider, 'm')->withTools([$tool])->withMessages($messages);

    try {
        match ($mode) {
            'structured' => $pending->asStructured(),
            'stream' => iterator_to_array($pending->asStream(), false),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['read' => $read, 'reported' => count($exceptions->reported()), 'ran' => $ran, 'sent' => $sent, 'code' => $code];
}

dataset('waiting sends', [
    'gemini, text' => ['gemini', 'text'],
    'gemini, structured' => ['gemini', 'structured'],
    'gemini, stream' => ['gemini', 'stream'],
    'vertex, text' => ['vertex', 'text'],
    'vertex, structured' => ['vertex', 'structured'],
    'vertex, stream' => ['vertex', 'stream'],
    'ollama, text' => ['ollama', 'text'],
    'ollama, stream' => ['ollama', 'stream'],
]);

it('gives a listener the messages of a waiting conversation as they are stored, and nothing more', function (string $provider, string $mode): void {
    config()->set('prism.telemetry.capture_content', true);
    $messages = waitingMessages();

    expect(waitingSend($provider, $mode, $messages))->toBe([
        'read' => [waitingContent($messages)], 'reported' => 0, 'ran' => ['Bob'], 'sent' => 1, 'code' => null,
    ]);
})->with('waiting sends');

it('gives a listener no messages unless content is captured', function (string $provider, string $mode): void {
    expect(waitingSend($provider, $mode, waitingMessages()))->toBe(['read' => [null], 'reported' => 0, 'ran' => ['Bob'], 'sent' => 1, 'code' => null]);
})->with('waiting sends');

it('gives a listener the messages of a conversation that is refused', function (string $provider, string $mode): void {
    config()->set('prism.telemetry.capture_content', true);
    $messages = waitingMessages(2);

    expect(waitingSend($provider, $mode, $messages))->toBe([
        'read' => [waitingContent($messages)], 'reported' => 0, 'ran' => [], 'sent' => 0, 'code' => 'duplicate_tool_call_id',
    ]);
})->with('waiting sends');
