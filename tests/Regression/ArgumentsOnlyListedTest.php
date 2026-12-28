<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

/*
 * The arguments of a Responses call can stand in the list of the finished
 * response alone, or in an item that ended without being finished. They are
 * the call's, or the stream fails: a call is not given without them. And a
 * reply that ends as usual gives every call it holds, or fails.
 */

function onlyListedItem(string $id, string $arguments, string $status = 'completed', string $name = 'pay'): array
{
    return ['type' => 'function_call', 'id' => "fc_{$id}", 'call_id' => "call_{$id}", 'status' => $status, 'name' => $name, 'arguments' => $arguments];
}

function onlyListedOpens(array $item, ?int $at = 0): array
{
    return ['type' => 'response.output_item.added', ...($at === null ? [] : ['output_index' => $at]), 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']];
}

function onlyListedEnds(array $item, ?int $at = 0): array
{
    return ['type' => 'response.output_item.done', ...($at === null ? [] : ['output_index' => $at]), 'item' => $item];
}

/** @return array{?string, list<string>} the error, and what ran */
function onlyListedRun(array $events, array $listed, string $end, bool $status = true): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $reply = ['id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', ...($status ? ['status' => 'completed'] : []), 'output' => $listed, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ...($end === 'limit' ? ['incomplete_details' => ['reason' => 'max_output_tokens']] : [])];
    $all = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ...$events,
        ...($end === 'refusal' ? [['type' => 'response.refusal.delta', 'output_index' => 9, 'content_index' => 0, 'item_id' => 'msg_9', 'delta' => 'I cannot help.']] : []),
        ['type' => 'response.completed', 'response' => $reply],
    ];
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $all)), 200, ['Content-Type' => 'text/event-stream'])]);
    $ran = [];
    $tool = function (string $name) use (&$ran) {
        return Tool::as($name)->for('t')->withStringParameter('to', 't', false)->using(function (string $to = 'NOBODY') use ($name, &$ran): string {
            $ran[] = "{$name} {$to}";

            return 'DONE';
        });
    };
    $failed = null;

    try {
        iterator_count(Prism::text()->using('openai', 'gpt-5')->withTools([$tool('pay'), $tool('mail')])->withMaxSteps(1)->withPrompt('GO')->asStream());
    } catch (Throwable $e) {
        $failed = $e::class;
    }

    return [$failed, $ran];
}

dataset('only listed ends', ['as usual' => ['usual'], 'the token limit' => ['limit'], 'a refusal' => ['refusal']]);
dataset('only listed status', ['completed' => [true], 'no status' => [false]]);

it('runs a call with the arguments that only the list has', function (string $end, bool $status): void {
    $call = onlyListedItem('1', '');

    expect(onlyListedRun([onlyListedOpens($call), onlyListedEnds($call)], [onlyListedItem('1', '{"to":"Ann"}')], $end, $status))
        ->toBe([null, $end === 'refusal' ? [] : ['pay Ann']]);
})->with('only listed ends')->with('only listed status');

it('fails when the list contradicts the finished call', function (string $end, bool $status, string $streamed, string $id): void {
    $call = onlyListedItem('1', $streamed);

    expect(onlyListedRun([onlyListedOpens($call), onlyListedEnds($call)], [onlyListedItem($id, '{"to":"Ann"}')], $end, $status))
        ->toBe([PrismStreamDecodeException::class, []]);
})->with('only listed ends')->with('only listed status')->with([
    'other arguments' => ['{"to":"Bob"}', '1'],
    'other arguments under other ids' => ['{"to":"Bob"}', '7'],
    'arguments under other ids for a call without any' => ['', '7'],
]);

it('runs a call once that the list repeats, under its own ids or under others', function (bool $status, string $id): void {
    $call = onlyListedItem('1', '{"to":"Ann"}');

    expect(onlyListedRun([onlyListedOpens($call), onlyListedEnds($call)], [onlyListedItem($id, '{"to":"Ann"}')], 'usual', $status))->toBe([null, ['pay Ann']]);
})->with('only listed status')->with(['its own ids' => ['1'], 'other ids' => ['7']]);

it('does not finish a call of a reply without a status by its list', function (string $listed, array $names): void {
    $first = onlyListedItem('1', '{"to":"Ann"}');
    $second = onlyListedItem('2', '{"to":"Bob"}');
    $text = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]];
    $events = [onlyListedOpens($first), onlyListedEnds($first), onlyListedOpens($second, 1), ...array_map(fn (string $name): array => ['type' => "response.function_call_arguments.{$name}", 'output_index' => 1, 'item_id' => 'fc_2', $name === 'delta' ? 'delta' : 'arguments' => '{"to":"Bob"}'], $names)];
    $output = match ($listed) {
        'both' => [$first, $second], 'only the finished one' => [$first], 'both, a text last' => [$first, $second, $text], default => [],
    };

    // At the usual end the stream fails; one that ended early drops the call.
    expect(onlyListedRun($events, $output, 'usual', false))->toBe([PrismStreamDecodeException::class, []])
        ->and(onlyListedRun($events, $output, 'limit', false))->toBe([null, in_array($listed, ['both', 'only the finished one'], true) ? ['pay Ann'] : []])
        ->and(onlyListedRun($events, $output, 'refusal', false))->toBe([null, []]);
})->with(['both', 'only the finished one', 'both, a text last', 'none'])->with(['only opened' => [[]], 'its pieces' => [['delta']], 'its pieces and the finished arguments' => [['delta', 'done']]]);

it('finishes a call of a completed reply by its list', function (): void {
    $first = onlyListedItem('1', '{"to":"Ann"}');
    $second = onlyListedItem('2', '{"to":"Bob"}');

    expect(onlyListedRun([onlyListedOpens($first), onlyListedEnds($first), onlyListedOpens($second, 1)], [$first, $second], 'usual'))->toBe([null, ['pay Ann', 'pay Bob']]);
});

it('fails when an item ended unfinished with arguments and its call is given without any', function (string $end, array $events, array $listed): void {
    expect(onlyListedRun($events, $listed, $end))->toBe([PrismStreamDecodeException::class, []]);
})->with('only listed ends')->with([
    'the opened call, listed as finished' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '{"to":"Ann"}', 'incomplete'))], fn (): array => [onlyListedItem('1', '')]],
    'half of the arguments' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '{"to":"An', 'incomplete'))], fn (): array => [onlyListedItem('1', '')]],
    'the opened call, finished after it' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '{"to":"Ann"}', 'incomplete')), onlyListedEnds(onlyListedItem('1', ''))], []],
    'under other ids at its place' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'))], fn (): array => [onlyListedItem('1', '')]],
    'a call that nothing opened' => [fn (): array => [onlyListedEnds(onlyListedItem('1', '{"to":"Ann"}', 'incomplete'))], fn (): array => [onlyListedItem('1', '')]],
    'a call that nothing opened, under other ids' => [fn (): array => [onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'))], fn (): array => [onlyListedItem('1', '')]],
]);

it('gives the call when the arguments of the unfinished item are not left out', function (string $end, array $events, array $listed, string $ran): void {
    expect(onlyListedRun($events, $listed, $end))->toBe([null, $end === 'refusal' ? [] : [$ran]]);
})->with(['as usual' => ['usual'], 'a refusal' => ['refusal']])->with([
    'the list has them' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '{"to":"An', 'incomplete'))], fn (): array => [onlyListedItem('1', '{"to":"Ann"}')], 'pay Ann'],
    'it had none' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '', 'incomplete'))], fn (): array => [onlyListedItem('1', '')], 'pay NOBODY'],
    'it had an empty object' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '{}', 'incomplete'))], fn (): array => [onlyListedItem('1', '')], 'pay NOBODY'],
]);

dataset('only listed early ends', ['the token limit' => ['limit'], 'a refusal' => ['refusal']]);

// Calls that would be left out: an unfinished one or, in a reply without a status, one that only the list has.
dataset('only listed left out', [
    'an unfinished item alone' => [fn (): array => [onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'))], [], true, false],
    'an unfinished item without arguments' => [fn (): array => [onlyListedEnds(onlyListedItem('7', '', 'incomplete'))], [], true, false],
    'an unfinished item beside a finished call' => [fn (): array => [onlyListedEnds(onlyListedItem('1', '{"to":"Bob"}')), onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'), 1)], fn (): array => [onlyListedItem('1', '{"to":"Bob"}')], true, true],
    'an unfinished item with another name' => [fn (): array => [onlyListedEnds(onlyListedItem('1', '{"to":"Bob"}')), onlyListedEnds(onlyListedItem('7', '{"to":"Bob"}', 'incomplete', 'mail'), null)], fn (): array => [onlyListedItem('1', '{"to":"Bob"}')], true, true],
    'an unfinished item, no status' => [fn (): array => [onlyListedEnds(onlyListedItem('1', '{"to":"Bob"}')), onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'), 1)], fn (): array => [onlyListedItem('1', '{"to":"Bob"}')], false, true],
    'an unfinished item alone, no status' => [fn (): array => [onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'))], [], false, false],
    'only listed, no status' => [[], fn (): array => [onlyListedItem('7', '{"to":"Ann"}')], false, false],
    'only listed beside a finished call, no status' => [fn (): array => [onlyListedEnds(onlyListedItem('1', '{"to":"Bob"}'))], fn (): array => [onlyListedItem('7', '{"to":"Ann"}'), onlyListedItem('1', '{"to":"Bob"}')], false, true],
    'only listed before a text, no status' => [[], fn (): array => [onlyListedItem('7', '{"to":"Ann"}'), ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]]], false, false],
]);

it('fails when a reply that ends as usual would leave out a call', function (array $events, array $listed, bool $status, bool $beside): void {
    expect(onlyListedRun($events, $listed, 'usual', $status))->toBe([PrismStreamDecodeException::class, []]);
})->with('only listed left out');

it('leaves the call out when the reply ended early', function (string $end, array $events, array $listed, bool $status, bool $beside): void {
    expect(onlyListedRun($events, $listed, $end, $status))->toBe([null, $end === 'limit' && $beside ? ['pay Bob'] : []]);
})->with('only listed early ends')->with('only listed left out');

it('takes an unfinished item beside a call without arguments for another call when it says so', function (array $events, array $listed): void {
    expect(onlyListedRun($events, $listed, 'usual'))->toBe([PrismStreamDecodeException::class, []])
        ->and(onlyListedRun($events, $listed, 'refusal'))->toBe([null, []]);
})->with([
    'another name' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete', 'mail'), null)], fn (): array => [onlyListedItem('1', '')]],
    'another place' => [fn (): array => [onlyListedOpens(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('1', '')), onlyListedEnds(onlyListedItem('7', '{"to":"Ann"}', 'incomplete'), 1)], []],
]);

it('runs a call once that ended unfinished and is listed as completed with its arguments', function (string $end, string $id): void {
    expect(onlyListedRun([onlyListedEnds(onlyListedItem('1', '{"to":"Ann"}', 'incomplete'))], [onlyListedItem($id, '{"to":"Ann"}')], $end))
        ->toBe([null, $end === 'refusal' ? [] : ['pay Ann']]);
})->with('only listed ends')->with(['its own ids' => ['1'], 'other ids' => ['7']]);
