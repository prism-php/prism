<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StreamEndEvent;

/*
 * Arguments that arrive in a Responses stream belong to one call. Where they
 * could be those of another call that is given, the stream fails and no tool
 * runs, whether the reply ends as usual, at the token limit or with a refusal.
 */

/** A call item; `$arguments` is null for one that is only opened. */
function elsewhereItem(string $id, ?string $arguments, string $name = 'pay', ?string $itemId = null): array
{
    return ['type' => 'function_call', 'id' => $itemId ?? "fc_{$id}", 'call_id' => "call_{$id}", 'status' => $arguments === null ? 'in_progress' : 'completed', 'name' => $name, 'arguments' => $arguments ?? ''];
}

function elsewhereOpens(array $item, ?int $at): array
{
    return ['type' => 'response.output_item.added', ...($at === null ? [] : ['output_index' => $at]), 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']];
}

function elsewhereEnds(array $item, ?int $at): array
{
    return ['type' => 'response.output_item.done', ...($at === null ? [] : ['output_index' => $at]), 'item' => $item];
}

/** An argument event with these fields: a piece, or the whole arguments. */
function elsewherePiece(string $arguments, array $names, bool $whole = false): array
{
    return $whole
        ? ['type' => 'response.function_call_arguments.done', ...$names, 'arguments' => $arguments]
        : ['type' => 'response.function_call_arguments.delta', ...$names, 'delta' => $arguments];
}

/** @return array{failed: ?string, ran: list<string>, reason: ?FinishReason} */
function elsewhereRun(array $events, string $end, array $listed = []): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $reply = ['id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', 'status' => 'completed', 'output' => $listed, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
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
    $failed = $reason = null;

    try {
        foreach (Prism::text()->using('openai', 'gpt-5')->withTools([$tool('pay'), $tool('mail')])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
            $reason = $event instanceof StreamEndEvent ? $event->finishReason : $reason;
        }
    } catch (Throwable $e) {
        $failed = $e::class;
    }

    return ['failed' => $failed, 'ran' => $ran, 'reason' => $reason];
}

dataset('elsewhere ends', ['as usual' => ['usual'], 'the token limit' => ['limit'], 'a refusal' => ['refusal']]);
dataset('elsewhere early ends', ['the token limit' => ['limit'], 'a refusal' => ['refusal']]);
dataset('elsewhere forms', ['a piece' => [false], 'the whole arguments' => [true]]);

it('fails when a dropped and a finished call have one item id', function (string $end, string $name, bool $opened, ?int $at, string $class): void {
    $second = elsewhereItem('2', '', $name, 'fc_1');
    $sent = elsewhereRun([
        elsewhereOpens(elsewhereItem('1', null), 0),
        elsewherePiece('{"to":"Ann"}', ['item_id' => 'fc_1']),
        ...($opened ? [elsewhereOpens($second, $at)] : []),
        elsewhereEnds($second, $at),
    ], $end);

    expect([$sent['failed'], $sent['ran']])->toBe([$class, []]);
})->with('elsewhere early ends')->with(['the same name' => ['pay'], 'another name' => ['mail']])->with([
    'finished at another place' => [false, 1, PrismDuplicateToolCallId::class],
    'opened and finished at another place' => [true, 1, PrismDuplicateToolCallId::class],
    'finished without a place' => [false, null, PrismStreamDecodeException::class],
    'opened and finished without a place' => [true, null, PrismStreamDecodeException::class],
]);

it('fails as well when the event also has the call_id of the dropped call', function (string $end, bool $before): void {
    $piece = elsewherePiece('{"to":"Ann"}', ['item_id' => 'fc_1', 'call_id' => 'call_1']);
    $second = elsewhereItem('2', '', 'pay', 'fc_1');
    $sent = elsewhereRun([
        elsewhereOpens(elsewhereItem('1', null), 0),
        ...($before ? [$piece] : []),
        elsewhereOpens($second, null),
        ...($before ? [] : [$piece]),
        elsewhereEnds($second, null),
    ], $end);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with('elsewhere early ends')->with(['before the other call opens' => [true], 'after it' => [false]]);

it('fails when the arguments of a dropped call came under the item id another call has later', function (string $end): void {
    $second = elsewhereItem('7', '');
    $sent = elsewhereRun([
        elsewhereOpens(elsewhereItem('1', null), 0),
        elsewherePiece('{"to":"Ann"}', ['item_id' => 'fc_7', 'output_index' => 0]),
        elsewhereOpens($second, null),
        elsewhereEnds($second, null),
    ], $end);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with('elsewhere early ends');

it('fails when an event names one call and has the call_id of another', function (string $end, bool $whole): void {
    $last = elsewhereItem('3', '{"to":"Bob"}');
    $sent = elsewhereRun([
        elsewhereOpens(elsewhereItem('1', null), 0),
        elsewhereOpens(elsewhereItem('2', null), 1),
        elsewherePiece('{"to":"Ann"}', ['output_index' => 0, 'item_id' => 'fc_1', 'call_id' => 'call_2'], $whole),
        elsewhereEnds(elsewhereItem('2', ''), 1),
        elsewhereOpens($last, 2),
        elsewhereEnds($last, 2),
    ], $end);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with('elsewhere ends')->with('elsewhere forms');

it('gives the finished call when every item stands at one place and the last call is cut off', function (string $end, array $more): void {
    $first = elsewhereItem('1', '{"to":"Ann"}');
    $sent = elsewhereRun([
        elsewhereOpens($first, 0),
        elsewherePiece('{"to":"Ann"}', ['output_index' => 0, 'item_id' => 'fc_1']),
        elsewhereEnds($first, 0),
        elsewhereOpens(elsewhereItem('2', null), 0),
        ...$more,
    ], $end);

    expect([$sent['failed'], $sent['ran'], $sent['reason']])->toBe($end === 'limit' ? [null, ['pay Ann'], FinishReason::ToolCalls] : [null, [], FinishReason::Refusal]);
})->with('elsewhere early ends')->with([
    'nothing sent' => [[]],
    'half of its arguments' => [fn (): array => [elsewherePiece('{"to":"Bo', ['output_index' => 0, 'item_id' => 'fc_2'])]],
    'an empty end of its arguments' => [fn (): array => [elsewherePiece('', ['output_index' => 0, 'item_id' => 'fc_2'], true)]],
]);

it('fails when a dropped call without a place has an event at the place of a finished one', function (string $end, bool $whole, string $arguments): void {
    $given = elsewhereItem('2', '{"to":"Bob"}');
    $sent = elsewhereRun([
        elsewhereOpens(elsewhereItem('1', null), null),
        elsewherePiece($arguments, ['output_index' => 0, 'item_id' => 'fc_1'], $whole),
        elsewhereOpens($given, 0),
        elsewhereEnds($given, 0),
    ], $end);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with('elsewhere early ends')->with('elsewhere forms')->with(['arguments' => ['{"to":"Ann"}'], 'nothing' => ['']]);

it('fails when arguments name one call and stand at the place of another', function (string $end, bool $whole, string $order): void {
    $first = elsewhereItem('1', '');
    $second = elsewhereItem('2', '');
    $piece = elsewherePiece('{"to":"Ann"}', ['output_index' => 1, 'item_id' => 'fc_1'], $whole);
    $events = [elsewhereOpens($first, null), elsewhereEnds($first, null)];
    $other = [elsewhereOpens($second, 1), elsewhereEnds($second, 1)];
    $sent = elsewhereRun(match ($order) {
        'before the other call' => [...$events, $piece, ...$other],
        'before the other call, which nothing opens' => [...$events, $piece, $other[1]],
        'between its opening and its end' => [...$events, $other[0], $piece, $other[1]],
        default => [...$events, ...$other, $piece],
    }, $end);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with('elsewhere ends')->with('elsewhere forms')->with(['before the other call', 'before the other call, which nothing opens', 'between its opening and its end', 'after both']);

it('fails as well when the call the arguments name was finished at a place of its own', function (string $end): void {
    $sent = elsewhereRun([
        elsewhereOpens(elsewhereItem('1', null), null),
        elsewherePiece('{"to":"Ann"}', ['output_index' => 1, 'item_id' => 'fc_1']),
        elsewhereEnds(elsewhereItem('1', ''), 0),
        elsewhereOpens(elsewhereItem('2', null), 1),
        elsewhereEnds(elsewhereItem('2', ''), 1),
    ], $end);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with('elsewhere ends');

it('gives both calls when each has its own arguments', function (string $end, array $events, array $ran): void {
    $sent = elsewhereRun($events, $end);

    expect([$sent['failed'], $sent['ran']])->toBe([null, $end === 'refusal' ? [] : $ran]);
})->with('elsewhere ends')->with([
    'only the argument events have a place' => [fn (): array => [
        elsewhereOpens(elsewhereItem('1', null), null), elsewherePiece('{"to":"Ann"}', ['output_index' => 0, 'item_id' => 'fc_1']), elsewhereEnds(elsewhereItem('1', ''), null),
        elsewhereOpens(elsewhereItem('2', null), null), elsewherePiece('{"to":"Bob"}', ['output_index' => 1, 'item_id' => 'fc_2']), elsewhereEnds(elsewhereItem('2', ''), null),
    ], ['pay Ann', 'pay Bob']],
    'call and place agree' => [fn (): array => [
        elsewhereOpens(elsewhereItem('1', null), 0), elsewhereOpens(elsewhereItem('2', null), 1),
        elsewherePiece('{"to":"Bob"}', ['output_index' => 1, 'item_id' => 'fc_2']), elsewherePiece('{"to":"Ann"}', ['output_index' => 0, 'item_id' => 'fc_1']),
        elsewhereEnds(elsewhereItem('1', ''), 0), elsewhereEnds(elsewhereItem('2', ''), 1),
    ], ['pay Ann', 'pay Bob']],
    'only the finished item tells the place' => [fn (): array => [
        elsewhereOpens(elsewhereItem('1', null), null), elsewherePiece('{"to":"Ann"}', ['output_index' => 0, 'item_id' => 'fc_1']), elsewhereEnds(elsewhereItem('1', ''), 0),
        elsewhereOpens(elsewhereItem('2', null), 0), elsewhereEnds(elsewhereItem('2', '{"to":"Bob"}'), 0),
    ], ['pay Bob', 'pay Ann']],
    'an event that holds nothing at the other place' => [fn (): array => [
        elsewhereOpens(elsewhereItem('1', null), null), elsewherePiece('', ['output_index' => 1, 'item_id' => 'fc_1'], true), elsewhereEnds(elsewhereItem('1', '{"to":"Ann"}'), null),
        elsewhereOpens(elsewhereItem('2', null), 1), elsewhereEnds(elsewhereItem('2', '{"to":"Bob"}'), 1),
    ], ['pay Bob', 'pay Ann']],
]);

it('joins the pieces of a call in the order they arrive, however they name it', function (array $names): void {
    $pieces = array_map(fn (string $piece, array $name): array => elsewherePiece($piece, $name), ['{"to"', ':"An', 'n"}'], $names);
    $other = elsewhereItem('2', '{"to":"Bob"}');
    $sent = elsewhereRun([elsewhereOpens(elsewhereItem('1', null), 0), elsewhereOpens($other, 1), ...$pieces, elsewhereEnds(elsewhereItem('1', ''), 0), elsewhereEnds($other, 1)], 'usual');

    expect([$sent['failed'], $sent['ran']])->toBe([null, ['pay Ann', 'pay Bob']]);
})->with([
    'with a place in between' => [[['item_id' => 'fc_1'], ['item_id' => 'fc_1', 'output_index' => 0], ['item_id' => 'fc_1']]],
    'with a call_id in between' => [[['item_id' => 'fc_1'], ['item_id' => 'fc_1', 'call_id' => 'call_1'], ['item_id' => 'fc_1']]],
    'by three different names' => [[['output_index' => 0], ['call_id' => 'call_1'], ['item_id' => 'fc_1']]],
]);
