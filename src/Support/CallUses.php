<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Some servers number the calls of every reply from the start, so one id names
 * several calls of a conversation. Each is a use of the id. In a stored
 * conversation a result belongs to the use of its own step, the assistant
 * message that made calls last. A new call can have an id once every call
 * under it has a result of its own.
 *
 * @internal
 */
class CallUses
{
    /**
     * @param  Message[]  $messages
     *
     * @throws PrismDuplicateToolCallId
     */
    public static function refuseOpenRepeats(array $messages, bool $responsesFormat): void
    {
        foreach (self::callRepeats($messages, $responsesFormat) as [$use]) {
            if (count($use['results']) !== 1) {
                throw new PrismDuplicateToolCallId;
            }
        }
    }

    /**
     * The ids of calls that have just arrived, on Responses the call ids and
     * the item ids, each as a key of its own. One is free when every call the
     * conversation holds under it has a result of its own. A result whose call
     * is gone holds no id.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  Message[]  $messages
     *
     * @throws PrismDuplicateToolCallId
     */
    public static function refuseHeld(array $toolCalls, array $messages, bool $responsesFormat): void
    {
        $messages = array_values($messages);
        $arrived = new AssistantMessage('', $toolCalls);

        $keys = [self::callKey($responsesFormat)];

        if ($responsesFormat) {
            $keys[] = [
                self::itemIds(...),
                fn (ToolCall $call): ?string => $call->resultId === null ? null : $call->id,
                fn (ToolResult $result): ?string => $result->toolCallResultId === null ? null : $result->toolCallId,
            ];
        }

        foreach ($keys as [$idsOf, $idOf, $resultIdOf]) {
            foreach (array_keys($idsOf($arrived)) as $id) {
                if (! self::everyCallHasItsResult($messages, (string) $id, $idsOf, $idOf, $resultIdOf)) {
                    throw new PrismDuplicateToolCallId;
                }
            }
        }
    }

    /**
     * Whether a conversation that cannot be paired is refused although no
     * tool runs before it is sent. On Responses, where an id is one key for
     * the whole request, one with an id used again before its call had a
     * result, while a call waits for a decision or unless the later call has
     * its own result directly after it, or every call under the id has one.
     *
     * @param  Message[]  $messages  as they are stored
     */
    public static function refusedAsStored(array $messages, bool $responsesFormat, bool $callWaits): bool
    {
        $key = self::callKey($responsesFormat);

        foreach (self::callRepeats($messages, $responsesFormat) as [$use, $next]) {
            if (! $responsesFormat) {
                continue;
            }
            if ($use['results'] !== []) {
                continue;
            }
            $id = $next['call'] instanceof ToolCall ? $key[1]($next['call']) : null;

            $own = self::hasItsOwnResult($next) && ! StoredArguments::sameOnlyDecoded($use['call'], $next['call']);

            if ($callWaits || (! $own && ($id === null || ! self::everyCallHasItsResult(array_values($messages), $id, ...$key)))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, ?ToolCall> the ids a result of the step can name; null: only the stored content holds the id */
    public static function callIds(AssistantMessage $message, bool $responsesFormat): array
    {
        return self::ids(
            $message,
            fn (ToolCall $call): string => $responsesFormat ? ($call->resultId ?? $call->id) : $call->id,
            ...($responsesFormat ? ['output_items', 'function_call', 'call_id'] : ['content_blocks', 'tool_use', 'id']),
        );
    }

    /**
     * What names a call for its result: the ids of a step, and the id of a
     * call and of a result.
     *
     * @return array{callable(AssistantMessage): array<array-key, ?ToolCall>, callable(ToolCall): ?string, callable(ToolResult): ?string}
     */
    protected static function callKey(bool $responsesFormat): array
    {
        return [
            fn (AssistantMessage $message): array => self::callIds($message, $responsesFormat),
            fn (ToolCall $call): string => $responsesFormat ? ($call->resultId ?? $call->id) : $call->id,
            fn (ToolResult $result): string => $responsesFormat ? ($result->toolCallResultId ?? $result->toolCallId) : $result->toolCallId,
        ];
    }

    /**
     * Whether every call under an id has a result of its own, from those after
     * it. A call alone under the id has the first result that comes: the id
     * says enough. Among several, a result goes to a call with its tool and
     * its arguments that has none yet; calls alike in both are as good as each
     * other, so the first one serves. A result can also carry the id of one call
     * alone, on Responses its item id: then it is for no other call, and may
     * leave the arguments out. Once each has one, they are finished,
     * and a later call begins anew. This tells only whether a new call can
     * have the id: a result is never a decision.
     *
     * @param  list<Message>  $messages
     * @param  callable(AssistantMessage): array<array-key, ?ToolCall>  $idsOf
     * @param  callable(ToolCall): ?string  $idOf
     * @param  callable(ToolResult): ?string  $resultIdOf
     */
    protected static function everyCallHasItsResult(array $messages, string $id, callable $idsOf, callable $idOf, callable $resultIdOf): bool
    {
        $open = $held = [];
        $several = false;

        foreach ($messages as $message) {
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
                $held[$call->id] = ($held[$call->id] ?? 0) + 1;
            }
        }

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                $calls = array_values(array_filter($message->toolCalls, fn (ToolCall $call): bool => $idOf($call) === $id));

                // Only the stored content holds the id, and names no call.
                if ($calls === [] && array_key_exists($id, $idsOf($message))) {
                    $calls = [null];
                }

                $several = $open === [] ? count($calls) > 1 : $several || $calls !== [];
                $open = [...$open, ...$calls];
            }

            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                if ($resultIdOf($result) !== $id) {
                    continue;
                }

                foreach ($open as $at => $call) {
                    if (! $several || ($call instanceof ToolCall && self::answers($result, $call, ($held[$result->toolCallId] ?? 0) === 1))) {
                        unset($open[$at]);

                        break;
                    }
                }
            }
        }

        return $open === [];
    }

    /** @param  bool  $namesOne  whether the result carries the id of one stored call alone */
    protected static function answers(ToolResult $result, ToolCall $call, bool $namesOne): bool
    {
        if ($call->name !== $result->toolName || ($namesOne && $call->id !== $result->toolCallId)) {
            return false;
        }

        return ($namesOne && $result->args === []) || StoredArguments::same($result->args, $call->argumentsForResult());
    }

    /**
     * @param  Message[]  $messages
     * @return list<array{array{at: int, turn: AssistantMessage, call: ?ToolCall, results: list<array{int, ToolResult}>}, array{at: int, turn: AssistantMessage, call: ?ToolCall, results: list<array{int, ToolResult}>}}>
     */
    protected static function callRepeats(array $messages, bool $responsesFormat): array
    {
        return self::repeats(
            array_values($messages),
            fn (AssistantMessage $message): array => self::callIds($message, $responsesFormat),
            fn (ToolResult $result): ?string => $responsesFormat ? $result->toolCallResultId : $result->toolCallId,
        );
    }

    /**
     * Each use of an id with the next one, and the results in their steps.
     *
     * @param  list<Message>  $messages
     * @param  callable(AssistantMessage): array<array-key, ?ToolCall>  $idsOf  the ids of a step, each with its call
     * @param  callable(ToolResult): ?string  $idOf
     * @return list<array{array{at: int, turn: AssistantMessage, call: ?ToolCall, results: list<array{int, ToolResult}>}, array{at: int, turn: AssistantMessage, call: ?ToolCall, results: list<array{int, ToolResult}>}}>
     */
    protected static function repeats(array $messages, callable $idsOf, callable $idOf): array
    {
        $uses = $newest = $pairs = [];
        $step = -1;

        foreach ($messages as $at => $message) {
            if ($message instanceof AssistantMessage) {
                $ids = $idsOf($message);
                $step = $ids === [] ? $step : $at;

                foreach ($ids as $id => $call) {
                    if (isset($newest[$id])) {
                        $pairs[] = [$newest[$id], count($uses)];
                    }

                    $newest[$id] = count($uses);
                    $uses[] = ['at' => $at, 'turn' => $message, 'call' => $call, 'results' => []];
                }
            }

            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $id = $idOf($result);

                if (ToolCallIds::isEmpty($id)) {
                    continue;
                }

                if (isset($newest[$id]) && $uses[$newest[$id]]['at'] === $step) {
                    $uses[$newest[$id]]['results'][] = [$at, $result];
                }
            }
        }

        return array_map(fn (array $pair): array => [$uses[$pair[0]], $uses[$pair[1]]], $pairs);
    }

    /**
     * Whether the one result of a call stands directly after its turn and has
     * its name and arguments.
     *
     * @param  array{at: int, turn: AssistantMessage, call: ?ToolCall, results: list<array{int, ToolResult}>}  $use
     */
    protected static function hasItsOwnResult(array $use): bool
    {
        $call = $use['call'];

        return $call instanceof ToolCall
            && count($use['results']) === 1
            && $use['results'][0][0] === $use['at'] + 1
            && $use['results'][0][1]->toolName === $call->name
            && StoredArguments::same($use['results'][0][1]->args, $call->argumentsForResult());
    }

    /** @return array<array-key, ?ToolCall> */
    protected static function itemIds(AssistantMessage $message): array
    {
        return self::ids($message, fn (ToolCall $call): ?string => $call->resultId === null ? null : $call->id, 'output_items', 'function_call', 'id');
    }

    /**
     * @param  callable(ToolCall): ?string  $idOf
     * @return array<array-key, ?ToolCall>
     */
    protected static function ids(AssistantMessage $message, callable $idOf, string $list, string $type, string $key): array
    {
        $ids = [];

        foreach ($message->toolCalls as $call) {
            $id = $idOf($call);

            if (! ToolCallIds::isEmpty($id)) {
                $ids[(string) $id] = $call;
            }
        }

        $stored = $message->additionalContent[$list] ?? null;

        foreach (is_array($stored) ? $stored : [] as $item) {
            $id = is_array($item) && ($item['type'] ?? null) === $type ? $item[$key] ?? null : null;

            if (is_string($id) && ! ToolCallIds::isEmpty($id)) {
                $ids[$id] ??= null;
            }
        }

        return $ids;
    }
}
