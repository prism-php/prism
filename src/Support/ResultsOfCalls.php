<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Which call of a conversation each stored result is of. A call has its own id
 * and can have a second one, its call_id; a result carries either or both. An
 * id names the newest step before the result that uses it, there a call that
 * has it as its own id before one that has it as its second. A result whose
 * ids can mean several calls is of none of them. One that names no call is not
 * judged here.
 *
 * @internal
 */
class ResultsOfCalls
{
    /** What the model reads for each call that such a result can mean. */
    public const MAY_HAVE_RUN = 'Tool call was interrupted, it may have run';

    /** @var array<array-key, array<array-key, list<array{array-key, array-key, ToolCall}>>> by message and place the calls a result can mean, each with the place of its step and its own */
    protected array $unclear = [];

    /** @var array<array-key, array<array-key, ToolCall>> by message and place the call of a result that does not carry the call's own id */
    protected array $renamed = [];

    /** @var array<array-key, array<array-key, true>> by step the calls with a result */
    protected array $answered = [];

    /** @var array<array-key, array<array-key, int|false>> by message and place the step of a call whose own id a later step before the result uses again, or false for a text of Prism's own that such a result takes the place of */
    protected array $late = [];

    /** @var array<array-key, array<array-key, array{ToolCall, list<array{array-key, array-key, ToolCall}>}>> by message and place, where the one id that tells whose a result is belongs to other calls too, as the other kind of id: the call it is read for, and the others */
    protected array $shared = [];

    /** @param  array<array-key, mixed>  $messages */
    public function __construct(protected array $messages)
    {
        $own = $second = $both = $texts = [];

        foreach ($messages as $at => $message) {
            foreach ($message instanceof AssistantMessage ? StoredEntries::of($message->toolCalls, ToolCall::class) : [] as $place => $call) {
                $found = [$at, $place, $call];
                $own[$call->id] = [...(($own[$call->id][0][0] ?? null) === $at ? $own[$call->id] : []), $found];

                if ($call->resultId !== null && ! ToolCallIds::isEmpty($call->resultId)) {
                    $second[$call->resultId] = [...(($second[$call->resultId][0][0] ?? null) === $at ? $second[$call->resultId] : []), $found];
                    $both[$call->id][$call->resultId] = $found;
                }
            }

            foreach ($message instanceof ToolResultMessage ? StoredEntries::of($message->toolResults, ToolResult::class) : [] as $place => $result) {
                [$calls, $isUnclear, $others] = self::named($result, $own, $second, $both);

                if ($others !== []) {
                    $this->shared[$at][$place] = [$calls[0][2], $others];
                }

                if ($isUnclear) {
                    $this->unclear[$at][$place] = $calls;
                } elseif (count($calls) === 1) {
                    [$step, $index, $call] = $calls[0];
                    $isText = in_array($result->result, LateResults::TEXTS, true);
                    $before = $texts[$step][$index] ?? false;
                    // Where the call has only such texts, they give way to an output with both its ids.
                    $givesWay = $before !== false && ! $isText && $result->toolCallId === $call->id && $result->toolCallResultId === $call->resultId;

                    if ($others === [] && ($givesWay || ! isset($this->answered[$step][$index])) && $own[$call->id][0][0] !== $step) {
                        $this->late[$at][$place] = (int) $step;

                        foreach ($before ?: [] as [$textAt, $textPlace]) {
                            $this->late[$textAt][$textPlace] = false;
                        }
                    }

                    $texts[$step][$index] = $isText && ($before !== false || ! isset($this->answered[$step][$index])) ? [...($before ?: []), [$at, $place]] : false;
                    $this->answered[$step][$index] = true;

                    if ($others === [] && $call->id !== $result->toolCallId) {
                        $this->renamed[$at][$place] = $call;
                    }
                }
            }
        }
    }

    /**
     * The conversation with each result under the ids and the tool of its
     * call. A result that can mean several calls is left out once each of them
     * has one of its own. The very list it was given when nothing changes.
     *
     * @return array<array-key, mixed>
     */
    public function underOwnIds(): array
    {
        $messages = $this->messages;

        foreach (array_keys($this->renamed + $this->unclear + $this->shared) as $at) {
            $message = $messages[$at];
            $renamed = $this->renamed[$at] ?? [];
            $left = array_filter($this->unclear[$at] ?? [], $this->allAnswered(...));

            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            // Under both ids of its call it would no longer hold the others,
            // so it gets them once each of those has a result.
            foreach ($this->shared[$at] ?? [] as $place => [$call, $others]) {
                $result = $message->toolResults[$place];
                $lacksAnId = $result->toolCallId !== $call->id
                    || ($call->resultId !== null && in_array($result->toolCallResultId, [null, $call->id], true));

                if ($lacksAnId && $this->allAnswered($others)) {
                    $renamed[$place] = $call;
                }
            }

            if ($renamed === [] && $left === []) {
                continue;
            }

            $results = array_diff_key($message->toolResults, $left);

            foreach ($renamed as $place => $call) {
                $result = $message->toolResults[$place];
                $results[$place] = new ToolResult($call->id, $call->name, $result->args, $result->result, $call->resultId, StoredEntries::artifacts($result));
            }

            if ($results === [] && $message->toolApprovalResponses === []) {
                unset($messages[$at]);
            } else {
                $messages[$at] = self::holding($message, $results);
            }
        }

        return count($messages) === count($this->messages) ? $messages : array_values($messages);
    }

    /**
     * The calls of a step that have a result, by index.
     *
     * @return array<array-key, true>
     */
    public function answered(int|string $step): array
    {
        return $this->answered[$step] ?? [];
    }

    /** Whether the result at this place of this message can mean several calls. */
    public function isOfSeveral(int|string $at, int|string $place): bool
    {
        return isset($this->unclear[$at][$place]);
    }

    /** The step of the call that has the result at this place, where a later step uses the call's own id again. False for a text that gives way to such a result. Null for any other, and once the call has an output. */
    public function earlierStep(int|string $at, int|string $place): int|false|null
    {
        return $this->late[$at][$place] ?? null;
    }

    /**
     * Where a result can mean several calls, one of them such as `$counts`
     * says: those without a result, by step and index, and these results, by
     * message and place. A result that can mean a call of the step `$open`
     * is not among the results. Nor is one whose id is of both kinds: it is
     * read for one call, and only the others with that id count.
     *
     * @param  Closure(ToolCall): bool  $counts
     * @return array{array<array-key, array<array-key, true>>, array<array-key, array<array-key, true>>}
     */
    public function ofSeveralCalls(Closure $counts, int|string|null $open = null): array
    {
        $calls = $results = [];

        foreach ($this->unclear as $at => $places) {
            foreach ($places as $place => $named) {
                if (array_filter($named, fn (array $one): bool => $counts($one[2])) === []) {
                    continue;
                }

                foreach ($named as [$step, $index]) {
                    if (! isset($this->answered[$step][$index])) {
                        $calls[$step][$index] = true;
                    }
                }

                if (! in_array($open, array_column($named, 0), true)) {
                    $results[$at][$place] = true;
                }
            }
        }

        foreach (array_merge([], ...array_values($this->shared)) as [, $others]) {
            foreach ($others as [$step, $index, $call]) {
                if ($counts($call) && ! isset($this->answered[$step][$index])) {
                    $calls[$step][$index] = true;
                }
            }
        }

        return [$calls, $results];
    }

    /** @param  list<array{array-key, array-key, ToolCall}>  $calls */
    protected function allAnswered(array $calls): bool
    {
        foreach ($calls as [$step, $index]) {
            if (! isset($this->answered[$step][$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The messages without these results. Each message keeps its place.
     *
     * @param  array<array-key, Message>  $messages
     * @param  array<array-key, array<array-key, true>>  $results  by message and place
     * @return array<array-key, Message>
     */
    public static function without(array $messages, array $results): array
    {
        foreach ($results as $at => $places) {
            if ($messages[$at] instanceof ToolResultMessage) {
                $messages[$at] = self::holding($messages[$at], array_diff_key($messages[$at]->toolResults, $places));
            }
        }

        return $messages;
    }

    /**
     * The calls a result names, whether they are several it can mean, and
     * other calls that have the id telling whose it is as the other kind.
     * Calls of one step that share their own id are not told apart here.
     *
     * @param  array<array-key, list<array{array-key, array-key, ToolCall}>>  $own  the calls of the newest step with an id as their own
     * @param  array<array-key, list<array{array-key, array-key, ToolCall}>>  $second  those with it as their second id
     * @param  array<array-key, array<array-key, array{array-key, array-key, ToolCall}>>  $both  the newest call with an own and a second id
     * @return array{list<array{array-key, array-key, ToolCall}>, bool, list<array{array-key, array-key, ToolCall}>}
     */
    protected static function named(ToolResult $result, array $own, array $second, array $both): array
    {
        [$id, $other] = [$result->toolCallId, $result->toolCallResultId];

        // One text under both ids says no more than one id does.
        if ($other !== null && $other !== $id && isset($both[$id][$other])) {
            return [[$both[$id][$other]], false, []];
        }

        $calls = $own[$id] ?? [];
        $beside = [];
        $several = false;

        // A later step can use the own id of an earlier call as a second id.
        if (isset($second[$id]) && ($calls === [] || $second[$id][0][0] > $calls[0][0])) {
            $calls = [...$calls, ...$second[$id]];
            $several = count($calls) > 1;
        } elseif (isset($second[$id]) && $second[$id][0][0] === $calls[0][0]) {
            $beside = array_values(array_filter($second[$id], fn (array $call): bool => ! in_array($call, $calls, true)));
        }

        if ($other === null || $other === $id || ToolCallIds::isEmpty($other)) {
            return [$calls, $several, $beside];
        }

        // The call_id of a result is a second id first, but can be an own one.
        $seconds = $second[$other] ?? [];
        $owns = array_values(array_filter($own[$other] ?? [], fn (array $call): bool => ! in_array($call, $seconds, true)));
        $others = [...$seconds, ...$owns];
        $common = array_values(array_filter($calls, fn (array $call): bool => in_array($call, $others, true)));

        return match (true) {
            $others === [] => [$calls, $several, $beside],
            $calls === [] && count($seconds) === 1 && ($owns === [] || $owns[0][0] === $seconds[0][0]) => [$seconds, false, $owns],
            $calls === [] => [$others, count($others) > 1, []],
            $common !== [] => [$common, $several && count($common) > 1, []],
            default => [[...$calls, ...$others], true, []],
        };
    }

    /** @param  array<array-key, ToolResult>  $results */
    protected static function holding(ToolResultMessage $message, array $results): ToolResultMessage
    {
        // A message class of the application's own is refused by the maps.
        if ($message::class !== ToolResultMessage::class) {
            return $message;
        }

        ksort($results);
        $copy = new ToolResultMessage(array_values($results), $message->toolApprovalResponses);
        $copy->withProviderOptions($message->providerOptions());

        if ($message->cacheStability() instanceof CacheStability) {
            $copy->withCacheHint($message->cacheStability(), $message->cacheTtl());
        }

        return $copy;
    }
}
