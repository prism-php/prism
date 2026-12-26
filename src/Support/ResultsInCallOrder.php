<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Where a format pairs a result by the tool's name, the results of one tool
 * answer its calls in order. So the results a step holds for one tool are put
 * in the order of its calls. Each must name exactly one of these calls: by an
 * id no other call or result has, or, where ids are equal or empty, also by
 * arguments no other call or result has. Otherwise they stay in the stored
 * order. The results change places among themselves and nothing else moves.
 *
 * @internal
 */
class ResultsInCallOrder
{
    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function of(array $messages): array
    {
        $messages = array_values($messages);
        $calls = [];
        $places = [];

        foreach ([...$messages, null] as $at => $message) {
            // A reply in text leaves the step open; a user turn closes it.
            $closes = $message === null || $message instanceof UserMessage || ($message instanceof AssistantMessage && $message->toolCalls !== []);

            if ($closes) {
                $messages = self::step($messages, $calls, $places);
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
     * @return list<Message>
     */
    protected static function step(array $messages, array $calls, array $places): array
    {
        $results = [];

        foreach ($places as $at) {
            $message = $messages[$at];

            foreach ($message instanceof ToolResultMessage ? array_values($message->toolResults) : [] as $result) {
                $results[] = $result;
            }
        }

        $ordered = $results;

        foreach (array_unique(array_map(fn (ToolCall $call): string => $call->name, $calls)) as $name) {
            $named = array_values(array_filter($calls, fn (ToolCall $call): bool => $call->name === $name));
            $slots = array_keys(array_filter($results, fn (ToolResult $result): bool => $result->toolName === $name));
            $order = [];

            foreach ($slots as $slot) {
                $place = self::callOf($results[$slot], $named, array_map(fn (int $at): ToolResult => $results[$at], $slots));

                if ($place === null) {
                    continue 2;
                }

                $order[$place] = $results[$slot];
            }

            ksort($order);

            foreach (array_values($order) as $index => $result) {
                $ordered[$slots[$index]] = $result;
            }
        }

        if ($ordered === $results) {
            return $messages;
        }

        foreach ($places as $at) {
            $message = $messages[$at];

            if ($message instanceof ToolResultMessage && $message->toolResults !== []) {
                $messages[$at] = (new ToolResultMessage(array_splice($ordered, 0, count($message->toolResults)), $message->toolApprovalResponses))->withProviderOptions($message->providerOptions());
            }
        }

        return array_values($messages);
    }

    /**
     * The one call of a tool that a result names, or null.
     *
     * @param  list<ToolCall>  $calls  of the tool
     * @param  list<ToolResult>  $results  of the tool
     */
    protected static function callOf(ToolResult $result, array $calls, array $results): ?int
    {
        $places = array_keys(array_filter($calls, fn (ToolCall $call): bool => $call->id === $result->toolCallId));
        $same = array_filter($results, fn (ToolResult $other): bool => $other->toolCallId === $result->toolCallId);

        if (ToolCallIds::isEmpty($result->toolCallId) || count($places) > 1) {
            $arguments = self::sorted($result->args);
            $places = array_values(array_filter($places, fn (int $place): bool => self::sorted($calls[$place]->argumentsForResult()) === $arguments));
            $same = array_filter($same, fn (ToolResult $other): bool => self::sorted($other->args) === $arguments);
        }

        return count($places) === 1 && count($same) === 1 ? $places[0] : null;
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
