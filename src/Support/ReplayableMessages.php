<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The conversation as a provider can be sent it.
 *
 * A tool call whose arguments could not be parsed cannot go back as written,
 * and a provider requires the call beside its result. Once a later message
 * answers the call, the error is on record and the call is sent with no
 * arguments. A call nobody answered is left alone, so that mapping it still
 * fails with `malformed_tool_call_arguments`.
 */
class ReplayableMessages
{
    /**
     * `$pairing` is the key the request's wire format pairs a tool result by
     * (ToolCallIds::BY_*): the tool call's id unless the format is one that
     * pairs otherwise. A Responses request that continues a stored response
     * may also carry results for calls that response holds.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function of(array $messages, string $pairing = ToolCallIds::BY_ID, bool $continuesStoredResponse = false, bool $userTurnClosesStep = false, bool $callIdsPerResponse = false): array
    {
        $messages = StoredEntries::withEveryDecision($messages);
        $readable = StoredEntries::readable($messages);

        // The checks pass over a call or message that is none. The provider's
        // own map reads the list as it is stored.
        if ($readable !== $messages) {
            self::of($readable, $pairing, $continuesStoredResponse, $userTurnClosesStep, $callIdsPerResponse);

            return self::withoutMalformedArguments((new ResultsOfCalls($messages))->underOwnIds());
        }

        $messages = self::arranged($messages, $pairing, $callIdsPerResponse, sends: true);

        if ($pairing === ToolCallIds::BY_NAME) {
            $messages = ResultsInCallOrder::of($messages);
        }

        self::refuseResultsAnsweringNoCall($messages, $pairing, $pairing === ToolCallIds::BY_CALL_ID && $continuesStoredResponse, $userTurnClosesStep, $callIdsPerResponse);

        return CallsWithoutCallId::asTheyWere(self::withoutUnreadableArguments(self::withoutMalformedArguments($messages)));
    }

    /**
     * The conversation in the order it is stored, where its results do not all
     * pair with a call and no tool runs before the request goes out: the
     * provider decides. A Responses call without a call_id is given its own id,
     * since that format sends none without one. Where the format pairs by the
     * tool's name, the results of one tool behind a step, also behind a user
     * turn, are put in the order of its calls where each has one
     * (ResultsInCallOrder), unless the list holds an entry that is no message
     * or no call.
     *
     * @param  Message[]  $stored
     * @return Message[]
     */
    public static function asStored(array $stored, string $pairing): array
    {
        return match (true) {
            $pairing === ToolCallIds::BY_CALL_ID => CallsWithoutCallId::pairedByTheirOwnId($stored),
            $pairing === ToolCallIds::BY_NAME && StoredEntries::readable($stored) === $stored => ResultsInCallOrder::of($stored, userTurnCloses: false),
            default => $stored,
        };
    }

    /**
     * Whether such a conversation is refused all the same (CallUses, or a
     * result of two calls).
     *
     * @param  Message[]  $stored
     */
    public static function refusedAsStored(array $stored, string $pairing, bool $callIdsPerResponse, bool $callWaits): bool
    {
        $stored = StoredEntries::readable($stored);

        if ($pairing === ToolCallIds::BY_CALL_ID && self::resultOfTwoCalls($stored) instanceof ToolResult) {
            return true;
        }

        return $pairing !== ToolCallIds::BY_NAME && ! $callIdsPerResponse
            && CallUses::refusedAsStored($stored, $pairing === ToolCallIds::BY_CALL_ID, $callWaits);
    }

    /**
     * The same conversation while a step still waits for results. Which result
     * answers which call is not checked yet: that holds only once the results
     * Prism adds are in place.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function beforeResume(array $messages, string $pairing = ToolCallIds::BY_ID, bool $callIdsPerResponse = false): array
    {
        $messages = StoredEntries::withEveryDecision($messages);
        $readable = StoredEntries::readable($messages);

        if ($readable !== $messages) {
            self::beforeResume($readable, $pairing, $callIdsPerResponse);

            return self::withoutMalformedArguments((new ResultsOfCalls($messages))->underOwnIds());
        }

        return self::withoutUnreadableArguments(self::withoutMalformedArguments(self::arranged($messages, $pairing, $callIdsPerResponse)));
    }

    /**
     * An answered call whose arguments could not be parsed, with none. A result
     * answers the newest call before it with its id, and no earlier one. Nothing
     * else changes, and no message changes its place.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function withoutMalformedArguments(array $messages): array
    {
        $answered = [];

        for ($index = count($messages) - 1; $index >= 0; $index--) {
            $message = $messages[$index] ?? null;

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    $answered[$toolResult->toolCallId] = true;
                }

                continue;
            }
            if (! $message instanceof AssistantMessage) {
                continue;
            }
            if ($answered === []) {
                continue;
            }

            $toolCalls = array_map(
                fn (ToolCall $toolCall): ToolCall => isset($answered[$toolCall->id])
                    ? $toolCall->withoutMalformedArguments()
                    : $toolCall,
                $message->toolCalls,
            );

            foreach ($message->toolCalls as $toolCall) {
                unset($answered[$toolCall->id]);
            }

            if ($toolCalls !== $message->toolCalls) {
                $messages[$index] = $message->withToolCalls($toolCalls);
            }
        }

        return $messages;
    }

    /**
     * Each stored result beside its call, and a turn that is stored several
     * times once.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    protected static function arranged(array $messages, string $pairing, bool $callIdsPerResponse, bool $sends = false): array
    {
        ToolCallIdText::refuseAlikeIn($messages);
        $messages = (new ResultsOfCalls($messages))->underOwnIds();

        if ($pairing === ToolCallIds::BY_CALL_ID) {
            // Before a resume its calls are still to get the text that they
            // may have run; then the result is not sent.
            $ofTwoCalls = $sends ? self::resultOfTwoCalls($messages) : null;

            if ($ofTwoCalls instanceof ToolResult) {
                throw PrismUnresolvedToolResult::ofTwoCalls($ofTwoCalls);
            }

            $messages = CallsWithoutCallId::pairedByTheirOwnId($messages);
        }

        $messages = LateResults::besideTheirCalls($messages, namesPair: $sends && $pairing === ToolCallIds::BY_NAME, callIdsPair: $pairing === ToolCallIds::BY_CALL_ID, sends: $sends);

        // Where an id names one call of the conversation, a second turn under it
        // is refused. A copy of the first turn is not a second call.
        if ($pairing === ToolCallIds::BY_NAME || $callIdsPerResponse) {
            return $messages;
        }

        $once = CallCopies::sentOnce($messages);

        // Which step is the newest is told with the copies still there: a step
        // before a copy of another turn was replaced and does not wait.
        return $sends || self::newestCallIds($once) === self::newestCallIds($messages) ? $once : $messages;
    }

    /**
     * The ids of the calls of the newest step.
     *
     * @param  Message[]  $messages
     * @return list<string>
     */
    protected static function newestCallIds(array $messages): array
    {
        foreach (array_reverse($messages) as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                return array_values(array_map(fn (ToolCall $call): string => $call->id, $message->toolCalls));
            }
        }

        return [];
    }

    /**
     * The first stored result whose ids both name a call of the conversation, by
     * its id or its call_id, and no call has them both. Sent under its call_id,
     * such a result would answer another call than its id says.
     *
     * @param  Message[]  $messages
     */
    protected static function resultOfTwoCalls(array $messages): ?ToolResult
    {
        $named = [];
        $place = 0;

        foreach ($messages as $message) {
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
                $place++;

                foreach ([$call->id, $call->resultId] as $id) {
                    if (! ToolCallIds::isEmpty($id)) {
                        $named[$id][$place] = true;
                    }
                }
            }
        }

        foreach ($messages as $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $sets = [$named[$result->toolCallId] ?? [], $named[$result->toolCallResultId ?? ''] ?? []];

                if ($result->toolCallId === $result->toolCallResultId) {
                    continue;
                }

                // The shorter one first: an id can be used by many calls.
                usort($sets, fn (array $one, array $other): int => count($one) <=> count($other));

                if ($sets[0] !== [] && array_intersect_key(...$sets) === []) {
                    return $result;
                }
            }
        }

        return null;
    }

    /**
     * A stored call whose arguments the turn proves unreadable is sent with
     * none once it has its one result, under its id and its name. Without
     * one it is left as it is, and mapping it fails.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    protected static function withoutUnreadableArguments(array $messages): array
    {
        $results = [];

        foreach (array_reverse($messages, true) as $index => $message) {
            if ($message instanceof ToolResultMessage) {
                $results = [...$results, ...$message->toolResults];
            }

            if (! $message instanceof AssistantMessage) {
                continue;
            }
            if ($message->toolCalls === []) {
                continue;
            }

            $toolCalls = array_map(function (ToolCall $call) use ($message, $results): ToolCall {
                $own = array_values(array_filter($results, fn (ToolResult $result): bool => $result->toolCallId === $call->id
                    || ($call->resultId !== null && $result->toolCallResultId === $call->resultId)));

                return count($own) === 1 && $own[0]->toolName === $call->name
                    ? StoredArguments::unreadable($message, $call)?->withoutMalformedArguments() ?? $call
                    : $call;
            }, $message->toolCalls);

            if ($toolCalls !== $message->toolCalls) {
                $messages[$index] = $message->withToolCalls($toolCalls);
            }

            $results = [];
        }

        return $messages;
    }

    /**
     * A tool result is sent under one id: its call_id in the OpenAI Responses
     * format, its tool call id in every format that pairs by id. That id must
     * name a call made before the result, and it is the only id judged here: the
     * other id a result carries is not sent. A result with no key to send is
     * refused, as is a call with no id where the format pairs by id, and a
     * result that names no earlier call, none at all or only one made later.
     * Within one step no two calls share the key and no call is answered
     * twice: that is refused as a duplicate, before anything else. Where the
     * format pairs by tool name, results pair by name with the calls of the
     * assistant message before them (ToolCallIds::refuseUnpairableByName).
     * An id that appears only in a turn's stored content is no call of the
     * request, whichever stored list holds it. A result before the first turn
     * with calls answers one the application cut away, and is sent as it is:
     * the provider has taken the conversation like that. A Responses request that
     * continues a stored response may carry a result naming no call of the
     * request at all, which answers a call that response holds.
     *
     * @param  Message[]  $messages
     *
     * @throws PrismDuplicateToolCallId
     * @throws PrismUnresolvedToolResult
     */
    protected static function refuseResultsAnsweringNoCall(array $messages, string $pairing, bool $continuesStoredResponse, bool $userTurnClosesStep = false, bool $callIdsPerResponse = false): void
    {
        // A format that pairs by name pairs every result by its name.
        if ($pairing === ToolCallIds::BY_NAME) {
            ToolCallIds::refuseUnpairableByName($messages);

            return;
        }

        $responsesFormat = $pairing === ToolCallIds::BY_CALL_ID;

        ToolCallIds::refuseEmptyIds($messages, $responsesFormat);
        ToolCallIds::refuseRepeatedCalls($messages, $responsesFormat, acrossSteps: ! $callIdsPerResponse);

        $usable = fn (?string $name): bool => ! ToolCallIds::isEmpty($name);
        $named = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    foreach ([$call->id, $call->resultId] as $name) {
                        if ($usable($name)) {
                            $named[$name] = true;
                        }
                    }
                }
            }
        }

        $before = [];
        $answered = [];
        $unresolved = false;
        $callsSeen = false;

        foreach ($messages as $message) {
            $callsSeen = $callsSeen || ($message instanceof AssistantMessage && CallUses::callIds($message, $responsesFormat) !== []);

            // Responses keys a call_id across the conversation: a result may
            // answer any call before it. Elsewhere a result answers a call of
            // its own step, the assistant message that made calls last; a
            // reply in text leaves the step open, and so does a user turn,
            // except where results belong in the turn right after their call.
            if ($message instanceof AssistantMessage) {
                if ($responsesFormat) {
                    $answered = [];
                } elseif ($message->toolCalls !== []) {
                    $before = $answered = [];
                }

                foreach ($message->toolCalls as $call) {
                    $before[$call->id] = true;

                    if ($responsesFormat && $call->resultId !== null) {
                        $before[$call->resultId] = true;
                    }
                }

                continue;
            }

            if ($message instanceof UserMessage && $userTurnClosesStep) {
                $before = [];
                $answered = [];

                continue;
            }

            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            foreach ($message->toolResults as $result) {
                // Only the key the format sends is judged: the other id a
                // result carries is not on the wire and pairs nothing.
                $sent = $responsesFormat ? $result->toolCallResultId : $result->toolCallId;

                // The key is sent as the pairing, so one is required.
                if (! $usable($sent)) {
                    $unresolved = true;

                    continue;
                }

                if (! $callsSeen) {
                    continue;
                }

                if (isset($answered[$sent])) {
                    throw new PrismDuplicateToolCallId;
                }

                $answered[$sent] = true;

                if (isset($before[$sent])) {
                    continue;
                }

                if ($continuesStoredResponse && ! isset($named[$sent])) {
                    continue;
                }

                $unresolved = true;
            }
        }

        if ($unresolved) {
            throw new PrismUnresolvedToolResult;
        }
    }
}
