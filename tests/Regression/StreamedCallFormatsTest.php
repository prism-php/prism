<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

// Streamed tool calls in the OpenAI Responses, Anthropic Messages and Ollama
// formats. Each piece of a call belongs to exactly one call, no call is lost,
// and every call that is asked about or runs is a call of the stored message,
// with the same arguments. A stream that breaks this fails with
// `stream_decode_error` before any tool runs or is offered for approval.
// Read from what is asked, what runs, what is sent and what is stored.

/** @param list<array<string, mixed>> $events */
function streamedFormatSse(array $events): string
{
    $out = '';
    foreach ($events as $event) {
        $out .= 'event: '.$event['type']."\n".'data: '.json_encode($event)."\n\n";
    }

    return $out;
}

/** @param list<array<string, mixed>> $events */
function streamedFormatResponses(array $events): string
{
    $items = array_values(array_map(fn (array $event): array => $event['item'], array_filter($events, fn (array $event): bool => $event['type'] === 'response.output_item.done')));

    return streamedFormatSse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'status' => 'in_progress', 'output' => []]],
        ...$events,
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'status' => 'completed', 'output' => $items, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
    ]);
}

/** @param list<array<string, mixed>> $blocks */
function streamedFormatAnthropic(array $blocks, string $stop = 'tool_use'): string
{
    return streamedFormatSse([
        ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ...$blocks,
        ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]);
}

/** @param list<list<array<string, mixed>>> $chunks */
function streamedFormatOllama(array $chunks): string
{
    $out = '';
    foreach ($chunks as $calls) {
        $out .= json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $calls], 'done' => false])."\n";
    }

    return $out.json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
}

function streamedFormatDone(string $format): string
{
    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]];

    return match ($format) {
        'responses' => streamedFormatResponses([
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$message, 'status' => 'in_progress', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
        ]),
        'anthropic' => streamedFormatAnthropic([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
        ], 'end_turn'),
        default => json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'done'], 'done' => false])."\n"
            .json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1])."\n",
    };
}

/** @return array<string, array<string, mixed>> */
function streamedFormatResponsesPieces(): array
{
    return [
        'added' => fn (int $index, string $item, string $call, string $name): array => ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => ['id' => $item, 'type' => 'function_call', 'status' => 'in_progress', 'arguments' => '', 'call_id' => $call, 'name' => $name]],
        'delta' => fn (?int $index, string $item, string $delta): array => ['type' => 'response.function_call_arguments.delta', 'item_id' => $item, ...($index === null ? [] : ['output_index' => $index]), 'delta' => $delta],
        'done' => fn (int $index, string $item, string $arguments): array => ['type' => 'response.function_call_arguments.done', 'item_id' => $item, 'output_index' => $index, 'arguments' => $arguments],
        'finished' => fn (int $index, string $item, string $call, string $name, ?string $arguments): array => ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => ['id' => $item, 'type' => 'function_call', 'status' => 'completed', 'call_id' => $call, 'name' => $name, ...($arguments === null ? [] : ['arguments' => $arguments])]],
    ];
}

/**
 * A tool start; an empty array is sent as `{}`, `'[]'` as an empty list, anything else as given.
 *
 * @return array<string, mixed>
 */
function streamedFormatToolStart(int $index, string $id, string $name, mixed $input = []): array
{
    return ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => is_array($input) && $input !== [] ? (object) $input : $input]];
}

/** @return array<string, mixed> */
function streamedFormatInput(int $index, string $json): array
{
    return ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $json]];
}

/** @return array<string, mixed> */
function streamedFormatStop(int $index): array
{
    return ['type' => 'content_block_stop', 'index' => $index];
}

/** @return array<string, mixed> */
function streamedFormatOllamaCall(?int $index, string $name, string $to): array
{
    return ['function' => [...($index === null ? [] : ['index' => $index]), 'name' => $name, 'arguments' => ['to' => $to]]];
}

/**
 * One turn with the reply `$first`: `pay` needs approval unless `$gated` is false, `mail` runs by itself.
 *
 * @return array{asked: list<string>, ran: list<string>, error: ?string, requests: int, events: list<StreamEvent>}
 */
function streamedFormatRun(string $format, string $first, bool $gated = true): array
{
    $provider = $format === 'responses' ? 'openai' : $format;
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.ollama.url', 'http://localhost:11434');
    $requests = 0;
    Http::fake(function () use (&$requests, $first, $format) {
        $requests++;

        return Http::response($requests === 1 ? $first : streamedFormatDone($format), 200, ['Content-Type' => $format === 'ollama' ? 'application/x-ndjson' : 'text/event-stream']);
    });
    $ran = [];
    $tool = function (string $name) use (&$ran, $gated) {
        $tool = Tool::as($name)->for('t')->withStringParameter('to', 't')
            ->using(function (string $to) use (&$ran, $name): string {
                $ran[] = "{$name}({$to})";

                return 'ok';
            });

        return $name === 'pay' && $gated ? $tool->requiresApproval() : $tool;
    };
    $asked = [];
    $events = [];
    $error = null;

    try {
        foreach (Prism::text()->using($provider, 'm')->withTools([$tool('pay'), $tool('mail')])->withMaxSteps(3)->withMessages([new UserMessage('go')])->asStream() as $event) {
            $events[] = $event;
            if ($event instanceof ToolApprovalRequestEvent) {
                $asked[] = "{$event->toolCall->name}(".($event->toolCall->arguments()['to'] ?? '-').')';
            }
        }
    } catch (Throwable $exception) {
        $error = method_exists($exception, 'code') && is_string($exception->code()) ? $exception->code() : $exception::class;
    }

    return ['asked' => $asked, 'ran' => $ran, 'error' => $error, 'requests' => $requests, 'events' => $events];
}

/**
 * The calls of the stored first assistant message, as `name(to)`, and, where the
 * format keeps provider blocks, each stored tool block's input the same way.
 *
 * @param  list<StreamEvent>  $events
 * @return array{calls: list<string>, blocks: list<string>}
 */
function streamedFormatStored(array $events): array
{
    $message = array_values(array_filter(StreamedMessages::fromEvents($events)->all(), fn (Message $message): bool => $message instanceof AssistantMessage))[0] ?? null;
    $blocks = is_array($message?->additionalContent['content_blocks'] ?? null) ? $message->additionalContent['content_blocks'] : [];

    return [
        'calls' => array_map(fn ($call): string => "{$call->name}(".($call->arguments()['to'] ?? '-').')', $message === null ? [] : $message->toolCalls),
        'blocks' => array_values(array_map(fn (array $block): string => ($block['name'] ?? '-').'('.(((array) ($block['input'] ?? []))['to'] ?? '-').')', array_filter($blocks, fn ($block): bool => is_array($block) && ($block['type'] ?? null) === 'tool_use'))),
    ];
}

/** @return array<string, array{0: string, 1: string, 2: bool, 3: array<string, mixed>}> */
function streamedFormatRows(): array
{
    ['added' => $added, 'delta' => $delta, 'done' => $done, 'finished' => $finished] = streamedFormatResponsesPieces();
    $ann = '{"to":"Ann"}';
    $bob = '{"to":"Bob"}';
    $refused = ['asked' => [], 'ran' => [], 'error' => 'stream_decode_error', 'requests' => 1];

    return [
        'responses: two calls, each at its own index' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $delta(0, 'fc_a', $ann), $done(0, 'fc_a', $ann), $finished(0, 'fc_a', 'call_a', 'pay', $ann),
            $added(1, 'fc_b', 'call_b', 'mail'), $delta(1, 'fc_b', $bob), $done(1, 'fc_b', $bob), $finished(1, 'fc_b', 'call_b', 'mail', $bob),
        ]), true, ['asked' => ['pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)', 'mail(Bob)'], 'blocks' => []]]],
        'responses: arguments under another item at a call\'s index' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $added(1, 'fc_b', 'call_b', 'mail'), $delta(0, 'fc_b', $bob), $delta(1, 'fc_b', $bob),
            $finished(0, 'fc_a', 'call_a', 'pay', null), $finished(1, 'fc_b', 'call_b', 'mail', null),
        ]), true, $refused],
        'responses: arguments under another item at a call\'s index, finished items carrying their arguments' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $added(1, 'fc_b', 'call_b', 'mail'), $delta(0, 'fc_b', $bob), $delta(1, 'fc_b', $bob),
            $finished(0, 'fc_a', 'call_a', 'pay', $ann), $finished(1, 'fc_b', 'call_b', 'mail', $bob),
        ]), true, $refused],
        'responses: a finished item at a call\'s index with another call id' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $delta(0, 'fc_a', $ann), $added(1, 'fc_b', 'call_b', 'mail'), $delta(1, 'fc_b', $bob),
            $finished(0, 'fc_a', 'call_x', 'pay', $ann), $finished(1, 'fc_b', 'call_b', 'mail', $bob),
        ]), true, $refused],
        'responses: a second item added at a call\'s index, another name' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $delta(0, 'fc_a', $ann), $added(0, 'fc_b', 'call_b', 'mail'), $finished(0, 'fc_a', 'call_a', 'pay', null),
        ]), true, $refused],
        'responses: a second item added at a call\'s index, the same name' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $delta(0, 'fc_a', $ann), $added(0, 'fc_b', 'call_b', 'pay'), $finished(0, 'fc_a', 'call_a', 'pay', null),
        ]), true, $refused],
        'responses: finished arguments for another item at a call\'s index' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $delta(0, 'fc_a', $ann), $added(1, 'fc_b', 'call_b', 'mail'), $delta(1, 'fc_b', $bob),
            $done(0, 'fc_b', $bob), $finished(0, 'fc_a', 'call_a', 'pay', null), $finished(1, 'fc_b', 'call_b', 'mail', null),
        ]), true, $refused],
        'responses: a finished item whose arguments differ from its call' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $delta(0, 'fc_a', $ann), $finished(0, 'fc_a', 'call_a', 'pay', '{"to":"Eve"}'),
        ]), true, $refused],
        'responses: arguments by item id only' => ['responses', streamedFormatResponses([
            $added(0, 'fc_a', 'call_a', 'pay'), $added(1, 'fc_b', 'call_b', 'mail'), $delta(null, 'fc_b', $bob), $delta(null, 'fc_a', $ann),
            $finished(0, 'fc_a', 'call_a', 'pay', null), $finished(1, 'fc_b', 'call_b', 'mail', null),
        ]), true, ['asked' => ['pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)', 'mail(Bob)'], 'blocks' => []]]],

        'anthropic: two calls, each at its own index' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatStop(0),
            streamedFormatToolStart(1, 'toolu_b', 'mail'), streamedFormatInput(1, $bob), streamedFormatStop(1),
        ]), true, ['asked' => ['pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)', 'mail(Bob)'], 'blocks' => ['pay(Ann)', 'mail(Bob)']]]],
        'anthropic: two calls, each at its own index, pay without approval' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatStop(0),
            streamedFormatToolStart(1, 'toolu_b', 'mail'), streamedFormatInput(1, $bob), streamedFormatStop(1),
        ]), false, ['asked' => [], 'ran' => ['pay(Ann)', 'mail(Bob)'], 'error' => null, 'requests' => 2, 'stored' => ['calls' => ['pay(Ann)', 'mail(Bob)'], 'blocks' => ['pay(Ann)', 'mail(Bob)']]]],
        ...array_merge(...array_map(fn (bool $gated): array => [
            'anthropic: input at an index no block has'.($gated ? '' : ', pay without approval') => ['anthropic', streamedFormatAnthropic([
                streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(5, $bob), streamedFormatStop(0),
            ]), $gated, $refused],
            'anthropic: each call\'s input at the other call\'s index'.($gated ? '' : ', pay without approval') => ['anthropic', streamedFormatAnthropic([
                streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(1, $bob), streamedFormatStop(0),
                streamedFormatToolStart(1, 'toolu_b', 'mail'), streamedFormatInput(0, $ann), streamedFormatStop(1),
            ]), $gated, $refused],
            'anthropic: a second tool start at a used index'.($gated ? '' : ', pay without approval') => ['anthropic', streamedFormatAnthropic([
                streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatToolStart(0, 'toolu_b', 'mail'), streamedFormatInput(0, $bob), streamedFormatStop(0),
            ]), $gated, $refused],
            'anthropic: input at a closed block\'s index while another block is open'.($gated ? '' : ', pay without approval') => ['anthropic', streamedFormatAnthropic([
                streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatStop(0),
                streamedFormatToolStart(1, 'toolu_b', 'mail'), streamedFormatInput(0, $bob), streamedFormatStop(1),
            ]), $gated, $refused],
        ], [true, false])),
        'anthropic: a tool start that carries its input, and no pieces' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay', ['to' => 'Eve']), streamedFormatStop(0),
        ]), true, ['asked' => ['pay(Eve)'], 'ran' => [], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Eve)'], 'blocks' => ['pay(Eve)']]]],
        'anthropic: a tool start that carries its input, then pieces' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay', ['to' => 'Eve']), streamedFormatInput(0, $ann), streamedFormatStop(0),
        ]), true, $refused],
        'anthropic: a tool start that carries its input, then a piece of only whitespace' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay', ['to' => 'Eve']), streamedFormatInput(0, ' '), streamedFormatStop(0),
        ]), true, $refused],
        'anthropic: a tool start that carries its input, then an empty piece' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay', ['to' => 'Eve']), streamedFormatInput(0, ''), streamedFormatStop(0),
        ]), true, ['asked' => ['pay(Eve)'], 'ran' => [], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Eve)'], 'blocks' => ['pay(Eve)']]]],
        'anthropic: a tool start whose input is an empty string, then pieces' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay', ''), streamedFormatInput(0, $ann), streamedFormatStop(0),
        ]), true, ['asked' => ['pay(Ann)'], 'ran' => [], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)'], 'blocks' => ['pay(Ann)']]]],
        'anthropic: a tool start whose input is an empty list, then pieces' => ['anthropic', str_replace('"input":{}', '"input":[]', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatStop(0),
        ])), true, ['asked' => ['pay(Ann)'], 'ran' => [], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)'], 'blocks' => ['pay(Ann)']]]],
        'anthropic: a tool start that carries its input, then an empty piece, then text' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay', ['to' => 'Eve']), streamedFormatInput(0, ''), streamedFormatInput(0, $ann), streamedFormatStop(0),
        ]), true, $refused],
        'anthropic: input after its block has closed' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatStop(0), streamedFormatInput(0, '{"to":"Eve"}'),
        ]), true, $refused],
        'anthropic: text at a tool block\'s index' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Eve']], streamedFormatStop(0),
        ]), true, $refused],
        'anthropic: text at a closed tool block\'s index' => ['anthropic', streamedFormatAnthropic([
            streamedFormatToolStart(0, 'toolu_a', 'pay'), streamedFormatInput(0, $ann), streamedFormatStop(0), ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Eve']],
        ]), true, $refused],

        'ollama: two whole calls, each at its own index' => ['ollama', streamedFormatOllama([[streamedFormatOllamaCall(0, 'pay', 'Ann')], [streamedFormatOllamaCall(1, 'mail', 'Bob')]]), true,
            ['asked' => ['pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)', 'mail(Bob)'], 'blocks' => []]]],
        'ollama: a second whole call at a used index, the call needing approval first' => ['ollama', streamedFormatOllama([[streamedFormatOllamaCall(0, 'pay', 'Ann')], [streamedFormatOllamaCall(0, 'mail', 'Bob')]]), true, $refused],
        'ollama: a second whole call at a used index, the call needing approval second' => ['ollama', streamedFormatOllama([[streamedFormatOllamaCall(0, 'mail', 'Bob')], [streamedFormatOllamaCall(0, 'pay', 'Ann')]]), true, $refused],
        'ollama: a whole call without an index follows the calls before it' => ['ollama', streamedFormatOllama([[streamedFormatOllamaCall(0, 'pay', 'Ann')], [streamedFormatOllamaCall(null, 'mail', 'Bob')]]), true,
            ['asked' => ['pay(Ann)'], 'ran' => ['mail(Bob)'], 'error' => null, 'requests' => 1, 'stored' => ['calls' => ['pay(Ann)', 'mail(Bob)'], 'blocks' => []]]],
    ];
}

it('places each streamed call of these formats in exactly one call, and stores every call that is asked about or runs', function (string $format, string $first, bool $gated, array $expected): void {
    $run = streamedFormatRun($format, $first, $gated);
    $seen = ['asked' => $run['asked'], 'ran' => $run['ran'], 'error' => $run['error'], 'requests' => $run['requests']];
    if (array_key_exists('stored', $expected)) {
        $seen['stored'] = streamedFormatStored($run['events']);
    }

    expect($seen)->toBe($expected);
})->with(streamedFormatRows());

// On a clean stream the stored call, and the stored provider block where the
// format keeps one, carry exactly the arguments that were asked about and ran,
// compared in their serialised form.
it('stores exactly the arguments a streamed call was asked about and ran with', function (string $format, string $first): void {
    $run = streamedFormatRun($format, $first, false);
    $used = [];
    foreach ($run['events'] as $event) {
        if ($event instanceof ToolResultEvent) {
            $used[$event->toolResult->toolCallId] = $event->toolResult->args;
        }
    }
    $message = array_values(array_filter(StreamedMessages::fromEvents($run['events'])->all(), fn (Message $message): bool => $message instanceof AssistantMessage))[0] ?? null;
    $stored = [];
    foreach ($message === null ? [] : $message->toolCalls as $call) {
        $stored[$call->id] = $call->arguments();
    }
    $blocks = [];
    foreach (is_array($message?->additionalContent['content_blocks'] ?? null) ? $message->additionalContent['content_blocks'] : [] as $block) {
        if (is_array($block) && ($block['type'] ?? null) === 'tool_use') {
            $blocks[$block['id']] = (array) ($block['input'] ?? []);
        }
    }

    expect($run['error'])->toBeNull()
        ->and($used)->toHaveCount(2)
        ->and(serialize($stored))->toBe(serialize($used))
        ->and($format !== 'anthropic' || serialize($blocks) === serialize($used))->toBeTrue();
})->with([
    'responses' => ['responses', streamedFormatRows()['responses: two calls, each at its own index'][1]],
    'anthropic' => ['anthropic', streamedFormatRows()['anthropic: two calls, each at its own index'][1]],
]);

// Two calls to the same tool in one Gemini or Vertex reply are two calls: a
// person who approves one of them runs that one, once, and never the other.
it('runs only the approved one of two calls to one tool in a Gemini or Vertex reply', function (string $provider, string $form, string $approve): void {
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.vertex.credentials_path');
    $reply = fn (array $parts): string => (string) json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => $parts], 'finishReason' => 'STOP', 'index' => 0]], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]);
    $requests = 0;
    Http::fake(function () use (&$requests, $reply, $form) {
        $requests++;

        return Http::response($requests === 1
            ? $reply([['functionCall' => ['id' => 'call_a', 'name' => 'pay', 'args' => ['to' => 'Ann']]], ['functionCall' => ['id' => 'call_b', 'name' => 'pay', 'args' => ['to' => 'Bob']]]])
            : $reply([['text' => $form === 'structured' ? '{"a":"x"}' : 'done']]), 200, ['Content-Type' => 'application/json']);
    });
    $ran = [];
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')
        ->using(function (string $to) use (&$ran): string {
            $ran[] = "pay({$to})";

            return 'ok';
        })->requiresApproval();
    $send = function (array $messages) use ($provider, $form, $pay): array {
        $request = ($form === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
            ->using($provider, 'm')->withTools([$pay])->withMaxSteps(3)->withMessages($messages);

        return $form === 'structured' ? $request->asStructured()->steps->last()->messages : $request->asText()->messages->all();
    };
    $held = $send([new UserMessage('go')]);
    $asked = [];
    foreach ($held as $message) {
        foreach ($message->toolApprovalRequests ?? [] as $request) {
            $asked[] = $request->approvalId;
        }
    }
    $chosen = $approve === 'first' ? 0 : count($asked) - 1;
    $send([...$held, new ToolResultMessage([], array_map(fn (string $id, int $i): ToolApprovalResponse => new ToolApprovalResponse($id, $i === $chosen), $asked, array_keys($asked)))]);

    expect($asked)->toHaveCount(2)
        ->and($ran)->toBe([$approve === 'first' ? 'pay(Ann)' : 'pay(Bob)']);
})->with(['gemini', 'vertex'])->with(['text', 'structured'])->with(['first', 'last']);
