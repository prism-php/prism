<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Support;

use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * The function calls of one streamed Responses step. Each event is placed in
 * exactly one call: by its item id, else by its call_id or its output index.
 * An item id no call has can still be placed by an index only one call is at,
 * and then the finished item must confirm the arguments. An event that fits
 * no call, more than one, or a call it contradicts fails the stream.
 */
class StreamedFunctionCalls
{
    /** @var list<StreamedFunctionCall> */
    private array $calls = [];

    /** @var array<array-key, StreamedFunctionCall> */
    private array $byItemId = [];

    /** @var array<array-key, list<StreamedFunctionCall>> */
    private array $byCallId = [];

    /** @var array<int, list<StreamedFunctionCall>> */
    private array $byIndex = [];

    /** @var list<array{int|null, array<string, mixed>}> the index and item of each opening event */
    private array $openings = [];

    /** @var array<array-key, StreamedFunctionCall> the calls of item ids known only from events placed by position or call_id */
    private array $aliases = [];

    /** @var array<array-key, true> ids of the output items that are not calls */
    private array $otherItems = [];

    /** @var array<array-key, array<string, StreamedFunctionCall>> the opened calls without their finished item, by output index ('' without one) */
    private array $open = [];

    /** @var array<array-key, array<string, true>> the calls that were finished under other ids, by output index in the same way */
    private array $renamed = [];

    /** @var array<array-key, true> the calls that were finished and never opened */
    private array $unopened = [];

    /** @var array<array-key, true> item ids and call ids of items that ended without being finished */
    private array $unfinished = [];

    /** An item ended without being finished under ids that no call has, so it can be any call without a finished item. */
    private bool $unfinishedUnknown = false;

    /** @var list<array{list<string>, StreamedFunctionCall, array<string, mixed>}> the items that ended without being finished under ids that no call or more than one has, after those ids */
    private array $strangers = [];

    /** @var array<array-key, int> where the completed response lists a call, by the call's id */
    private array $places = [];

    /** @var array<array-key, int> the output index of a call's finished item, by the call's id */
    private array $finishedAt = [];

    /** @var list<string> ids of the calls that were only opened and are none of the response */
    private array $dropped = [];

    /** @var array<array-key, array<int, bool>> the output indexes that argument events named for a call, by the call's id, and whether one of them held arguments */
    private array $argumentsAt = [];

    /**
     * An item that ended without being finished: its call is given only when
     * the completed response lists it as finished. When no call has its ids,
     * that holds for every call without a finished item.
     *
     * @param  array<string, mixed>  $data  a response.output_item.done event
     */
    public function leaveUnfinished(array $data): void
    {
        $item = $this->item($data);
        $ids = $known = [];

        foreach ([$item['id'] ?? null, $item['call_id'] ?? null] as $id) {
            if ($this->id($id) !== null) {
                $this->unfinished[$id] = true;
                $ids[] = $id;

                foreach ([...isset($this->byItemId[$id]) ? [$this->byItemId[$id]] : [], ...$this->byCallId[$id] ?? []] as $call) {
                    $known[$call->id] = $call;
                }
            }
        }

        $this->unfinishedUnknown = $this->unfinishedUnknown || $known === [];
        $call = $this->only($known);

        if ($call instanceof StreamedFunctionCall) {
            $call->leaveUnfinished($item['arguments'] ?? null);

            return;
        }

        $this->strangers[] = [$ids, new StreamedFunctionCall(null, '', is_string($item['name'] ?? null) ? $item['name'] : null, $this->index($data), $item['arguments'] ?? null), $item];
    }

    /** @throws PrismStreamDecodeException */
    public function otherItem(mixed $id): void
    {
        $id = $this->id($id);

        if ($id === null) {
            return;
        }

        if (isset($this->aliases[$id])) {
            throw $this->unplaced();
        }

        $this->otherItems[$id] = true;
    }

    /**
     * The same opening event sent again is the same call. One that differs in
     * anything opens another, which the ids and the end of the stream judge.
     *
     * @param  array<string, mixed>  $data  a response.output_item.added event
     * @param  array<string, mixed>|null  $reasoning  the reasoning item that led to the call
     *
     * @throws PrismException
     */
    public function open(array $data, ?array $reasoning): void
    {
        $item = $this->item($data);
        $index = $this->index($data);
        $itemId = $this->id($item['id'] ?? null);
        $callId = $this->requireCallId($item, $index);

        if (in_array([$index, $item], $this->openings, true)) {
            return;
        }

        $this->openings[] = [$index, $item];
        $this->refuseSharedItemId($itemId, $index);

        $call = $this->add($item, $callId, $index, $item['arguments'] ?? null, $reasoning);
        $this->open[$index ?? ''][$call->id] = $call;
    }

    /**
     * The call an arguments event belongs to.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws PrismStreamDecodeException
     */
    public function placeArguments(array $data): StreamedFunctionCall
    {
        $itemId = $this->id($data['item_id'] ?? null);
        $callId = $this->id($data['call_id'] ?? null);
        $index = $this->index($data);

        if ($itemId !== null && isset($this->byItemId[$itemId])) {
            $call = $this->agreeing($this->byItemId[$itemId], $callId, $index);

            if ($index !== null) {
                $this->argumentsAt[$call->id][$index] = ($this->argumentsAt[$call->id][$index] ?? false) || ! in_array($data['delta'] ?? $data['arguments'] ?? null, [null, ''], true);
            }

            return $call;
        }

        return $this->placeByPosition($itemId, $callId, $index);
    }

    /**
     * The call a finished output item is, opened here when it was not before.
     *
     * @param  array<string, mixed>  $data  a response.output_item.done event
     * @param  array<string, mixed>|null  $reasoning
     *
     * @throws PrismException
     */
    public function placeFinishedItem(array $data, ?array $reasoning): StreamedFunctionCall
    {
        $item = $this->item($data);
        $index = $this->index($data);
        $itemId = $this->id($item['id'] ?? null);
        $callId = $this->id($item['call_id'] ?? null);

        $this->refuseSharedItemId($itemId, $index);

        if ($itemId !== null && isset($this->byItemId[$itemId])) {
            $call = $this->agreeing($this->byItemId[$itemId], $callId, $index);
        } elseif ($callId === null) {
            $call = $this->placeByPosition($itemId, null, $index);
        } else {
            $call = $this->only(array_filter(
                $this->byCallId[$callId] ?? [],
                fn (StreamedFunctionCall $call): bool => $index === null || $call->index === null || $call->index === $index,
            ));

            if ($call instanceof StreamedFunctionCall) {
                $this->alias($itemId, $call);
            }
        }

        // One finished under other ids already, and now under its own: two calls or one.
        if ($call instanceof StreamedFunctionCall && isset($this->renamed[$call->index ?? ''][$call->id])) {
            throw $this->unplaced();
        }

        $call ??= $this->openedUnderOtherIds($index, $item['arguments'] ?? null);

        if (! $call instanceof StreamedFunctionCall) {
            $call = $this->add($item, $this->requireCallId($item, $index), $index, null, $reasoning);
            $this->unopened[$call->id] = true;
        }

        if ($index !== null) {
            $this->finishedAt[$call->id] = $index;
        }

        $call->named($item['name'] ?? null);
        unset($this->open[$call->index ?? ''][$call->id]);

        return $call;
    }

    /** Leaves only the calls that have a finished item. */
    public function dropOpened(): void
    {
        $ids = fn (array $calls): array => array_map(fn (StreamedFunctionCall $call): string => $call->id, $calls);
        $all = $ids($this->calls);
        $this->calls = array_values(array_filter($this->calls, fn (StreamedFunctionCall $call): bool => $call->hasFinishedItem()));
        $this->open = [];
        $this->dropped = [...$this->dropped, ...array_values(array_diff($all, $ids($this->calls)))];
    }

    /**
     * A reply that ended early can have lost the arguments of its last call.
     * When the call that arrived last has no place in the output, it is the
     * last. Otherwise the one at the last place is, and of several at one place
     * the one the completed response lists last.
     */
    public function cutOffLast(): void
    {
        $place = fn (StreamedFunctionCall $call): ?int => $call->index ?? $this->finishedAt[$call->id] ?? $this->places[$call->id] ?? null;
        $last = $this->calls === [] ? null : $this->calls[array_key_last($this->calls)];

        if ($last instanceof StreamedFunctionCall && $place($last) !== null) {
            foreach ($this->calls as $call) {
                if ([$place($call) ?? -1, $this->places[$call->id] ?? -1] > [$place($last) ?? -1, $this->places[$last->id] ?? -1]) {
                    $last = $call;
                }
            }
        }

        $last?->cutOff();
    }

    /** @return list<string> */
    public function droppedIds(): array
    {
        return $this->dropped;
    }

    /**
     * The calls the completed response lists. Each is the streamed call that
     * has its item id or call_id. Of those left on both sides, one is the
     * other when name and arguments are equal: some servers list a call under
     * new ids, and it stays the one call it was streamed as. A listed call the
     * stream did not have is a call too, once no streamed one is left: with
     * one left it cannot be said whether they are one call or two.
     *
     * A response that leaves its status out is checked in the same way, but
     * its list finishes no call: one whose own item was not finished fails the
     * stream, or is dropped when the reply ended early.
     *
     * @param  array<array-key, mixed>  $output
     * @param  bool  $endedEarly  whether the model declined or stopped at the token limit: then a call that is neither finished nor listed is dropped
     * @param  bool  $statusLeftOut  whether the response leaves its status out
     *
     * @throws PrismException
     */
    public function finishListed(array $output, bool $endedEarly = false, bool $statusLeftOut = false): void
    {
        $this->refuseArgumentsElsewhere();

        $listed = [];
        $left = [];
        $leftIds = [];

        foreach (array_values($output) as $position => $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['type'] ?? null) !== 'function_call') {
                $this->otherItem($item['id'] ?? null);

                continue;
            }

            /** @var array<string, mixed> $item */
            $itemId = $this->id($item['id'] ?? null);
            $call = $itemId === null ? null : $this->byItemId[$itemId] ?? null;
            // A listed item without a call_id says nothing new about a known call.
            $callId = $call instanceof StreamedFunctionCall && ($item['call_id'] ?? null) === null ? $call->callId : $this->requireCallId($item, $position);
            $call ??= $this->only($this->byCallId[$callId] ?? []);

            // Two listed items are two calls, so they share no id.
            if ($call instanceof StreamedFunctionCall ? isset($listed[$call->id]) : isset($leftIds["item {$itemId}"]) || isset($leftIds["call {$callId}"])) {
                throw new PrismDuplicateToolCallId;
            }

            if (($item['status'] ?? 'completed') !== 'completed') {
                throw PrismStreamDecodeException::unfinishedToolCall('OpenAI');
            }

            if ($call instanceof StreamedFunctionCall) {
                $this->agreeing($call, $callId, null);

                if (! $statusLeftOut || $call->hasFinishedItem()) {
                    $this->finishFrom($call, $item);
                }

                $listed[$call->id] = true;
                $this->places[$call->id] = $position;

                continue;
            }

            $left[$position] = [$item, $callId];
            $leftIds["call {$callId}"] = true;

            if ($itemId !== null) {
                $leftIds["item {$itemId}"] = true;
            }
        }

        $streamed = array_filter($this->inOrder(), fn (StreamedFunctionCall $call): bool => ! isset($listed[$call->id]));

        foreach ($left as $position => [$item]) {
            foreach ($streamed as $key => $call) {
                if ($call->is($item['name'] ?? null, $item['arguments'] ?? null)) {
                    if (! $statusLeftOut || $call->hasFinishedItem()) {
                        $this->finishFrom($call, $item);
                    }

                    $this->places[$call->id] = $position;
                    unset($left[$position], $streamed[$key]);

                    break;
                }
            }
        }

        if ($statusLeftOut && ! $endedEarly) {
            $this->refuseOpened();
        }

        if ($endedEarly || $statusLeftOut) {
            $this->refuseContradictions();
            $this->refuseLostArguments($statusLeftOut ? [] : $left);
            $this->dropOpened();
            $streamed = array_filter($streamed, fn (StreamedFunctionCall $call): bool => $call->hasFinishedItem());
        }

        $this->refuseUnfinishedArguments($statusLeftOut ? [] : $left);
        $this->refuseUnclear($streamed);

        if ($left !== [] && $streamed !== []) {
            throw $this->unplaced();
        }

        if ($statusLeftOut && ! $endedEarly && $left !== []) {
            throw $this->unplaced();
        }

        foreach ($statusLeftOut ? [] : $left as $position => [$item, $callId]) {
            $this->finishFrom($this->add($item, $callId, $position, null, null), $item);
        }

        if (! $endedEarly) {
            $this->refuseLost();
        }
    }

    /**
     * In a response that leaves its status out, only a finished item finishes
     * a call. One that was opened and has none is not left out without a sign.
     *
     * @throws PrismStreamDecodeException
     */
    public function refuseOpened(): void
    {
        foreach ($this->calls as $call) {
            if (! $call->hasFinishedItem()) {
                throw PrismStreamDecodeException::unfinishedToolCall('OpenAI');
            }
        }
    }

    /**
     * No call is left out without a sign: one that nothing opened and that
     * only an unfinished item holds, or only the list of a response that
     * leaves its status out. One of the calls with its ids, or with the same
     * name and arguments, is that call.
     *
     * @param  array<array-key, mixed>  $output  the list, when it gives no call
     *
     * @throws PrismStreamDecodeException
     */
    public function refuseLost(array $output = []): void
    {
        $listed = array_filter($output, fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'function_call');

        foreach ([...array_column($this->strangers, 2), ...$listed] as $item) {
            $known = isset($this->byItemId[$this->id($item['id'] ?? null) ?? '']) || isset($this->byCallId[$this->id($item['call_id'] ?? null) ?? '']);

            if (! $known && array_filter($this->calls, fn (StreamedFunctionCall $call): bool => $call->is($item['name'] ?? null, $item['arguments'] ?? null)) === []) {
                throw PrismStreamDecodeException::unfinishedToolCall('OpenAI');
            }
        }
    }

    /**
     * Once the response is complete: the calls that were not certain before.
     * All of them are checked before any is handed on.
     *
     * @return list<ToolCall>
     *
     * @throws PrismStreamDecodeException when a call was never finished
     */
    public function settle(): array
    {
        foreach ($this->calls as $call) {
            if (! $call->hasFinishedItem() && ($this->unfinishedUnknown || isset($this->unfinished[$call->callId]) || isset($this->unfinished[$call->itemId ?? $call->callId]))) {
                throw PrismStreamDecodeException::unfinishedToolCall('OpenAI');
            }
        }

        return array_values(array_filter(array_map(
            fn (StreamedFunctionCall $call): ?ToolCall => $call->settle(responseCompleted: true),
            $this->inOrder(),
        )));
    }

    /** @return list<ToolCall> */
    public function toolCalls(): array
    {
        return array_values(array_filter(array_map(
            fn (StreamedFunctionCall $call): ?ToolCall => $call->toolCall(),
            $this->inOrder(),
        )));
    }

    /** @return list<StreamedFunctionCall> */
    public function inOrder(): array
    {
        $calls = $this->calls;
        usort($calls, fn (StreamedFunctionCall $a, StreamedFunctionCall $b): int => ($a->index ?? PHP_INT_MAX) <=> ($b->index ?? PHP_INT_MAX));

        return $calls;
    }

    /**
     * An opened call is only dropped when it is one call: no other has its item
     * id, one its argument events gave it, or its call_id, and none at its
     * place has another name.
     *
     * @throws PrismStreamDecodeException
     */
    public function refuseContradictions(): void
    {
        $itemIds = [];
        $names = [];

        foreach ($this->calls as $call) {
            $itemIds[$call->itemId ?? ''][] = true;
            $names[$call->index ?? ''][$call->name()] = true;
        }

        foreach ($this->calls as $call) {
            if (! $call->hasFinishedItem() && (
                count($this->byCallId[$call->callId]) > 1
                || ($call->itemId !== null && count($itemIds[$call->itemId]) > 1)
                || ($call->index !== null && count($names[$call->index]) > 1)
            )) {
                throw $this->unplaced();
            }
        }

        foreach ($this->aliases as $id => $call) {
            if (! $call->hasFinishedItem() && $call->itemId !== (string) $id && isset($itemIds[$id])) {
                throw $this->unplaced();
            }
        }
    }

    /**
     * Arguments that came under the item id of one call, at the place of
     * another, can be those of either. A call that stands where they came has
     * them rightly, whatever else stands there. The other call can be opened
     * after them, so this is judged at the end.
     *
     * @throws PrismStreamDecodeException
     */
    public function refuseArgumentsElsewhere(): void
    {
        $place = fn (StreamedFunctionCall $call): ?int => $call->index ?? $this->finishedAt[$call->id] ?? null;
        $standing = [];

        foreach ($this->calls as $call) {
            $standing[$place($call) ?? ''] = true;
        }

        foreach ($this->calls as $call) {
            $elsewhere = array_diff_key(array_filter($this->argumentsAt[$call->id] ?? []), [$place($call) ?? '' => true]);

            if (array_intersect_key($elsewhere, $standing) !== []) {
                throw $this->unplaced();
            }
        }
    }

    /**
     * An opened call is not dropped together with arguments that could be
     * those of a call that is given: one that nothing opened, that has no
     * arguments, no other name and is not known to stand at another place. Nor
     * is one without a place whose argument events named the place of a call
     * that is given.
     *
     * @param  array<int, array{array<string, mixed>, string}>  $left  the listed items no streamed call is
     *
     * @throws PrismStreamDecodeException
     */
    public function refuseLostArguments(array $left = []): void
    {
        $given = [];
        // The names of the given calls without arguments: all of them, and by place ('' without one).
        $names = [];
        $namesAt = [];

        foreach ($this->calls as $call) {
            if (! $call->hasFinishedItem()) {
                continue;
            }

            $given[$call->index ?? $this->finishedAt[$call->id] ?? ''] = true;

            if (isset($this->unopened[$call->id]) && $call->lacksArguments()) {
                $names[$call->name()] = $namesAt[$call->index ?? ''][$call->name()] = true;
            }
        }

        foreach ($left as [$item]) {
            if (in_array($item['arguments'] ?? null, [null, ''], true)) {
                $name = ToolCallIds::receivedName($item['name'] ?? null);
                $names[$name] = $namesAt[''][$name] = true;
            }
        }

        foreach ($this->calls as $call) {
            if ($call->hasFinishedItem()) {
                continue;
            }

            $name = $call->name();
            $near = $call->index === null ? $names : ($namesAt[''] ?? []) + ($namesAt[$call->index] ?? []);

            if (($call->index === null && array_intersect_key($this->argumentsAt[$call->id] ?? [], $given) !== [])
                || ($near !== [] && ($name === '' || isset($near[$name]) || isset($near[''])) && $call->hasValues())) {
                throw $this->unplaced();
            }
        }
    }

    /**
     * The arguments of an item that ended without being finished are not left
     * out while a call that is given has none and can be the same one: the call
     * with its ids or, when no one call has them, one with no other name that
     * is not known to stand at another place.
     *
     * @param  array<int, array{array<string, mixed>, string}>  $left  the listed items no streamed call is
     *
     * @throws PrismStreamDecodeException
     */
    protected function refuseUnfinishedArguments(array $left): void
    {
        // The given calls without arguments: their ids, and their names, all of them and by place ('' without one).
        $ids = $names = $namesAt = [];

        foreach ($this->calls as $call) {
            if (! $call->lacksArguments()) {
                continue;
            }

            if ($call->hasValues()) {
                throw $this->unplaced();
            }

            $ids[$call->callId] = $ids[$call->itemId ?? $call->callId] = true;
            $names[$call->name()] = $namesAt[$call->index ?? $this->finishedAt[$call->id] ?? ''][$call->name()] = true;
        }

        foreach ($left as [$item, $callId]) {
            if (in_array($item['arguments'] ?? null, [null, ''], true)) {
                $name = ToolCallIds::receivedName($item['name'] ?? null);
                $ids[$callId] = $ids[$this->id($item['id'] ?? null) ?? $callId] = true;
                $names[$name] = $namesAt[''][$name] = true;
            }
        }

        foreach ($names === [] ? [] : $this->strangers as [$itsIds, $stranger]) {
            $name = $stranger->name();
            $near = $stranger->index === null ? $names : ($namesAt[''] ?? []) + ($namesAt[$stranger->index] ?? []);

            if ($stranger->hasValues() && (array_intersect_key(array_flip($itsIds), $ids) !== [] || ($near !== [] && ($name === '' || isset($near[$name]) || isset($near['']))))) {
                throw $this->unplaced();
            }
        }
    }

    /**
     * The opened call that a finished item with ids nobody knows is: the only
     * one at the same output index, or without one like the item, that has no
     * finished item yet. Without an index the stream must also have sent the
     * item's arguments for it: otherwise they are not known to be one call, and
     * the end of the stream judges both. The call keeps the ids it was opened
     * with, because the application can already have been told of it. When more
     * than one could be meant, the stream fails.
     *
     * @throws PrismStreamDecodeException
     */
    protected function openedUnderOtherIds(?int $index, mixed $arguments): ?StreamedFunctionCall
    {
        $place = $index ?? '';
        $open = $this->open[$place] ?? [];

        if ($open === [] && ! isset($this->renamed[$place])) {
            return $index !== null && isset($this->byIndex[$index]) ? throw $this->unplaced() : null;
        }

        if (count($open) !== 1 || isset($this->renamed[$place])) {
            throw $this->unplaced();
        }

        $call = reset($open);

        if ($index === null && ! $call->wasSent($arguments)) {
            return null;
        }

        $this->renamed[$place][$call->id] = true;

        return $call;
    }

    /**
     * One call opened and never finished, and one finished and never opened,
     * can be one call or two. They are two when the completed response lists
     * both. Otherwise the stream fails.
     *
     * @param  array<array-key, StreamedFunctionCall>  $unlisted
     *
     * @throws PrismStreamDecodeException
     */
    protected function refuseUnclear(array $unlisted): void
    {
        $open = array_replace([], ...array_values($this->open));

        if ($open === [] || $this->unopened === []) {
            return;
        }

        foreach ($unlisted as $call) {
            if (isset($open[$call->id]) || isset($this->unopened[$call->id])) {
                throw $this->unplaced();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     *
     * @throws PrismStreamDecodeException
     */
    protected function finishFrom(StreamedFunctionCall $call, array $item): void
    {
        $call->named($item['name'] ?? null);
        $call->finish($item['arguments'] ?? null, $item);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $reasoning
     */
    protected function add(array $item, string $callId, ?int $index, mixed $arguments, ?array $reasoning): StreamedFunctionCall
    {
        $itemId = $this->id($item['id'] ?? null);
        $call = new StreamedFunctionCall(
            itemId: $itemId,
            callId: $callId,
            name: is_string($item['name'] ?? null) ? $item['name'] : null,
            index: $index,
            opened: $arguments,
            reasoningId: is_string($reasoning['id'] ?? null) ? $reasoning['id'] : null,
            reasoningSummary: is_array($reasoning['summary'] ?? null) ? $reasoning['summary'] : [],
        );

        $this->calls[] = $call;
        $this->byCallId[$callId][] = $call;

        if ($itemId !== null) {
            $this->byItemId[$itemId] = $call;
        }

        if ($index !== null) {
            $this->byIndex[$index][] = $call;
        }

        return $call;
    }

    /**
     * The only call at the index or, without one, the only call so far. An
     * item id nobody knows is then the call's, once the finished item agrees.
     *
     * @throws PrismStreamDecodeException
     */
    protected function placeByPosition(?string $itemId, ?string $callId, ?int $index): StreamedFunctionCall
    {
        if ($itemId !== null && ($index === null || isset($this->otherItems[$itemId]))) {
            throw $this->unplaced();
        }

        $call = $this->only(match (true) {
            $index !== null => $this->byIndex[$index] ?? [],
            $callId !== null => $this->byCallId[$callId] ?? [],
            default => $this->calls,
        }) ?? throw $this->unplaced();

        $this->agreeing($call, $callId, $index);

        if ($itemId !== null) {
            $this->alias($itemId, $call);
            $call->awaitConfirmation();
        }

        return $call;
    }

    /**
     * Two items at different places in the output are two calls.
     *
     * @throws PrismDuplicateToolCallId
     */
    protected function refuseSharedItemId(?string $itemId, ?int $index): void
    {
        $held = $itemId === null ? null : ($this->byItemId[$itemId] ?? null)?->index;

        if ($held !== null && $index !== null && $held !== $index) {
            throw new PrismDuplicateToolCallId;
        }
    }

    /** @throws PrismStreamDecodeException */
    protected function agreeing(StreamedFunctionCall $call, ?string $callId, ?int $index): StreamedFunctionCall
    {
        if (($callId !== null && $call->callId !== $callId) || ($index !== null && $call->index !== null && $call->index !== $index)) {
            throw $this->unplaced();
        }

        return $call;
    }

    /** @throws PrismStreamDecodeException */
    protected function alias(?string $itemId, StreamedFunctionCall $call): void
    {
        if ($itemId === null) {
            return;
        }

        if (isset($this->otherItems[$itemId])) {
            throw $this->unplaced();
        }

        $this->aliases[$itemId] = $call;
        $this->byItemId[$itemId] = $call;
        $call->itemId ??= $itemId;
    }

    /** @param  array<array-key, StreamedFunctionCall>  $calls */
    protected function only(array $calls): ?StreamedFunctionCall
    {
        return count($calls) === 1 ? reset($calls) : null;
    }

    /**
     * The id the call is paired by: its call_id, or its item id when it has
     * no call_id. An empty call_id is refused.
     *
     * @param  array<string, mixed>  $item
     *
     * @throws PrismException
     */
    protected function requireCallId(array $item, ?int $index): string
    {
        $callId = $item['call_id'] ?? $item['id'] ?? null;

        if (! is_string($callId) || $callId === '') {
            throw new PrismException(sprintf(
                'OpenAI function call at output index %d requires a non-empty provider call_id.',
                $index ?? count($this->calls),
            ));
        }

        return $callId;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function item(array $data): array
    {
        /** @var array<string, mixed> $item */
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];

        return $item;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws PrismStreamDecodeException
     */
    protected function index(array $data): ?int
    {
        $index = $data['output_index'] ?? null;

        return $index === null || (is_int($index) && $index >= 0) ? $index : throw $this->unplaced();
    }

    protected function id(mixed $id): ?string
    {
        return is_string($id) && ! ToolCallIds::isEmpty($id) ? $id : null;
    }

    protected function unplaced(): PrismStreamDecodeException
    {
        return PrismStreamDecodeException::unplacedToolCallPiece('OpenAI');
    }
}
