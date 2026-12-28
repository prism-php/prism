<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Where the results Prism adds go in the messages an application gets back.
 * What the application stored keeps its order there, whatever order the
 * request needs.
 *
 * @internal
 */
class StoredResults
{
    /**
     * For the newest step with tool calls: what is recorded after it becomes
     * one tool message at the end, with the added results last.
     *
     * @param  Message[]  $stored
     * @param  ToolResult[]  $added
     * @return list<Message>
     */
    public static function afterNewestStep(array $stored, array $added): array
    {
        $stored = array_values($stored);
        $newest = array_key_last(self::steps($stored)) ?? count($stored);
        $kept = $results = $responses = [];

        foreach ($stored as $at => $message) {
            if ($at > $newest && $message instanceof ToolResultMessage) {
                $results = [...$results, ...array_values($message->toolResults)];
                $responses = [...$responses, ...array_values($message->toolApprovalResponses)];
            } else {
                $kept[] = $message;
            }
        }

        return [...$kept, new ToolResultMessage([...$results, ...array_values($added)], $responses)];
    }

    /**
     * For earlier steps: at the end of the last tool message before the next
     * step, or directly after the step when there is none. A step is found by
     * the ids of its calls, and by its turn among the steps that share them.
     *
     * @param  Message[]  $stored
     * @param  Message[]  $sent  the messages the added results are numbered by
     * @param  array<int, list<ToolResult>>  $added  by the place of the step in `$sent`
     * @return list<Message>
     */
    public static function afterEarlierSteps(array $stored, array $sent, array $added): array
    {
        $stored = array_values($stored);
        $steps = self::steps($stored);
        $places = array_keys($steps);
        $insert = [];

        foreach (self::steps(array_values($sent)) as $at => $step) {
            $place = array_search($step, $steps, true);
            if ($place === false) {
                continue;
            }
            if (! isset($added[$at])) {
                continue;
            }

            $next = $places[(int) array_search($place, $places, true) + 1] ?? count($stored);
            $last = null;

            for ($i = $place + 1; $i < $next; $i++) {
                $last = $stored[$i] instanceof ToolResultMessage ? $i : $last;
            }

            $existing = $last === null ? null : $stored[$last];

            if ($existing instanceof ToolResultMessage) {
                $stored[$last] = new ToolResultMessage([...array_values($existing->toolResults), ...$added[$at]], $existing->toolApprovalResponses);
            } else {
                $insert[$place] = new ToolResultMessage($added[$at]);
            }
        }

        $placed = [];

        foreach ($stored as $at => $message) {
            $placed[] = $message;

            if (isset($insert[$at])) {
                $placed[] = $insert[$at];
            }
        }

        return $placed;
    }

    /**
     * @param  list<Message>  $messages
     * @return array<int, list<string|int>> the ids of a step's calls and which step with them it is, by its place
     */
    protected static function steps(array $messages): array
    {
        $steps = $seen = [];

        foreach ($messages as $at => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $ids = array_map(fn (ToolCall $call): string => $call->id, array_values($message->toolCalls));
                $key = (string) json_encode($ids, JSON_INVALID_UTF8_SUBSTITUTE);
                $steps[$at] = [...$ids, $seen[$key] = ($seen[$key] ?? 0) + 1];
            }
        }

        return $steps;
    }
}
