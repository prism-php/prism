<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// A streamed tool call is put together from pieces. Each piece belongs to the
// one call its index or its id names; a piece that could belong to another
// call, or to none, fails the stream with `stream_decode_error` before any
// tool runs or is offered for approval. Arguments that are not JSON inside one
// call keep their own code. Read from what is asked, what runs and what is sent.

const STREAMED_PIECES_PROVIDERS = ['azure', 'deepseek', 'qwen', 'xai', 'z', 'groq', 'mistral', 'openai', 'openrouter', 'requesty'];

/** @return array<string, mixed> */
function streamedPiece(?int $index, ?string $id, ?string $name, ?string $arguments): array
{
    return [
        ...($index === null ? [] : ['index' => $index]),
        ...($id === null ? [] : ['id' => $id]),
        'type' => 'function',
        'function' => [...($name === null ? [] : ['name' => $name]), ...($arguments === null ? [] : ['arguments' => $arguments])],
    ];
}

function streamedPiecesChunk(string $provider, array $delta, ?string $finish): string
{
    return 'data: '.json_encode($provider === 'qwen'
        ? ['output' => ['choices' => [['message' => ['role' => 'assistant', ...$delta], 'finish_reason' => $finish]]], 'request_id' => 'r']
        : ['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
}

/**
 * One turn with the pieces in `$chunks`: `pay` needs approval, `mail` runs by itself.
 *
 * @param  list<list<array<string, mixed>>>  $chunks
 * @return array{asked: list<string>, ran: list<string>, error: ?string, requests: int}
 */
function streamedPiecesRun(string $provider, array $chunks): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $done = $provider === 'qwen' ? '' : "data: [DONE]\n\n";
    $requests = 0;
    Http::fake(function () use (&$requests, $provider, $chunks, $done) {
        $requests++;
        $body = '';
        foreach ($requests === 1 ? $chunks : [] as $toolCalls) {
            $body .= streamedPiecesChunk($provider, ['tool_calls' => $toolCalls], null);
        }
        $body .= $requests === 1
            ? streamedPiecesChunk($provider, [], 'tool_calls')
            : streamedPiecesChunk($provider, ['content' => 'done'], null).streamedPiecesChunk($provider, [], 'stop');

        return Http::response($body.$done, 200, ['Content-Type' => 'text/event-stream']);
    });
    $ran = [];
    $tool = function (string $name) use (&$ran) {
        $tool = Tool::as($name)->for('t')->withStringParameter('to', 't')
            ->using(function (string $to = '') use (&$ran, $name): string {
                $ran[] = "{$name}({$to})";

                return 'ok';
            });

        return $name === 'pay' ? $tool->requiresApproval() : $tool;
    };
    $asked = [];
    $error = null;

    try {
        foreach (Prism::text()->using($provider, 'm')->withTools([$tool('pay'), $tool('mail')])->withMaxSteps(3)->withMessages([new UserMessage('go')])->asStream() as $event) {
            if ($event instanceof ToolApprovalRequestEvent) {
                $asked[] = "{$event->toolCall->id} {$event->toolCall->name}(".($event->toolCall->arguments()['to'] ?? '-').')';
            }
        }
    } catch (Throwable $exception) {
        $error = method_exists($exception, 'code') && is_string($exception->code()) ? $exception->code() : $exception::class;
    }

    return ['asked' => $asked, 'ran' => $ran, 'error' => $error, 'requests' => $requests];
}

it('places each streamed tool-call piece in the one call it belongs to', function (string $provider, array $chunks, array $expected): void {
    expect(streamedPiecesRun($provider, $chunks))->toBe($expected);
})->with(STREAMED_PIECES_PROVIDERS)->with([
    'indexed calls, one per chunk' => [
        [[streamedPiece(0, 'call_a', 'pay', '{"to":"Ann"}')], [streamedPiece(1, 'call_b', 'mail', '{"to":"Bob"}')]],
        ['asked' => ['call_a pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1],
    ],
    'two whole calls without an index, one chunk' => [
        [[streamedPiece(null, 'call_a', 'pay', '{"to":"Ann"}'), streamedPiece(null, 'call_b', 'mail', '{"to":"Bob"}')]],
        ['asked' => ['call_a pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1],
    ],
    'two whole calls without an index, one chunk each' => [
        [[streamedPiece(null, 'call_a', 'pay', '{"to":"Ann"}')], [streamedPiece(null, 'call_b', 'mail', '{"to":"Bob"}')]],
        ['asked' => ['call_a pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1],
    ],
    'two calls of one tool without an index' => [
        [[streamedPiece(null, 'call_a', 'mail', '{"to":"Ann"}'), streamedPiece(null, 'call_b', 'mail', '{"to":"Bob"}')]],
        ['asked' => [], 'ran' => ['mail(Ann)', 'mail(Bob)'], 'error' => null, 'requests' => 2],
    ],
    'arguments under an id no named call has' => [
        [[streamedPiece(null, 'call_a', 'pay', '')], [streamedPiece(null, 'call_b', null, '{"to":"Bob"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'a second id at the index of a call' => [
        [[streamedPiece(0, 'call_a', 'pay', '')], [streamedPiece(0, 'call_b', null, '{"to":"Bob"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'an unnamed piece at a new index under the id of another call' => [
        [[streamedPiece(0, 'call_a', 'pay', '')], [streamedPiece(1, 'call_a', null, '{"to":"Bob"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'a piece with neither index nor id after two calls' => [
        [[streamedPiece(null, 'call_a', 'pay', '{"to":'), streamedPiece(null, 'call_b', 'mail', '{"to":"Bob"}')], [streamedPiece(null, null, null, '"Ann"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'an id after a first piece with no id' => [
        [[streamedPiece(0, null, 'pay', '{"to":')], [streamedPiece(0, 'call_a', null, '"Ann"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'another name at the index of a call' => [
        [[streamedPiece(0, 'call_a', 'pay', '{"to":')], [streamedPiece(0, null, 'mail', '"Ann"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'a real id after a first piece whose id is only invisible' => [
        [[streamedPiece(0, "\u{200B}", 'pay', '{"to":')], [streamedPiece(0, 'call_a', null, '"Ann"}')]],
        ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1],
    ],
    'a piece whose id is only invisible continues the call at its index' => [
        [[streamedPiece(0, 'call_a', 'pay', '{"to":')], [streamedPiece(0, "\u{200B}", null, '"Ann"}')]],
        ['asked' => ['call_a pay(Ann)'], 'ran' => [], 'error' => null, 'requests' => 1],
    ],
    'a piece with no id continues the call at its index' => [
        [[streamedPiece(0, 'call_a', 'pay', '{"to":')], [streamedPiece(0, null, null, '"Ann"}')]],
        ['asked' => ['call_a pay(Ann)'], 'ran' => [], 'error' => null, 'requests' => 1],
    ],
    'a piece with the same id continues its call' => [
        [[streamedPiece(0, 'call_a', 'pay', '{"to":')], [streamedPiece(0, 'call_a', null, '"Ann"}')]],
        ['asked' => ['call_a pay(Ann)'], 'ran' => [], 'error' => null, 'requests' => 1],
    ],
    // The call is whole, only its arguments cannot be read: the tool does not
    // run, the model is told so in the next request, and the turn goes on.
    'arguments that are not JSON inside one call' => [
        [[streamedPiece(0, 'call_a', 'mail', '{"to":')]],
        ['asked' => [], 'ran' => [], 'error' => null, 'requests' => 2],
    ],
]);

// How a call was put together stays inside the stream: nothing that is sent,
// yielded or kept afterwards carries it, read as bytes.
it('keeps how a streamed call was put together out of everything it sends and keeps', function (string $provider, array $chunks): void {
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $done = $provider === 'qwen' ? '' : "data: [DONE]\n\n";
    $bodies = [];
    Http::fake(function ($request) use (&$bodies, $provider, $chunks, $done) {
        $bodies[] = $request->body();
        $body = '';
        foreach (count($bodies) === 1 ? $chunks : [] as $toolCalls) {
            $body .= streamedPiecesChunk($provider, ['tool_calls' => $toolCalls], null);
        }
        $body .= count($bodies) === 1
            ? streamedPiecesChunk($provider, [], 'tool_calls')
            : streamedPiecesChunk($provider, ['content' => 'done'], null).streamedPiecesChunk($provider, [], 'stop');

        return Http::response($body.$done, 200, ['Content-Type' => 'text/event-stream']);
    });
    $ran = [];
    $mail = Tool::as('mail')->for('t')->withStringParameter('to', 't')
        ->using(function (string $to) use (&$ran): string {
            $ran[] = "mail({$to})";

            return 'ok';
        });
    $events = iterator_to_array(Prism::text()->using($provider, 'm')->withTools([$mail])->withMaxSteps(3)->withMessages([new UserMessage('go')])->asStream(), false);
    $kept = [
        ...$bodies,
        ...array_map(fn (StreamEvent $event): string => (string) json_encode($event->toArray()), $events),
        serialize($events),
        serialize(StreamedMessages::fromEvents($events)->all()),
    ];

    expect($ran)->toBe(['mail(Ann)'])->and($bodies)->toHaveCount(2)
        ->and(array_values(array_filter($kept, fn (string $bytes): bool => str_contains($bytes, 'first_piece_without_id'))))->toBe([]);
})->with(STREAMED_PIECES_PROVIDERS)->with([
    'a call whose first piece has no id' => [[[streamedPiece(0, null, 'mail', '{"to":')], [streamedPiece(0, null, null, '"Ann"}')]]],
    'a call whose first piece has an id' => [[[streamedPiece(0, 'call_a', 'mail', '{"to":')], [streamedPiece(0, null, null, '"Ann"}')]]],
]);

/**
 * One turn with these pieces, one to a chunk, for two tools that run by themselves.
 *
 * @param  list<array<string, mixed>>  $pieces
 * @return array{caught: ?Throwable, ran: list<string>, requests: int}
 */
function streamedPiecesOneByOne(string $provider, array $pieces): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    $requests = 0;
    Http::fake(function () use (&$requests, $pieces) {
        $requests++;

        return Http::response(
            ($requests === 1
                ? implode('', array_map(fn (array $piece): string => streamedPiecesChunk('openrouter', ['tool_calls' => [$piece]], null), $pieces)).streamedPiecesChunk('openrouter', [], 'tool_calls')
                : streamedPiecesChunk('openrouter', ['content' => 'done'], 'stop'))."data: [DONE]\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        );
    });
    $ran = [];
    $tool = function (string $name) use (&$ran) {
        return Tool::as($name)->for('t')->withStringParameter('to', 't')
            ->using(function (string $to) use (&$ran, $name): string {
                $ran[] = "{$name}({$to})";

                return 'ok';
            });
    };
    $caught = null;

    try {
        iterator_to_array(Prism::text()->using($provider, 'm')->withTools([$tool('pay'), $tool('mail')])->withMaxSteps(3)->withMessages([new UserMessage('go')])->asStream(), false);
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    return ['caught' => $caught, 'ran' => $ran, 'requests' => $requests];
}

// A piece no call can hold fails the stream with its code on every joiner,
// including those that read a call's place from the piece itself.
it('fails the stream with its code for a streamed piece no call can hold', function (string $provider): void {
    ['caught' => $caught, 'ran' => $ran, 'requests' => $requests] = streamedPiecesOneByOne($provider, [streamedPiece(null, 'call_a', 'pay', ''), streamedPiece(null, 'call_b', null, '{"to":"Bob"}')]);

    expect($caught)->toBeInstanceOf(PrismStreamDecodeException::class)
        ->and($caught instanceof PrismStreamDecodeException ? $caught->code() : null)->toBe('stream_decode_error')
        ->and($ran)->toBe([])
        ->and($requests)->toBe(1);
})->with(['openrouter', 'requesty']);

it('runs the tool when every streamed piece names its call', function (string $provider): void {
    expect(streamedPiecesOneByOne($provider, [streamedPiece(null, 'call_a', 'pay', ''), streamedPiece(null, 'call_a', null, '{"to":"Bob"}')]))
        ->toBe(['caught' => null, 'ran' => ['pay(Bob)'], 'requests' => 2]);
})->with(['openrouter', 'requesty']);
