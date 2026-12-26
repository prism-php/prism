<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * A stored call whose arguments were not a JSON object can hold them as one
 * string argument, `raw` or `input`. A complete call can have those arguments
 * too, so only the provider's own block or item for the call, stored beside it,
 * says which one it is: it holds the same text where a complete call has an
 * object.
 */
class StoredArguments
{
    /**
     * Whether two sets of arguments are the same, whatever the order of keys.
     *
     * @param  array<mixed>  $left
     * @param  array<mixed>  $right
     */
    public static function same(array $left, array $right): bool
    {
        $sorted = function (array $arguments) use (&$sorted): array {
            // As text: names like 2, 10 and "1a" have no fixed order otherwise.
            ksort($arguments, SORT_STRING);

            return array_map(fn (mixed $value): mixed => is_array($value) ? $sorted($value) : $value, $arguments);
        };

        return $sorted($left) === $sorted($right);
    }

    /**
     * Whether two calls have the same arguments only once they are decoded:
     * from 2^53 on, one float can stand for several written numbers. A result
     * holds decoded arguments, so it cannot say which of the calls it is of.
     */
    public static function sameOnlyDecoded(?ToolCall $one, ?ToolCall $other): bool
    {
        if (! is_string($one?->arguments) || ! is_string($other?->arguments) || ReplayGuards::canonical($one->argumentsForResult()) !== ReplayGuards::canonical($other->argumentsForResult())) {
            return false;
        }

        // The long numbers as they are written, without those inside a text.
        $numbers = function (string $text): array {
            preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*FAIL)|-?\d[\d.]{15,}(?:e[+-]?\d+)?/i', $text, $found);
            sort($found[0], SORT_STRING);

            return $found[0];
        };

        return $numbers($one->arguments) !== $numbers($other->arguments);
    }

    /**
     * The call as the provider sent it, with arguments that cannot be read,
     * or null when the turn does not prove that it was such a call.
     */
    public static function unreadable(AssistantMessage $message, ToolCall $call): ?ToolCall
    {
        $arguments = $call->hasMalformedArguments() ? [] : $call->arguments();
        $text = count($arguments) === 1 ? ($arguments['raw'] ?? $arguments['input'] ?? null) : null;

        if (! is_string($text)) {
            return null;
        }

        foreach ([['content_blocks', 'tool_use', 'id', $call->id, 'input'], ['output_items', 'function_call', 'call_id', $call->resultId ?? $call->id, 'arguments']] as [$list, $type, $idKey, $id, $field]) {
            $stored = $message->additionalContent[$list] ?? null;

            foreach (is_array($stored) ? $stored : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                if (($item['type'] ?? null) !== $type) {
                    continue;
                }
                if (($item[$idKey] ?? null) !== $id) {
                    continue;
                }
                if (($item['name'] ?? null) !== $call->name) {
                    continue;
                }

                $sent = new ToolCall($call->id, $call->name, $text, $call->resultId, $call->reasoningId, $call->reasoningSummary);

                return ($item[$field] ?? null) === $text && $sent->hasMalformedArguments() ? $sent : null;
            }
        }

        return null;
    }
}
