<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Providers\Gemini\Maps\MessageMap as GeminiMessageMap;
use Prism\Prism\Providers\Ollama\Maps\MessageMap as OllamaMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as ResponsesMessageMap;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The key a wire format pairs a tool result with its call by.
 */
class ToolCallIds
{
    /** The tool call's own id: every format not listed below. */
    public const BY_ID = 'id';

    /** The tool name, for a call with no id. */
    public const BY_NAME = 'name';

    /** The OpenAI Responses call_id. */
    public const BY_CALL_ID = 'call_id';

    /**
     * The formats that pair a result otherwise than by the tool call's id,
     * by the mapper that writes them. The list is closed: a mapper not on it
     * pairs by id.
     */
    private const PAIRING = [
        GeminiMessageMap::class => self::BY_NAME,
        OllamaMessageMap::class => self::BY_NAME,
        ResponsesMessageMap::class => self::BY_CALL_ID,
    ];

    /**
     * The codepoints an id may be made of and still be empty: whitespace,
     * line and paragraph separators, and the zero-width and format characters
     * that render as nothing. Listed one by one, so the set is the same in
     * every language: a language's own notion of whitespace differs.
     */
    /** @var (Closure(): string)|null */
    private static ?Closure $idFactory = null;

    public const INVISIBLE = [
        0x0000, 0x0009, 0x000A, 0x000B, 0x000C, 0x000D, 0x0020, 0x0085, 0x00A0, 0x1680,
        0x2000, 0x2001, 0x2002, 0x2003, 0x2004, 0x2005, 0x2006, 0x2007, 0x2008, 0x2009,
        0x200A, 0x200B, 0x200C, 0x200D, 0x2028, 0x2029, 0x202F, 0x205F, 0x3000, 0xFEFF,
    ];

    /**
     * Whether an id names nothing: it is missing, or made of nothing but
     * INVISIBLE codepoints. An id with any other character in it is an id,
     * sent and compared exactly as written, never trimmed.
     */
    /**
     * The ids of the calls one response makes, as Prism reports them: the id
     * the provider gave, unless it gave none or one an earlier call of the
     * response already has, in which case a new one is minted. Every call of
     * a step can then be told apart, on formats whose wire carries no id.
     *
     * @param  list<mixed>  $given
     * @param  list<string>  $taken  ids calls of the response already hold
     * @return list<string>
     */
    public static function received(array $given, string $prefix, array $taken = []): array
    {
        $seen = array_fill_keys($taken, true);
        $ids = [];

        foreach ($given as $id) {
            if (! is_string($id) || self::isEmpty($id) || isset($seen[$id])) {
                // A minted id is checked like any other: it is minted again
                // until no call of the response holds it.
                do {
                    $id = self::$idFactory instanceof Closure ? (self::$idFactory)() : EventID::generate($prefix);
                } while (isset($seen[$id]) || self::isEmpty($id));
            }

            $seen[$id] = true;
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * The id of a call as a provider sent it: the string it gave, or an
     * empty one when it gave none. An empty id is given one by
     * receivedOnChat() on the formats that pair a result by the call's id.
     */
    public static function receivedId(mixed $id): string
    {
        return is_string($id) ? $id : '';
    }

    /**
     * Every tool call id, and every id a tool result answers, that the
     * messages already hold: an id given on arrival is never one of these.
     *
     * @param  array<int, Message>  $messages
     * @return list<string>
     */
    public static function held(array $messages): array
    {
        $ids = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $toolCall) {
                    $ids[] = $toolCall->id;
                }
            }

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    $ids[] = $toolResult->toolCallId;
                }
            }
        }

        return $ids;
    }

    /**
     * Where a result pairs with its call by an id, a call can arrive under an
     * id the conversation already holds once every call under it has a result
     * of its own (CallUses). Otherwise a result could not say which of them it
     * answers, and the step is refused before any call of it runs. On
     * Responses the call_id and the item id are separate keys, and
     * one equal to the other is not held. The assistant message a handler has
     * already stored for this very step ($stored, or the one that holds these
     * very calls) is not history.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<int, Message>  $messages
     *
     * @throws PrismDuplicateToolCallId
     */
    public static function refuseHeldOnArrival(array $toolCalls, array $messages, string $pairing, bool $stored = false): void
    {
        if ($pairing === self::BY_NAME || $toolCalls === []) {
            return;
        }

        $last = end($messages);

        if ($last instanceof AssistantMessage && $last->toolCalls !== []) {
            $ids = array_map(fn (ToolCall $call): string => $call->id, $last->toolCalls);
            $own = array_filter($toolCalls, fn (ToolCall $call): bool => $stored ? in_array($call->id, $ids, true) : in_array($call, $last->toolCalls, true));

            if (count($own) === count($toolCalls)) {
                array_pop($messages);
            }
        }

        CallUses::refuseHeld($toolCalls, $messages, $pairing === self::BY_CALL_ID);
    }

    /**
     * Replaces the ids received() and receivedOnChat() mint, so that a test
     * can force one to collide. Null restores the default.
     *
     * @param  (Closure(): string)|null  $factory
     */
    public static function createIdsUsing(?Closure $factory): void
    {
        self::$idFactory = $factory;
    }

    /**
     * The calls of one Chat Completions response, as Prism reports them: a
     * call that arrived with no id, an empty one or one of only invisible
     * characters is given one, distinct from every other id in the response
     * and from every tool call id the request's messages already hold. The
     * form is "call_" and 32 lower-case hex digits unless the provider mints
     * its own. A provider that numbers each response's calls afresh also has
     * an id given anew when the history or an earlier call of the response
     * holds it. Every other id is kept as it came. Only calls as they arrive
     * pass through here; a stored call is never given an id.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, ToolCall>  $toolCalls
     * @param  array<int, Message>  $history  the request's messages before this response
     * @param  (Closure(): string)|null  $mint  a provider whose wire accepts only
     *                                          ids of its own form mints them here
     * @param  bool  $perResponse  the provider numbers each response's calls
     *                             afresh: an id the history or an earlier call
     *                             of the response holds is given a new one too
     * @return array<TKey, ToolCall>
     */
    public static function receivedOnChat(array $toolCalls, array $history = [], ?Closure $mint = null, bool $perResponse = false): array
    {
        $held = array_fill_keys(self::held($history), true);
        $taken = $held;

        foreach ($toolCalls as $toolCall) {
            $taken[$toolCall->id] = true;
        }

        $mint ??= static fn (): string => 'call_'.bin2hex(random_bytes(16));
        $earlier = [];

        foreach ($toolCalls as $key => $toolCall) {
            $reused = $perResponse && (isset($held[$toolCall->id]) || isset($earlier[$toolCall->id]));
            $earlier[$toolCall->id] = true;

            if (! $reused && ! self::isEmpty($toolCall->id)) {
                continue;
            }

            do {
                $id = self::$idFactory instanceof Closure ? (self::$idFactory)() : $mint();
            } while (isset($taken[$id]) || self::isEmpty($id));

            $taken[$id] = true;
            $toolCalls[$key] = new ToolCall($id, $toolCall->name, $toolCall->arguments, $toolCall->resultId, $toolCall->reasoningId, $toolCall->reasoningSummary);
        }

        return $toolCalls;
    }

    /**
     * An id in the only form Mistral accepts: nine ASCII letters and digits.
     */
    public static function mistralId(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $id = '';

        for ($i = 0; $i < 9; $i++) {
            $id .= $alphabet[random_int(0, 61)];
        }

        return $id;
    }

    /**
     * The name of a call as a provider sent it: the string it gave, or an
     * empty one when it gave none. A call with an empty name names no tool and
     * is refused before any call of its step runs.
     */
    public static function receivedName(mixed $name): string
    {
        return is_string($name) ? $name : '';
    }

    public static function isEmpty(mixed $id): bool
    {
        if (! is_string($id)) {
            return true;
        }

        // An id that starts with a visible ASCII character has one, whatever follows.
        if ($id !== '' && ord($id[0]) > 0x20 && ord($id[0]) < 0x7F) {
            return false;
        }

        $characters = preg_split('//u', $id, -1, PREG_SPLIT_NO_EMPTY);

        // Text that is not UTF-8 is not made of invisible characters.
        if ($characters === false) {
            return false;
        }

        foreach ($characters as $character) {
            if (! in_array(mb_ord($character, 'UTF-8'), self::INVISIBLE, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where a format sends an id, every call and result carries one that is
     * not empty, and so does every stored server tool block. Said before
     * anything else about the request.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismInvalidToolCallId
     */
    public static function refuseEmptyIds(array $messages, bool $responsesFormat): void
    {
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    if (self::isEmpty($responsesFormat ? ($call->resultId ?? $call->id) : $call->id)) {
                        throw new PrismInvalidToolCallId;
                    }
                }

                $blocks = $message->additionalContent['content_blocks'] ?? null;

                foreach (is_array($blocks) ? $blocks : [] as $block) {
                    $type = is_array($block) ? ($block['type'] ?? null) : null;
                    $key = match (true) {
                        $type === 'server_tool_use' => 'id',
                        is_string($type) && $type !== 'tool_result' && str_ends_with($type, '_tool_result') => 'tool_use_id',
                        default => null,
                    };

                    if ($key !== null && self::isEmpty($block[$key] ?? null)) {
                        throw new PrismInvalidToolCallId;
                    }
                }
            }

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    if (self::isEmpty($responsesFormat ? $result->toolCallResultId : $result->toolCallId)) {
                        throw new PrismInvalidToolCallId;
                    }
                }
            }
        }
    }

    /**
     * @param  class-string  $mapper
     * @return self::BY_*
     */
    public static function pairingFor(string $mapper): string
    {
        return self::PAIRING[$mapper] ?? self::BY_ID;
    }

    /**
     * A format that pairs by id sends this id: an empty one pairs nothing.
     *
     * @throws PrismInvalidToolCallId
     */
    public static function sent(string $id): string
    {
        if (self::isEmpty($id)) {
            throw new PrismInvalidToolCallId;
        }

        return $id;
    }

    /**
     * Within one step the key a result pairs by names one call: no two calls
     * of an assistant message share it, and neither do two of the turn's
     * stored calls (Responses function_call items, Anthropic tool_use blocks).
     * On Responses neither the call_id nor the item id may repeat, each
     * compared with its own kind. A later step can use an earlier one's id
     * again when that call has its one result
     * in its own step (CallUses); where the provider numbers each response's
     * calls afresh ($acrossSteps false) this is not asked. A key that
     * is missing or empty is not a duplicate: it pairs nothing, and is refused
     * as unresolved.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismDuplicateToolCallId
     */
    public static function refuseRepeatedCalls(array $messages, bool $responsesFormat, bool $acrossSteps = true): void
    {
        foreach ($messages as $message) {
            if (! $message instanceof AssistantMessage) {
                continue;
            }

            $lists = $responsesFormat
                ? [
                    array_map(fn (ToolCall $call): string => $call->resultId ?? $call->id, $message->toolCalls),
                    array_map(fn (ToolCall $call): string => $call->id, $message->toolCalls),
                    ...self::storedKeys($message->additionalContent['output_items'] ?? null, 'function_call', ['call_id', 'id']),
                ]
                : [
                    array_map(fn (ToolCall $call): string => $call->id, $message->toolCalls),
                    ...self::storedKeys($message->additionalContent['content_blocks'] ?? null, 'tool_use', ['id']),
                ];

            foreach ($lists as $keys) {
                $keys = array_filter($keys, fn (mixed $key): bool => ! self::isEmpty($key));

                if (count($keys) !== count(array_unique($keys))) {
                    throw new PrismDuplicateToolCallId;
                }
            }
        }

        if ($acrossSteps) {
            CallUses::refuseOpenRepeats($messages, $responsesFormat);
        }
    }

    /**
     * A format that pairs by tool name sends a result under its name alone,
     * and pairs it with the calls of the assistant message that made calls
     * just before it, in order. A message making none, such as a reply in
     * text, leaves that window open; a user turn closes it. So a result
     * answers a call of that message: the one its id names when the id names
     * one there, else one with its name. That call has the result's name, is
     * answered once, and among calls sharing that name is answered in the
     * order they were made, whatever ids those calls carry; a call may go
     * unanswered. A result whose id names a call of an earlier message only,
     * or whose id and name name no call of that message, answers nothing.
     * Results given out of order, or more often than the calls of that name
     * were made, cannot be paired. A call or result whose name is empty names
     * nothing. A result before the first turn with calls answers one the
     * application cut away, and no later call.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismInvalidToolCallId
     * @throws PrismDuplicateToolCallId
     * @throws PrismUnresolvedToolResult
     */
    public static function refuseUnpairableByName(array $messages): void
    {
        // The name is what pairs: one that is empty names nothing.
        foreach ($messages as $message) {
            $named = match (true) {
                $message instanceof AssistantMessage => array_map(fn (ToolCall $call): string => $call->name, $message->toolCalls),
                $message instanceof ToolResultMessage => array_map(fn (ToolResult $result): string => $result->toolName, $message->toolResults),
                default => [],
            };

            foreach ($named as $name) {
                if (self::isEmpty($name)) {
                    throw new PrismInvalidToolCallId;
                }
            }
        }

        /** @var list<ToolCall> $calls */
        $calls = [];
        $earlier = [];
        $next = [];
        $unresolved = false;
        $callsSeen = false;

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $callsSeen = true;

                foreach ($calls as $call) {
                    $earlier[$call->id] = true;
                }

                $calls = array_values($message->toolCalls);
                $next = [];

                continue;
            }

            // A user turn closes the window: a result after it answers no call.
            if ($message instanceof UserMessage) {
                foreach ($calls as $call) {
                    $earlier[$call->id] = true;
                }

                $calls = [];

                continue;
            }
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            if (! $callsSeen) {
                continue;
            }

            foreach ($message->toolResults as $result) {
                $named = array_keys(array_filter($calls, fn (ToolCall $call): bool => $call->name === $result->toolName));
                $claimed = self::isEmpty($result->toolCallId)
                    ? []
                    : array_keys(array_filter($calls, fn (ToolCall $call): bool => $call->id === $result->toolCallId));

                if ($claimed === [] && ! self::isEmpty($result->toolCallId) && isset($earlier[$result->toolCallId])) {
                    $unresolved = true;

                    continue;
                }

                $candidates = $claimed === [] ? $named : array_values(array_intersect($claimed, $named));

                if ($candidates === []) {
                    $unresolved = true;

                    continue;
                }

                $position = $next[$result->toolName] ?? 0;

                if (! isset($named[$position]) || ! in_array($named[$position], $candidates, true)) {
                    throw new PrismDuplicateToolCallId;
                }

                $next[$result->toolName] = $position + 1;
            }
        }

        if ($unresolved) {
            throw new PrismUnresolvedToolResult;
        }
    }

    /**
     * @param  list<string>  $fields
     * @return list<list<mixed>> per field, the value each stored item of the type holds
     */
    protected static function storedKeys(mixed $items, string $type, array $fields): array
    {
        if (! is_array($items)) {
            return [];
        }

        $typed = array_filter($items, fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === $type);

        return array_map(
            fn (string $field): array => array_values(array_map(fn (array $item): mixed => $item[$field] ?? null, $typed)),
            $fields,
        );
    }
}
