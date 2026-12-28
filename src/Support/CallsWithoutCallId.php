<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use WeakMap;

/**
 * On Responses a call is paired by its call_id. A stored call that has none is
 * paired by its own id, and so is the stored item it came from when it has
 * none either. A result that has none gets that of the one call before it that
 * its id names, as the call's id or as its call_id. A call stored several
 * times under the same two ids is one call here. When the id names no call or
 * several, the result stays without one. An empty call_id is not a missing one.
 *
 * The messages an application reads keep the objects it stored: these ids are
 * for the checks and for the request that is sent.
 *
 * @internal
 */
class CallsWithoutCallId
{
    /** @var WeakMap<Message, Message>|null  by each message made here the stored one it was made from */
    protected static ?WeakMap $stored = null;

    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function pairedByTheirOwnId(array $messages): array
    {
        $callIds = [];

        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage) {
                $turn = [];

                foreach ($message->toolCalls as $call) {
                    $ids = [$call->id, $call->resultId ?? $call->id];

                    if ($ids[0] === $ids[1]) {
                        $turn[$call->id] = true;
                    }

                    // An id that names two calls names none, and so does an empty one.
                    foreach ($ids as $id) {
                        $callIds[$id] = ! ToolCallIds::isEmpty($id) && ($callIds[$id] ?? $ids) === $ids ? $ids : [];
                    }
                }

                $messages[$index] = $turn === [] ? $message : self::madeFrom($message, self::turn($message, $turn));
            }

            if ($message instanceof ToolResultMessage) {
                $messages[$index] = self::madeFrom($message, self::results($message, $callIds));
            }
        }

        return $messages;
    }

    /**
     * The same messages, with the stored one in place of each that only got
     * its ids here.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function asTheyWere(array $messages): array
    {
        foreach (StoredEntries::of($messages, Message::class) as $at => $message) {
            $messages[$at] = self::$stored[$message] ?? $message;
        }

        return $messages;
    }

    protected static function madeFrom(Message $stored, Message $made): Message
    {
        if ($made !== $stored) {
            /** @var WeakMap<Message, Message> $known */
            $known = self::$stored ?? new WeakMap;
            $known[$made] = $stored;
            self::$stored = $known;
        }

        return $made;
    }

    /** @param  array<array-key, true>  $own  the calls paired by their own id */
    protected static function turn(AssistantMessage $message, array $own): AssistantMessage
    {
        $items = $message->additionalContent['output_items'] ?? null;
        $filled = is_array($items) ? array_map(function (mixed $item) use ($own): mixed {
            if (! is_array($item) || ($item['type'] ?? null) !== 'function_call' || isset($item['call_id'])) {
                return $item;
            }

            $id = $item['id'] ?? null;

            return is_string($id) && isset($own[$id]) ? [...$item, 'call_id' => $id] : $item;
        }, $items) : null;
        $calls = array_map(fn (ToolCall $call): ToolCall => $call->resultId === null
            ? new ToolCall($call->id, $call->name, $call->arguments, $call->id, $call->reasoningId, $call->reasoningSummary)
            : $call, $message->toolCalls);

        if ($calls === $message->toolCalls && $filled === $items) {
            return $message;
        }

        return (new AssistantMessage(
            $message->content,
            $calls,
            $filled === null ? $message->additionalContent : [...$message->additionalContent, 'output_items' => $filled],
            $message->toolApprovalRequests,
        ))->withProviderOptions($message->providerOptions());
    }

    /** @param  array<array-key, array{0?: string, 1?: string}>  $callIds  by each id the two ids of the one call it names */
    protected static function results(ToolResultMessage $message, array $callIds): ToolResultMessage
    {
        $results = array_map(fn (ToolResult $result): ToolResult => $result->toolCallResultId === null && isset($callIds[$result->toolCallId][1])
            ? new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $callIds[$result->toolCallId][1], StoredEntries::artifacts($result))
            : $result, $message->toolResults);

        return $results === $message->toolResults
            ? $message
            : (new ToolResultMessage($results, $message->toolApprovalResponses))->withProviderOptions($message->providerOptions());
    }
}
