<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A completed Responses reply that names the token limit, or in which the
 * model declined, can have lost the arguments of its last call. That call has
 * unusable arguments: it does not run without them, and nobody is asked. An
 * empty object that arrived is an answer, and so is a call before the last.
 */

/** The call with these arguments: text, null, or MISSING for a call without the field. */
function lastCallItem(string $id, ?string $arguments): array
{
    return ['type' => 'function_call', 'id' => "fc_{$id}", 'call_id' => "call_{$id}", 'status' => 'completed', 'name' => 'pay', ...($arguments === 'MISSING' ? [] : ['arguments' => $arguments])];
}

function lastCallMessage(string $text): array
{
    return ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]];
}

function lastCallReply(array $output, string $end, bool $status = true): array
{
    return ['id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', ...($status ? ['status' => 'completed'] : []), 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ...($end === 'limit' ? ['incomplete_details' => ['reason' => 'max_output_tokens']] : [])];
}

/**
 * @param  list<array{0: ?int, 1: array<string, mixed>, 2: bool, 3?: bool}>  $calls  output index or none, finished item, whether it is finished, whether it is opened, in the order they arrive
 */
function lastCallStream(array $calls, array $listed, string $end, bool $status = true): string
{
    $events = [['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]]];

    foreach ($calls as $call) {
        [$index, $item, $finished] = $call;
        $at = $index === null ? [] : ['output_index' => $index];

        if ($call[3] ?? true) {
            $events[] = ['type' => 'response.output_item.added', ...$at, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']];
        }

        if ($finished) {
            $events[] = ['type' => 'response.output_item.done', ...$at, 'item' => $item];
        }
    }

    if ($end === 'refusal') {
        $events[] = ['type' => 'response.refusal.delta', 'output_index' => 9, 'content_index' => 0, 'item_id' => 'msg_9', 'delta' => 'I cannot help.'];
    }

    $events[] = ['type' => 'response.completed', 'response' => lastCallReply($listed, $end, $status)];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

/** @return array{failed: ?string, ran: list<string>, unusable: list<string>, sent: list<list<array<string, mixed>>>} */
function lastCallSend(string $way, array|string $reply, bool $gated = false, int $steps = 1): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $sent = $ran = $unusable = [];
    $last = lastCallReply([lastCallMessage('{"a":"x"}')], 'stop');
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$sent, $reply, $last) {
        $sent[] = $request->data()['input'];
        $answer = count($sent) === 1 ? $reply : (is_string($reply) ? 'data: '.json_encode(['type' => 'response.completed', 'response' => $last])."\n\n" : $last);

        return Http::response($answer, 200, ['Content-Type' => is_string($reply) ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = 'NOBODY') use (&$ran): string {
        $ran[] = $to;

        return 'PAID';
    })->requiresApproval($gated);
    $failed = null;

    try {
        if ($way === 'structured') {
            Prism::structured()->using('openai', 'gpt-5')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->withTools([$tool])->withMaxSteps($steps)->withPrompt('GO')->asStructured();
        } elseif ($way === 'text') {
            Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps($steps)->withPrompt('GO')->asText();
        } else {
            foreach (Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps($steps)->withPrompt('GO')->asStream() as $event) {
                if ($event instanceof ToolCallEvent && $event->toolCall->hasMalformedArguments()) {
                    $unusable[] = $event->toolCall->id;
                }
            }
        }
    } catch (Throwable $e) {
        $failed = $e::class;
    }

    return ['failed' => $failed, 'ran' => $ran, 'unusable' => $unusable, 'sent' => $sent];
}

dataset('last call without arguments', ['missing' => ['MISSING'], 'null' => [null], 'empty text' => ['']]);
dataset('last call whole ways', ['text', 'structured']);

it('does not run the last streamed call of a reply that ended early without its arguments', function (string $end, bool $listed, ?string $arguments): void {
    $items = [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', $arguments)];
    $sent = lastCallSend('stream', lastCallStream([[0, $items[0], true], [1, $items[1], true]], $listed ? $items : [], $end));

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, $end === 'limit' ? ['Ann'] : [], ['fc_2']]);
})->with(['limit', 'refusal'])->with(['listed' => [true], 'not listed' => [false]])->with('last call without arguments');

it('gives a call before the last one, or one whose empty object arrived, as it came', function (string $end, ?string $first, string $last): void {
    $items = [lastCallItem('1', $first), lastCallItem('2', $last)];
    $sent = lastCallSend('stream', lastCallStream([[0, $items[0], true], [1, $items[1], true]], $items, $end));

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, $end === 'limit' ? ['NOBODY', $last === '{}' ? 'NOBODY' : 'Ann'] : [], []]);
})->with(['limit', 'refusal'])->with([
    'missing before' => ['MISSING', '{"to":"Ann"}'],
    'null before' => [null, '{"to":"Ann"}'],
    'empty text before' => ['', '{"to":"Ann"}'],
    'an empty object before' => ['{}', '{"to":"Ann"}'],
    'an empty object last' => ['{}', '{}'],
]);

it('runs a last streamed call without arguments when the reply ended as usual', function (?string $arguments): void {
    $items = [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', $arguments)];
    $sent = lastCallSend('stream', lastCallStream([[0, $items[0], true], [1, $items[1], true]], $items, 'stop'));

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, ['Ann', 'NOBODY'], []]);
})->with('last call without arguments');

it('takes the call at the last place in the output as the last one', function (string $stream, array $ran, array $unusable): void {
    $sent = lastCallSend('stream', $stream);

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, $ran, $unusable]);
})->with([
    'the last one arrives first' => [fn (): string => lastCallStream([[1, lastCallItem('2', ''), true], [0, lastCallItem('1', '{"to":"Ann"}'), true]], [], 'limit'), ['Ann'], ['fc_2']],
    'the first one arrives last' => [fn (): string => lastCallStream([[1, lastCallItem('2', '{"to":"Ann"}'), true], [0, lastCallItem('1', ''), true]], [], 'limit'), ['NOBODY', 'Ann'], []],
    'an earlier one stands only in the list' => [fn (): string => lastCallStream([[1, lastCallItem('2', ''), true]], [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', '')], 'limit'), ['Ann'], ['fc_2']],
    'one after it was only begun' => [fn (): string => lastCallStream([[0, lastCallItem('1', ''), true], [1, lastCallItem('2', '{"to":"Ann"}'), false]], [], 'limit'), [], ['fc_1']],
    'a reply without a status' => [fn (): string => lastCallStream([[0, lastCallItem('1', ''), true]], [lastCallItem('1', '')], 'limit', false), [], ['fc_1']],
]);

/*
 * When the call that arrived last has no place, it is the last one. Otherwise
 * the last place counts and, at one place, the list of the completed reply.
 */
it('finds the last call when places are missing or shared', function (string $end, bool $opened, array $calls, array $listed, array $ran, array $unusable): void {
    $calls = array_map(fn (array $call): array => [...$call, true, $opened], $calls);
    $sent = lastCallSend('stream', lastCallStream($calls, $listed, $end));

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, $end === 'limit' ? $ran : [], $unusable]);
})->with(['limit', 'refusal'])->with(['opened and finished' => [true], 'only finished' => [false]])->with([
    'no places, the last to arrive' => [fn (): array => [[null, lastCallItem('1', '{"to":"Ann"}')], [null, lastCallItem('2', '')]], [], ['Ann'], ['fc_2']],
    'no places, not the first to arrive' => [fn (): array => [[null, lastCallItem('1', '')], [null, lastCallItem('2', '{"to":"Ann"}')]], [], ['NOBODY', 'Ann'], []],
    'no places in the events, the list tells' => [fn (): array => [[null, lastCallItem('2', '')], [null, lastCallItem('1', '{"to":"Ann"}')]], fn (): array => [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', '')], ['Ann'], ['fc_2']],
    'only the last to arrive has no place' => [fn (): array => [[5, lastCallItem('1', '')], [null, lastCallItem('2', '')]], [], ['NOBODY'], ['fc_2']],
    'only the first to arrive has no place' => [fn (): array => [[null, lastCallItem('1', '{"to":"Ann"}')], [5, lastCallItem('2', '')]], [], ['Ann'], ['fc_2']],
    'the first to arrive has neither a place nor arguments' => [fn (): array => [[null, lastCallItem('1', '')], [5, lastCallItem('2', '')]], [], ['NOBODY'], ['fc_2']],
]);

it('takes the list of the completed reply when both calls were opened at one place', function (string $end): void {
    $calls = [[0, lastCallItem('2', ''), true], [0, lastCallItem('1', '{"to":"Ann"}'), true]];
    $sent = lastCallSend('stream', lastCallStream($calls, [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', '')], $end));

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, $end === 'limit' ? ['Ann'] : [], ['fc_2']]);
})->with(['limit', 'refusal']);

it('counts the place of the finished item when the opening has none', function (): void {
    $events = explode("\n\n", lastCallStream([[null, lastCallItem('1', ''), true], [3, lastCallItem('2', '{"to":"Ann"}'), true]], [], 'limit'));
    $stream = implode("\n\n", array_map(fn (string $line): string => str_contains($line, 'item.done') && str_contains($line, 'fc_1') ? str_replace('"type":"response.output_item.done"', '"type":"response.output_item.done","output_index":7', $line) : $line, $events));
    $sent = lastCallSend('stream', $stream);

    expect([$sent['failed'], $sent['ran'], $sent['unusable']])->toBe([null, ['Ann'], ['fc_1']]);
});

it('asks nobody about a last streamed call without its arguments', function (): void {
    $sent = lastCallSend('stream', lastCallStream([[0, lastCallItem('1', ''), true]], [], 'limit'), true, 2);

    expect([$sent['failed'], $sent['ran'], $sent['unusable'], count($sent['sent'])])->toBe([null, [], ['fc_1'], 2]);
});

it('does not run the last call of a whole reply that names the token limit and lost its arguments', function (string $way, bool $gated, ?string $arguments, bool $message, bool $status): void {
    $output = [lastCallItem('1', $arguments), ...($message ? [lastCallMessage('{"a":"x"}')] : [])];
    $sent = lastCallSend($way, lastCallReply($output, 'limit', $status), $gated, 2);
    $calls = array_values(array_filter($sent['sent'][1] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));
    $results = array_values(array_filter($sent['sent'][1] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));

    // Without a status the last item decides, and a message is no call.
    $given = $status || ! $message;

    expect([$sent['failed'], $sent['ran'], count($sent['sent'])])->toBe([null, [], $given ? 2 : 1])
        ->and(array_column($calls, 'arguments'))->toBe($given ? ['{}'] : [])
        ->and(array_column($results, 'call_id'))->toBe($given ? ['call_1'] : [])
        ->and(in_array('PAID', array_column($results, 'output'), true))->toBeFalse();
})->with('last call whole ways')->with(['needs no approval' => [false], 'needs approval' => [true]])->with('last call without arguments')
    ->with(['a message after it' => [true], 'nothing after it' => [false]])->with(['completed' => [true], 'no status' => [false]]);

it('runs the other calls of such a whole reply, and all of one that ended as usual', function (string $way, string $end, ?string $first, ?string $last, array $ran): void {
    $sent = lastCallSend($way, lastCallReply([lastCallItem('1', $first), lastCallItem('2', $last), lastCallMessage('Paying.')], $end));

    expect([$sent['failed'], $sent['ran']])->toBe([null, $ran]);
})->with('last call whole ways')->with([
    'the last one lost' => ['limit', '{"to":"Ann"}', '', ['Ann']],
    'the first one without' => ['limit', '', '{"to":"Ann"}', ['NOBODY', 'Ann']],
    'an empty object last' => ['limit', '{"to":"Ann"}', '{}', ['Ann', 'NOBODY']],
    'as usual, empty text' => ['stop', '{"to":"Ann"}', '', ['Ann', 'NOBODY']],
    'as usual, null' => ['stop', '{"to":"Ann"}', null, ['Ann', 'NOBODY']],
    'as usual, missing' => ['stop', '{"to":"Ann"}', 'MISSING', ['Ann', 'NOBODY']],
]);

it('runs no call of a whole reply in which the model declined', function (string $way, ?string $arguments): void {
    $words = ['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => 'I cannot help.']]];
    $sent = lastCallSend($way, lastCallReply([lastCallItem('1', $arguments), $words], 'stop'));

    expect([$sent['failed'], $sent['ran'], count($sent['sent'])])->toBe([null, [], 1]);
})->with('last call whole ways')->with('last call without arguments');

it('keeps the whole reply as the provider sent it', function (string $way, ?string $arguments): void {
    $output = [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', $arguments)];
    lastCallSend($way, lastCallReply($output, 'limit'));
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(fn (string $to = 'NOBODY'): string => 'PAID');
    Http::swap(new Factory);
    Http::fake(fn () => Http::response(lastCallReply($output, 'limit')));
    $step = $way === 'structured'
        ? Prism::structured()->using('openai', 'gpt-5')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStructured()->steps[0]
        : Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asText()->steps[0];

    expect($step->raw['output'])->toBe($output)
        ->and($step->additionalContent['output_items'])->toBe($output)
        ->and(array_map(fn (ToolCall $call): bool => $call->hasMalformedArguments(), array_values($step->toolCalls)))->toBe([false, true]);
})->with('last call whole ways')->with('last call without arguments');

it('stores the item of a streamed call as it arrived', function (string $end, ?string $arguments): void {
    $items = [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', $arguments)];
    $stream = lastCallStream([[0, $items[0], true], [1, $items[1], true]], $items, $end);
    lastCallSend('stream', $stream);
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(fn (string $to = 'NOBODY'): string => 'PAID');
    Http::swap(new Factory);
    Http::fake(fn () => Http::response($stream, 200, ['Content-Type' => 'text/event-stream']));
    $kept = [];

    foreach (Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
        $kept = $event instanceof StepFinishEvent ? $event->additionalContent['output_items'] ?? [] : $kept;
    }

    expect($kept)->toBe($end === 'limit' ? $items : []);
})->with(['limit', 'refusal'])->with('last call without arguments');

it('sends such a streamed call again', function (?string $arguments): void {
    $items = [lastCallItem('1', '{"to":"Ann"}'), lastCallItem('2', $arguments)];
    $sent = lastCallSend('stream', lastCallStream([[0, $items[0], true], [1, $items[1], true]], $items, 'limit'), false, 2);
    $calls = array_values(array_filter($sent['sent'][1] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));

    expect([$sent['failed'], $sent['ran'], count($sent['sent']), array_column($calls, 'arguments')])->toBe([null, ['Ann'], 2, ['{"to":"Ann"}', '{}']]);
})->with('last call without arguments');
