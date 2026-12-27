<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Where a format pairs a result by the tool's name, the results of one tool
 * answer its calls in order. So the results a step holds for one tool are put
 * in the order of its calls. A result names a call by its id, by the call's
 * second id where no call has that as its own, or, where ids are equal or
 * empty, by its arguments too. Results that name no call of the tool stand
 * behind the others, once each of its calls has one. Where a call has two, or
 * none while such a result is there, they stay in the stored order. The
 * results change places among themselves and nothing else moves.
 *
 * @internal
 */
class ResultsInCallOrder
{
    /**
     * @param  Message[]  $messages
     * @param  bool  $userTurnCloses  whether a user turn ends a step, as the next message with calls always does
     * @return Message[]
     */
    public static function of(array $messages, bool $userTurnCloses = true): array
    {
        $messages = array_values($messages);
        $calls = [];
        $places = [];
        $own = [];

        foreach ($messages as $message) {
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
                $own[$call->id] = true;
            }
        }

        foreach ([...$messages, null] as $at => $message) {
            // A reply in text leaves the step open; a user turn can close it.
            $closes = $message === null || ($userTurnCloses && $message instanceof UserMessage) || ($message instanceof AssistantMessage && $message->toolCalls !== []);

            if ($closes) {
                $messages = self::step($messages, $calls, $places, $own);
                $calls = $message instanceof AssistantMessage ? array_values($message->toolCalls) : [];
                $places = [];
            }

            if ($message instanceof ToolResultMessage) {
                $places[] = $at;
            }
        }

        return $messages;
    }

    /**
     * @param  list<Message>  $messages
     * @param  list<ToolCall>  $calls
     * @param  list<int>  $places  of the step's tool messages
     * @param  array<array-key, true>  $own  the own ids of all calls of the conversation
     * @return list<Message>
     */
    protected static function step(array $messages, array $calls, array $places, array $own): array
    {
        $results = [];

        foreach ($places as $at) {
            $message = $messages[$at];

            // A message class of the application's own is refused by the maps.
            if ($message instanceof ToolResultMessage && $message::class !== ToolResultMessage::class) {
                return $messages;
            }

            foreach ($message instanceof ToolResultMessage ? array_values($message->toolResults) : [] as $result) {
                $results[] = $result;
            }
        }

        $ordered = $results;

        foreach (array_unique(array_map(fn (ToolCall $call): string => $call->name, $calls)) as $name) {
            $named = array_values(array_filter($calls, fn (ToolCall $call): bool => $call->name === $name));
            $slots = array_keys(array_filter($results, fn (ToolResult $result): bool => $result->toolName === $name));
            $order = $extra = [];

            foreach ($slots as $slot) {
                $place = self::callOf($results[$slot], $named, $calls, $own);

                if ($place === null) {
                    $extra[] = $results[$slot];

                    continue;
                }

                if (isset($order[$place])) {
                    continue 2;
                }

                $order[$place] = $results[$slot];
            }

            // A further one would be read as the result of a call without one.
            if ($extra !== [] && count($order) < count($named)) {
                continue;
            }

            ksort($order);

            foreach ([...array_values($order), ...$extra] as $index => $result) {
                $ordered[$slots[$index]] = $result;
            }
        }

        if ($ordered === $results) {
            return $messages;
        }

        foreach ($places as $at) {
            $message = $messages[$at];

            if ($message instanceof ToolResultMessage && $message->toolResults !== []) {
                $copy = new ToolResultMessage(array_splice($ordered, 0, count($message->toolResults)), $message->toolApprovalResponses);
                $copy->withProviderOptions($message->providerOptions());

                if ($message->cacheStability() instanceof CacheStability) {
                    $copy->withCacheHint($message->cacheStability(), $message->cacheTtl());
                }

                $messages[$at] = $copy;
            }
        }

        return array_values($messages);
    }

    /**
     * The one call of a tool that a result names, or null.
     *
     * @param  list<ToolCall>  $calls  of the tool
     * @param  list<ToolCall>  $step  all calls of the step
     * @param  array<array-key, true>  $own  the own ids of all calls of the conversation
     */
    protected static function callOf(ToolResult $result, array $calls, array $step, array $own): ?int
    {
        $places = array_keys(array_filter($calls, fn (ToolCall $call): bool => $call->id === $result->toolCallId));

        if (ToolCallIds::isEmpty($result->toolCallId) || count($places) > 1) {
            $arguments = self::sorted($result->args);
            $places = array_values(array_filter($places, fn (int $place): bool => self::sorted($calls[$place]->argumentsForResult()) === $arguments));
        } elseif ($places === [] && ! isset($own[$result->toolCallId]) && count(array_filter($step, fn (ToolCall $call): bool => $call->resultId === $result->toolCallId)) === 1) {
            $places = array_keys(array_filter($calls, fn (ToolCall $call): bool => $call->resultId === $result->toolCallId));
        }

        return count($places) === 1 ? $places[0] : null;
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    protected static function sorted(array $arguments): array
    {
        if (! array_is_list($arguments)) {
            ksort($arguments, SORT_STRING);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $arguments);
    }
}
