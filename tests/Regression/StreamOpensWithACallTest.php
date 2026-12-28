<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;

// Anthropic opens a streamed reply with an empty message and sends its content
// in blocks after it. A server can also copy the reply into the opening message:
// the blocks count then. A tool call that stands only in the opening message
// fails the stream before a tool runs or a person is asked. Calls are counted
// by id within one opening message; those without an id are counted together.
// Judged on the events an app gets, on what ran and on what was sent.

/** @return array<string, mixed> */
function openingCall(string $to, ?string $id): array
{
    return ['type' => 'tool_use', ...($id === null ? [] : ['id' => $id]), 'name' => 'pay', 'input' => ['to' => $to]];
}

/**
 * One streamed reply. A block is a text, a call, or a fallback to another model.
 *
 * @param  list<array<string, mixed>>  $opening  the content of the opening message
 * @param  list<array<string, mixed>>  $blocks  the content that comes in blocks
 * @param  int  $times  how often the opening message is sent
 * @param  bool  $closed  whether the last block is closed
 */
function openingReply(array $opening, array $blocks, string $stop, int $times = 1, bool $closed = true): string
{
    $events = array_fill(0, $times, ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $opening, 'stop_reason' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 1]]]);

    foreach ($blocks as $index => $block) {
        $delta = match ($block['type']) {
            'text' => ['type' => 'text_delta', 'text' => $block['text']],
            'tool_use' => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])],
            default => null,
        };
        $start = match ($block['type']) {
            'text' => ['type' => 'text', 'text' => ''],
            'tool_use' => [...$block, 'input' => (object) []],
            default => $block,
        };
        $events = [
            ...$events,
            ['type' => 'content_block_start', 'index' => $index, 'content_block' => $start],
            ...($delta === null ? [] : [['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta]]),
            ...($closed || $index < count($blocks) - 1 ? [['type' => 'content_block_stop', 'index' => $index]] : []),
        ];
    }

    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 4]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
}

const OPENING_TEXT = ['type' => 'text', 'text' => 'hi'];

/**
 * @return array{ran: list<string>, asked: list<string>, told: list<string>, sent: int, code: ?string, last: ?string}
 */
function openingRun(string $reply, bool $approval): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    $sent = 0;
    $ran = $events = [];
    $code = null;
    Http::fake(function () use (&$sent, $reply) {
        return Http::response(++$sent === 1 ? $reply : openingReply([], [OPENING_TEXT], 'end_turn'), 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'ok';
    });

    try {
        foreach (Prism::text()->using('anthropic', 'm')->withTools([$approval ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withPrompt('go')->asStream() as $event) {
            $events[] = $event;
        }
    } catch (PrismException $e) {
        $code = $e->code();
    }

    $calls = fn (string $class): array => array_values(array_map(
        fn (ToolCallEvent|ToolApprovalRequestEvent $event): string => (string) $event->toolCall->arguments()['to'],
        array_filter($events, fn (StreamEvent $event): bool => $event instanceof $class),
    ));

    return ['ran' => $ran, 'asked' => $calls(ToolApprovalRequestEvent::class), 'told' => $calls(ToolCallEvent::class), 'sent' => $sent, 'code' => $code, 'last' => $events === [] ? null : class_basename(end($events))];
}

$openingApprovals = ['runs by itself' => [false], 'needs approval' => [true]];

it('fails a stream when a call stands only in its opening message', function (array $opening, array $blocks, bool $closed, string $stop, bool $approval): void {
    $run = openingRun(openingReply($opening, $blocks, $stop, closed: $closed), $approval);

    expect(array_diff_key($run, ['last' => true]))->toBe(['ran' => [], 'asked' => [], 'told' => [], 'sent' => 1, 'code' => 'stream_decode_error'])
        ->and($run['last'])->not->toBe('StreamEndEvent');
})->with([
    'alone' => [[openingCall('Ann', 'toolu_a')], [], true],
    'alone, a text comes in a block' => [[openingCall('Ann', 'toolu_a')], [OPENING_TEXT], true],
    'alone, the block of a text stays open' => [[openingCall('Ann', 'toolu_a')], [OPENING_TEXT], false],
    'after a text' => [[OPENING_TEXT, openingCall('Ann', 'toolu_a')], [OPENING_TEXT], true],
    'two calls, and one comes in a block' => [[openingCall('Ann', 'toolu_a'), openingCall('Bob', 'toolu_b')], [openingCall('Ann', 'toolu_a')], true],
    'two calls with one id, and one comes in a block' => [[openingCall('Ann', 'toolu_a'), openingCall('Bob', 'toolu_a')], [openingCall('Ann', 'toolu_a')], true],
    'without an id' => [[openingCall('Ann', null)], [], true],
    'without an id, a call with one comes in a block' => [[openingCall('Ann', null)], [openingCall('Ann', 'toolu_a')], true],
    'two calls without an id, and one comes in a block' => [[openingCall('Ann', null), openingCall('Bob', null)], [openingCall('Ann', null)], true],
    'a call without an id and one with an invisible id, and one comes in a block' => [[openingCall('Ann', null), openingCall('Bob', "\u{200B}")], [openingCall('Ann', '')], true],
])->with(['tool_use', 'end_turn'])->with($openingApprovals);

it('gives, asks about and runs a call once when it also comes in a block', function (array $opening, ?string $id, int $times, bool $approval): void {
    expect(openingRun(openingReply($opening, [openingCall('Bob', $id)], 'tool_use', $times), $approval))->toBe($approval
        ? ['ran' => [], 'asked' => ['Bob'], 'told' => ['Bob'], 'sent' => 1, 'code' => null, 'last' => 'StreamEndEvent']
        : ['ran' => ['Bob'], 'asked' => [], 'told' => ['Bob'], 'sent' => 2, 'code' => null, 'last' => 'StreamEndEvent']);
})->with([
    'the same call' => [[openingCall('Bob', 'toolu_b')], 'toolu_b', 1],
    'other arguments in the opening message' => [[openingCall('Eve', 'toolu_b')], 'toolu_b', 1],
    'nothing in the opening message' => [[], 'toolu_b', 1],
    'a text in the opening message' => [[OPENING_TEXT], 'toolu_b', 1],
    'the opening message is sent twice' => [[openingCall('Bob', 'toolu_b')], 'toolu_b', 2],
    'without an id' => [[openingCall('Bob', null)], null, 1],
    'an invisible id in the opening message, none in the block' => [[openingCall('Bob', "\u{200B}")], null, 1],
    'without an id, the opening message is sent twice' => [[openingCall('Bob', null)], null, 2],
])->with($openingApprovals);

it('refuses two calls of a reply that share an id when both come in blocks', function (bool $approval): void {
    $calls = [openingCall('Ann', 'toolu_a'), openingCall('Bob', 'toolu_a')];
    $run = openingRun(openingReply($calls, $calls, 'tool_use'), $approval);

    expect(array_diff_key($run, ['last' => true]))->toBe(['ran' => [], 'asked' => [], 'told' => ['Ann', 'Bob'], 'sent' => 1, 'code' => 'duplicate_tool_call_id']);
})->with($openingApprovals);

it('takes two calls without an id when both come in blocks', function (bool $approval): void {
    $calls = [openingCall('Ann', null), openingCall('Bob', null)];

    expect(openingRun(openingReply($calls, $calls, 'tool_use'), $approval))->toBe($approval
        ? ['ran' => [], 'asked' => ['Ann', 'Bob'], 'told' => ['Ann', 'Bob'], 'sent' => 1, 'code' => null, 'last' => 'StreamEndEvent']
        : ['ran' => ['Ann', 'Bob'], 'asked' => [], 'told' => ['Ann', 'Bob'], 'sent' => 2, 'code' => null, 'last' => 'StreamEndEvent']);
})->with($openingApprovals);

it('leaves out a call that a fallback declined, also when it stands in the opening message', function (bool $approval): void {
    $call = openingCall('Bob', 'toolu_b');
    $fallback = ['type' => 'fallback', 'from' => ['model' => 'm'], 'to' => ['model' => 'n']];

    expect(openingRun(openingReply([$call], [$call, $fallback, OPENING_TEXT], 'end_turn'), $approval))
        ->toBe(['ran' => [], 'asked' => [], 'told' => [], 'sent' => 1, 'code' => null, 'last' => 'StreamEndEvent']);
})->with($openingApprovals);

it('ends a text reply as before', function (array $opening): void {
    expect(openingRun(openingReply($opening, [OPENING_TEXT], 'end_turn'), false))
        ->toBe(['ran' => [], 'asked' => [], 'told' => [], 'sent' => 1, 'code' => null, 'last' => 'StreamEndEvent']);
})->with(['nothing in the opening message' => [[]], 'a text in the opening message' => [[OPENING_TEXT]]]);
