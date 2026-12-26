<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use JsonException;
use JsonSerializable;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use stdClass;

/**
 * Checks on stored provider content before it is replayed.
 *
 * @internal
 */
class ReplayGuards
{
    /** Deeper than any request a provider accepts; json_encode stops at 512. */
    public const MAX_DEPTH = 512;

    /** 2^53: every whole float below it is exactly one integer. */
    protected const EXACT_INTEGER_LIMIT = 9007199254740992.0;

    /**
     * A value as the request writes it, so equal values compare equal however
     * they are held (key order of objects aside, which a decoder ignores) and
     * however a number was written: a whole number held as a float (10.0,
     * 1e2, -0.0) is the same number as the integer. This form is only ever
     * compared; what is sent is the call's own arguments.
     * A value that cannot be written whole (invalid text, a non-finite
     * number, nesting deeper than a request holds) has no such form.
     *
     * @throws PrismStoredContentRefused
     */
    public static function canonical(mixed $value): string
    {
        $normalize = function (mixed $value, int $depth) use (&$normalize): mixed {
            if ($depth > self::MAX_DEPTH) {
                throw new PrismStoredContentRefused;
            }

            if ($value instanceof JsonSerializable) {
                $value = $value->jsonSerialize();
            }

            if (is_object($value)) {
                $value = get_object_vars($value);
            }

            if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < self::EXACT_INTEGER_LIMIT) {
                return (int) $value;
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
            return json_encode($normalize($value, 0), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrismStoredContentRefused;
        }
    }

    /**
     * A call's arguments as every replay of it sends them (unusable arguments
     * as none), so stored content is compared with, and replaced by, exactly
     * what the call itself would send.
     *
     * @throws PrismStoredContentRefused
     */
    public static function callArguments(ToolCall $toolCall): stdClass
    {
        try {
            $decoded = json_decode($toolCall->replayableArgumentsText(), false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrismStoredContentRefused;
        }

        return $decoded instanceof stdClass ? $decoded : new stdClass;
    }

    /**
     * An object as the map it writes (a stored input a host decoded as an
     * object), so it is read as a call reads its arguments; anything else as is.
     *
     * @throws PrismStoredContentRefused
     */
    public static function asArray(mixed $value): mixed
    {
        if (! is_object($value)) {
            return $value;
        }

        try {
            return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrismStoredContentRefused;
        }
    }

    /**
     * A reply is refused as it arrives, before a call of it runs, when the
     * function that would send it back refuses it. A reply whose calls have no
     * name or id, or share one, is left to the check of the step, which
     * refuses it too and says so.
     *
     * @param  array<array-key, ToolCall>  $toolCalls
     * @param  Closure(ToolCall): string  $key  the id a result of the call is paired by
     * @param  Closure(): mixed  $send
     *
     * @throws PrismStoredContentRefused
     */
    public static function refuseUnsendable(array $toolCalls, Closure $key, Closure $send): void
    {
        $keys = array_map($key, $toolCalls);

        if (count($keys) !== count(array_unique($keys))
            || array_filter([...array_values($keys), ...array_values(array_map(fn (ToolCall $toolCall): string => $toolCall->name, $toolCalls))], ToolCallIds::isEmpty(...)) !== []) {
            return;
        }

        try {
            $send();
        } catch (PrismStoredContentRefused) {
            throw PrismStoredContentRefused::inReply();
        }
    }

    /**
     * The conversation as a provider pairs it, with nothing a request builder
     * could fetch or spend: every message keeps its place and kind, a system
     * or user message is reduced to one word, a user message's media to its
     * kind and address without its bytes, and a tool result keeps its ids
     * and arguments but neither its output nor its artifacts. A builder run
     * over it refuses what it would refuse for the real conversation, for
     * ids, pairing, message kinds, kinds of media and stored content.
     *
     * With `$asWritten`, the texts, results and message classes stay as they
     * are sent, so that what a builder makes of them shows whether it can be
     * sent and written. Only the bytes of media are still left out.
     *
     * @param  array<int, Message>  $messages
     * @return array<int, Message>
     */
    public static function skeleton(array $messages, bool $asWritten = false): array
    {
        return array_map(fn (Message $message): Message => match (true) {
            $asWritten && ($message instanceof SystemMessage || $message instanceof ToolResultMessage) => $message,
            $asWritten && $message instanceof UserMessage => self::withoutBytes($message),
            $message instanceof SystemMessage => new SystemMessage('.'),
            $message instanceof UserMessage => new UserMessage('.', array_values(array_map(
                fn (Media $media): Media => $media->withoutBytes(),
                array_filter($message->additionalContent, fn (mixed $part): bool => $part instanceof Media),
            ))),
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
     * A user message as it is sent, without the bytes of its media. Those go
     * out as base64, which can always be written. The text of a document goes
     * out as text, and a base64 string that is none as it is: both stay.
     */
    protected static function withoutBytes(UserMessage $message): UserMessage
    {
        $copy = clone $message;

        foreach ($copy->additionalContent as $key => $part) {
            if (! $part instanceof Media) {
                continue;
            }

            $short = $part->withoutBytes();
            $isText = $part instanceof Document && str_starts_with((string) $short->mimeType(), 'text/');

            $copy->additionalContent[$key] = $isText || ! mb_check_encoding((string) $part->base64, 'UTF-8') ? clone $part : $short;
        }

        return $copy;
    }
}
