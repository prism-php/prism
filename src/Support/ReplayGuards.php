<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use JsonException;
use JsonSerializable;
use Normalizer;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Checks on a conversation before any provider maps it, so every provider
 * refuses the same conversations with the same codes, before anything is sent.
 *
 * The codes and rules are the ones `prism-ts` 0.13.0 and `prism-py` carry:
 *
 * - `unknown_message_type`: anything but a system message among the system
 *   prompts (only possible past the types), rather than the message it was
 *   sent in the system slot or read for its text.
 * - `reserved_message_attribute`: a user message's additional attributes
 *   setting a field a turn's role, content or tool pairing rests on, matched
 *   after NFKC and lower-casing, as decoders that ignore case read `ROLE`;
 *   or holding a key with a character of ID_ANYWHERE, whatever it names.
 * - `invalid_tool_call_id`: an id that is empty, or is not well-formed UTF-8.
 *   Such an id cannot be sent, or is read as another id once a decoder
 *   replaces what it cannot read.
 * - `duplicate_tool_call_id`: two calls of one turn sharing an id or a result
 *   id, or two results of one turn naming one call. Nothing on any wire can
 *   say which of two such calls a result answers.
 * - `unresolved_tool_result`: a result that does not answer exactly one call
 *   of the assistant turn it directly follows (only tool results between), or
 *   names a result id that call does not have. Results that open the request,
 *   before any assistant turn, answer calls a server already holds and are
 *   left to the provider, which refuses them where its wire cannot.
 *
 * Every refusal names no id, argument or content.
 */
class ReplayGuards
{
    /**
     * Attributes a user message may not set. Matched after NFKC and lower-casing.
     */
    /** Deeper than any request a provider accepts; json_encode stops at 512. */
    public const MAX_DEPTH = 512;

    public const RESERVED_ATTRIBUTES = [
        'role', 'content', 'type', 'tool_calls', 'tool_call_id', 'tool_use_id',
        'call_id', 'function', 'arguments', 'input', 'output',
    ];

    /**
     * The keys a replayed stored block or item is paired and typed by.
     */
    public const STRUCTURAL_KEYS = [
        'id', 'call_id', 'type', 'input', 'arguments', 'name', 'tool_use_id', 'content', 'output', 'role',
    ];

    /**
     * Block and item types that carry, hold or answer a tool call.
     */
    public const STRUCTURAL_TYPES = [
        'tool_use', 'tool_result', 'server_tool_use', 'mcp_tool_use', 'mcp_tool_result',
        'web_search_tool_result', 'web_fetch_tool_result', 'code_execution_tool_result',
        'bash_code_execution_tool_result', 'text_editor_code_execution_tool_result',
        'function_call', 'function_call_output',
    ];

    /**
     * @param  array<array-key, mixed>  $systemPrompts
     *
     * @throws PrismException `unknown_message_type`
     */
    public static function systemPrompts(array $systemPrompts): void
    {
        foreach ($systemPrompts as $prompt) {
            if (! $prompt instanceof SystemMessage) {
                throw PrismException::unknownMessageType(
                    get_debug_type($prompt).' among the system prompts; only a system message may be passed there'
                );
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $messages
     *
     * @throws PrismException `reserved_message_attribute`, `invalid_tool_call_id`,
     *                        `duplicate_tool_call_id`, `unresolved_tool_result`
     */
    public static function conversation(array $messages): void
    {
        foreach ($messages as $message) {
            if ($message instanceof UserMessage) {
                self::refuseReservedAttributes($message->additionalAttributes);
            }
        }

        self::refuseInvalidIds($messages);
        self::refuseUnpairedResults($messages);
    }

    /**
     * Unicode White_Space, spelled as codepoints so every port uses the same
     * set rather than its own trim().
     */
    public const WHITE_SPACE = '\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /**
     * Unicode Default_Ignorable_Code_Point: characters a renderer shows as
     * nothing (soft hyphen, combining grapheme joiner, Hangul fillers,
     * zero-width and bidi format characters, variation selectors, tags).
     */
    public const DEFAULT_IGNORABLE = '\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}';

    /**
     * What an id may not start or end with: White_Space and
     * Default_Ignorable_Code_Point.
     */
    public const ID_EDGE = self::WHITE_SPACE.self::DEFAULT_IGNORABLE;

    /**
     * What an id may not hold anywhere: C0, DEL and C1 controls; the bidi
     * controls (U+061C, U+200E, U+200F, U+202A-202E, U+2066-2069), which
     * reorder what a reader sees; and the line and paragraph separators.
     */
    public const ID_ANYWHERE = '\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{2028}\x{2029}';

    /**
     * Whether a value is an id that can be sent and paired: a non-empty string
     * of well-formed UTF-8 (no lone surrogate, no stray byte) that holds none
     * of ID_ANYWHERE and neither starts nor ends with one of ID_EDGE. An id
     * that differs from another only by what a reader cannot see is not one
     * to pair on.
     */
    public static function isWellFormedId(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/['.self::ID_ANYWHERE.']/u', $value) === 0
            && preg_match('/\A['.self::ID_EDGE.']|['.self::ID_EDGE.']\z/u', $value) === 0;
    }

    /**
     * A key as a lenient reader may read it: without the characters it does
     * not show (Default_Ignorable_Code_Point) or the whitespace at its ends,
     * then NFKC, then lower case. Null when the key is not well-formed text,
     * which no reading can be trusted for.
     */
    public static function fold(int|string $key): ?string
    {
        $key = (string) $key;

        if (! mb_check_encoding($key, 'UTF-8')) {
            return null;
        }

        $key = (string) preg_replace('/['.self::DEFAULT_IGNORABLE.']/u', '', $key);
        $key = (string) preg_replace('/\A['.self::WHITE_SPACE.']+|['.self::WHITE_SPACE.']+\z/u', '', $key);

        if (preg_match('/\A[\x00-\x7F]*\z/', $key) === 1) {
            return strtolower($key);
        }

        // Normalizer comes from ext-intl or symfony/polyfill-intl-normalizer,
        // which the framework requires. Without it, non-ASCII is not trusted.
        if (! class_exists(Normalizer::class)) {
            return null;
        }

        $normalized = Normalizer::normalize($key, Normalizer::FORM_KC);

        return $normalized === false ? null : mb_strtolower($normalized, 'UTF-8');
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     *
     * @throws PrismException `reserved_message_attribute`
     */
    public static function refuseReservedAttributes(array $attributes): void
    {
        foreach (array_keys($attributes) as $key) {
            $folded = self::fold($key);

            // A key holding what an id may not hold anywhere (controls, bidi
            // controls, line separators) is refused whatever it folds to: a
            // decoder may cut it at a NUL or read it as another key.
            if ($folded === null
                || preg_match('/['.self::ID_ANYWHERE.']/u', (string) $key) === 1
                || in_array($folded, self::RESERVED_ATTRIBUTES, true)) {
                throw PrismException::reservedMessageAttribute();
            }
        }
    }

    /**
     * Refuse replayed stored blocks or items a lenient decoder could read as
     * something other than what the pairing checked. Checked on the top level
     * of each, which is where every id, type and input the pairing reads lives:
     *
     * - a value that is not a JSON object;
     * - two keys that fold alike, or a key that folds to a structural key
     *   without being it (`ID`, `CALL_ID`, `Type`);
     * - a `type` that is not one plain lower-case name, or is a variant of a
     *   structural type (`tooluse`, `tool-use`);
     * - a stored `message` item with a `role` other than `assistant`.
     *
     * @param  array<array-key, mixed>  $objects
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    public static function refuseAmbiguousStoredContent(array $objects): void
    {
        foreach ($objects as $stored) {
            if (! is_array($stored) || ($stored !== [] && array_is_list($stored))) {
                throw PrismException::unreplayableStoredContent();
            }

            $seen = [];

            foreach (array_keys($stored) as $key) {
                $folded = self::fold($key);

                if ($folded === null
                    || isset($seen[$folded])
                    || (in_array($folded, self::STRUCTURAL_KEYS, true) && $folded !== (string) $key)) {
                    throw PrismException::unreplayableStoredContent();
                }

                $seen[$folded] = true;
            }

            if (! self::isUnambiguousType($stored['type'] ?? null)) {
                throw PrismException::unreplayableStoredContent();
            }

            if ($stored['type'] === 'message' && array_key_exists('role', $stored) && $stored['role'] !== 'assistant') {
                throw PrismException::unreplayableStoredContent();
            }
        }
    }

    /**
     * A value as the request writes it, so equal values compare equal however
     * they are held (key order of objects aside, which a decoder ignores).
     * A value that cannot be written whole (invalid text, a non-finite
     * number, nesting deeper than a request holds) has no such form.
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    public static function canonical(mixed $value): string
    {
        $normalize = function (mixed $value, int $depth) use (&$normalize): mixed {
            if ($depth > self::MAX_DEPTH) {
                throw PrismException::unreplayableStoredContent();
            }

            if ($value instanceof JsonSerializable) {
                $value = $value->jsonSerialize();
            }

            if (is_object($value)) {
                $value = get_object_vars($value);
            }

            if (! is_array($value)) {
                return $value;
            }

            $value = array_map(fn (mixed $item): mixed => $normalize($item, $depth + 1), $value);

            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return $value;
        };

        try {
            return json_encode($normalize($value, 0), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            throw PrismException::unreplayableStoredContent();
        }
    }

    /**
     * @param  array<array-key, Message>  $messages
     * @return array<int, array<string, true>> per assistant message index, the call ids a result of its turn names
     */
    public static function answeredCallIds(array $messages): array
    {
        $answered = [];
        $anchor = null;

        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage) {
                $anchor = $index;
                $answered[$index] = [];

                continue;
            }

            if (! $message instanceof ToolResultMessage) {
                $anchor = null;

                continue;
            }

            if ($anchor === null) {
                continue;
            }

            foreach ($message->toolResults as $result) {
                $answered[$anchor][$result->toolCallId] = true;
            }
        }

        /** @var array<int, array<string, true>> $answered */
        return $answered;
    }

    /**
     * The conversation as a provider pairs it, with nothing a request builder
     * could fetch or spend: every message keeps its place and kind, a system
     * or user message is reduced to one word, and a tool result keeps its ids
     * and arguments but neither its output nor its artifacts. A builder run
     * over it refuses what it would refuse for the real conversation, for
     * ids, pairing, message kinds and stored content.
     *
     * @param  array<int, Message>  $messages
     * @return array<int, Message>
     */
    public static function skeleton(array $messages): array
    {
        return array_map(fn (Message $message): Message => match (true) {
            $message instanceof SystemMessage => new SystemMessage('.'),
            $message instanceof UserMessage => new UserMessage('.'),
            $message instanceof ToolResultMessage => new ToolResultMessage(
                array_map(fn (ToolResult $result): ToolResult => new ToolResult(
                    $result->toolCallId,
                    $result->toolName,
                    $result->args,
                    '',
                    $result->toolCallResultId,
                ), $message->toolResults),
                $message->toolApprovalResponses,
            ),
            default => $message,
        }, $messages);
    }

    /**
     * A step's tool calls, checked before any of them runs: the next request
     * would refuse a step whose calls cannot be told apart, so none of its
     * tools may run first and leave a result nothing can send.
     *
     * @param  array<array-key, ToolCall>  $toolCalls
     *
     * @throws PrismException `invalid_tool_call_id`, `duplicate_tool_call_id`
     */
    public static function step(array $toolCalls): void
    {
        $step = [new AssistantMessage('', array_values($toolCalls))];

        self::refuseInvalidIds($step);
        self::refuseUnpairedResults($step);
    }

    /**
     * Whether only one decoder reading can be given to this `type`: a string
     * of lower-case letters, digits and underscores starting with a letter,
     * and not a variant of a structural type.
     */
    protected static function isUnambiguousType(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/\A[a-z][a-z0-9_]*\z/', $value) !== 1) {
            return false;
        }

        if (in_array($value, self::STRUCTURAL_TYPES, true)) {
            return true;
        }

        $bare = str_replace(['_', '-'], '', $value);

        foreach (self::STRUCTURAL_TYPES as $type) {
            if ($bare === str_replace(['_', '-'], '', $type)) {
                return false;
            }
        }

        if (str_ends_with($bare, 'tooluse') && ! str_ends_with($value, '_tool_use')) {
            return false;
        }

        return ! (str_ends_with($bare, 'toolresult') && ! str_ends_with($value, '_tool_result'));
    }

    /**
     * @param  array<array-key, mixed>  $messages
     *
     * @throws PrismException `invalid_tool_call_id`
     */
    protected static function refuseInvalidIds(array $messages): void
    {
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    if (! self::isWellFormedId($call->id)
                        || ($call->resultId !== null && ! self::isWellFormedId($call->resultId))) {
                        throw PrismException::invalidToolCallId();
                    }
                }
            } elseif ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    if (! self::isWellFormedId($result->toolCallId)
                        || ($result->toolCallResultId !== null && ! self::isWellFormedId($result->toolCallResultId))) {
                        throw PrismException::invalidToolCallId();
                    }
                }
            }
        }
    }

    /**
     * Pairing, turn by turn, the way every id-keyed wire pairs: a result
     * answers a call of the assistant turn it directly follows.
     *
     * @param  array<array-key, mixed>  $messages
     *
     * @throws PrismException `duplicate_tool_call_id`, `unresolved_tool_result`
     */
    protected static function refuseUnpairedResults(array $messages): void
    {
        /** @var array<string, ToolCall>|null $turn */
        $turn = null;
        $answered = [];
        $sawAssistant = false;
        $headIds = [];
        $callIds = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                $turn = [];
                $resultIds = [];
                $answered = [];
                $sawAssistant = true;

                foreach ($message->toolCalls as $call) {
                    if (isset($turn[$call->id])) {
                        throw PrismException::duplicateToolCallId();
                    }

                    $turn[$call->id] = $call;
                    $callIds[$call->id] = true;

                    if ($call->resultId !== null) {
                        if (isset($resultIds[$call->resultId])) {
                            throw PrismException::duplicateToolCallId();
                        }

                        $resultIds[$call->resultId] = true;
                    }
                }

                continue;
            }

            if (! $message instanceof ToolResultMessage) {
                $turn = null;

                continue;
            }

            foreach ($message->toolResults as $result) {
                if ($turn === null) {
                    // Directly after something other than an assistant turn.
                    if ($sawAssistant) {
                        throw PrismException::unresolvedToolResult();
                    }

                    $headIds[] = $result->toolCallId;

                    continue;
                }

                $call = $turn[$result->toolCallId] ?? null;

                if (! $call instanceof ToolCall) {
                    throw PrismException::unresolvedToolResult();
                }

                if ($result->toolCallResultId !== null && $result->toolCallResultId !== ($call->resultId ?? $call->id)) {
                    throw PrismException::unresolvedToolResult();
                }

                if (isset($answered[$result->toolCallId])) {
                    throw PrismException::duplicateToolCallId();
                }

                $answered[$result->toolCallId] = true;
            }
        }

        // A result opening the request answers a call the server holds, never
        // one this request carries after it.
        foreach ($headIds as $id) {
            if (isset($callIds[$id])) {
                throw PrismException::unresolvedToolResult();
            }
        }
    }
}
