<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Support\ToolCallIds;

/**
 * Places each streamed tool-call piece in the one call it belongs to.
 *
 * An id that is empty or only invisible characters (the same test the pairing
 * code uses) counts as no id; one that is no text fails the stream. A piece with an index, a whole number
 * from 0 up, belongs to the call at that index; one without, to the
 * call that has its id, or (with no id) to the only call so far. A named piece
 * with an id no call has yet starts a new call. A call whose first piece had an
 * id is continued by that id or by a piece with no id, never by another id. A
 * call whose first piece had no id is never given an id later. A piece never
 * continues a call under a different name. A piece that could belong to more
 * than one call, or to none, fails the stream.
 */
class ToolCallPieces
{
    /** Set on a call whose first piece carried no id. */
    public const FIRST_PIECE_WITHOUT_ID = 'first_piece_without_id';

    /**
     * Whether a reply ended with its calls to be acted on. Some servers of the
     * Chat Completions format end such a reply with `stop`. After any other
     * reason a call may be cut off, so none is acted on.
     *
     * @param  mixed  $calls  the calls a stream collected, or what stands under `tool_calls` in a whole reply
     */
    public static function endWith(?FinishReason $reason, mixed $calls): bool
    {
        return $reason === FinishReason::ToolCalls
            || ($reason === FinishReason::Stop && is_array($calls) && array_filter($calls) !== []);
    }

    /**
     * The key of the call this piece belongs to. A new call is added to
     * `$calls` with an empty id, name and arguments; with `$nested` the name and
     * the arguments stand under `function`, as the provider sends them.
     *
     * @param  array<int, array<string, mixed>>  $calls  the calls so far, by key
     *
     * @throws PrismStreamDecodeException when the piece cannot be placed in exactly one call
     */
    public static function place(array &$calls, mixed $piece, string $provider, bool $nested = false): int
    {
        if (! is_array($piece)) {
            throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
        }

        $id = $piece['id'] ?? null;

        if ($id !== null && ! is_string($id)) {
            throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
        }

        $id = ToolCallIds::isEmpty($id) ? null : $id;
        $holder = $id === null ? null : self::holderOf($calls, $id);

        $index = $piece['index'] ?? null;

        if ($index !== null) {
            // JSON writes one whole number as 1 and as 1.0. A larger float is no exact number.
            if (is_float($index) && floor($index) === $index && abs($index) < 2 ** 53) {
                $index = (int) $index;
            }

            if (! is_int($index) || $index < 0) {
                throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
            }

            if (isset($calls[$index])) {
                return self::continued($calls, $index, $piece, $id, $provider);
            }

            // Two indexes are two calls, also under one id. The provider's
            // rule for ids then decides about both.
            if ($holder !== null && self::name($piece) === null) {
                throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
            }

            return self::opened($calls, $index, $id, $nested);
        }

        if ($holder !== null) {
            return self::continued($calls, $holder, $piece, $id, $provider);
        }

        if ($id !== null && self::name($piece) !== null) {
            return self::opened($calls, self::next($calls), $id, $nested);
        }

        if ($id === null && count($calls) === 1) {
            return self::continued($calls, array_key_first($calls), $piece, $id, $provider);
        }

        if ($id === null && $calls === [] && self::name($piece) !== null) {
            return self::opened($calls, 0, $id, $nested);
        }

        throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
    }

    /**
     * @param  array<int, array<string, mixed>>  $calls
     * @param  array<string, mixed>  $piece
     *
     * @throws PrismStreamDecodeException
     */
    protected static function continued(array $calls, int $key, array $piece, ?string $id, string $provider): int
    {
        $call = $calls[$key];
        $held = is_string($call['id'] ?? null) && ! ToolCallIds::isEmpty($call['id']) ? $call['id'] : null;
        $heldName = self::name($call) ?? self::name(['function' => $call]);
        $name = self::name($piece);

        $idless = ($call[self::FIRST_PIECE_WITHOUT_ID] ?? false) === true;

        if ($id !== null && ($idless || ($held !== null && $held !== $id))) {
            throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
        }

        if ($name !== null && $heldName !== null && $name !== $heldName) {
            throw PrismStreamDecodeException::unplacedToolCallPiece($provider);
        }

        return $key;
    }

    /** @param  array<int, array<string, mixed>>  $calls */
    protected static function opened(array &$calls, int $key, ?string $id, bool $nested): int
    {
        $empty = ['name' => '', 'arguments' => ''];
        $calls[$key] = ['id' => null, ...($nested ? ['function' => $empty] : $empty), self::FIRST_PIECE_WITHOUT_ID => $id === null];

        return $key;
    }

    /** @param  array<int, array<string, mixed>>  $calls */
    protected static function holderOf(array $calls, string $id): ?int
    {
        foreach ($calls as $key => $call) {
            if (($call['id'] ?? null) === $id) {
                return $key;
            }
        }

        return null;
    }

    /**
     * A key no call has: after the highest one.
     *
     * @param  array<int, array<string, mixed>>  $calls
     */
    protected static function next(array $calls): int
    {
        return $calls === [] ? 0 : max(array_keys($calls)) + 1;
    }

    /** @param  array<mixed>  $piece */
    protected static function name(array $piece): ?string
    {
        $name = $piece['function']['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
