<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Support\MessageFields;

/**
 * The part of a streamed Chat Completions chunk Prism reads: its first choice.
 *
 * A reply that is not streamed gives the first choice only, so the stream does
 * too: a choice with another index is left out, whatever place it has in the
 * chunk. Two that both claim to be the first fail the stream. So does a tool
 * call piece that cannot be read, because the call would arrive without the
 * arguments the provider sent.
 *
 * @internal
 */
class StreamedChoice
{
    /**
     * The chunk with its first choice alone, or with none. An empty chunk is
     * none.
     *
     * @param  mixed  $chunk  as it was decoded
     * @param  string  $holds  the field of a choice that holds the piece
     * @return array<string, mixed>|null
     *
     * @throws PrismStreamDecodeException
     */
    public static function first(mixed $chunk, string $provider, string $holds = 'delta'): ?array
    {
        if (in_array($chunk, [null, '', []], true)) {
            return null;
        }

        if (! is_array($chunk) || array_is_list($chunk)) {
            throw PrismStreamDecodeException::unreadablePiece($provider);
        }

        $choices = self::listed($chunk['choices'] ?? null);

        if (MessageFields::hidesField($chunk, ['choices'])) {
            throw PrismStreamDecodeException::unreadablePiece($provider);
        }

        if ($choices === null) {
            return $chunk;
        }

        if (! is_array($choices) || ! array_is_list($choices)) {
            throw PrismStreamDecodeException::unreadablePiece($provider);
        }

        $first = null;

        foreach ($choices as $choice) {
            $index = is_array($choice) ? $choice['index'] ?? 0 : null;
            // JSON writes one whole number as 0 and as 0.0. A number too large
            // for PHP to hold exactly is another choice.
            $whole = is_int($index) || (is_float($index) && floor($index) === $index);

            if (! is_array($choice) || ! $whole || MessageFields::hidesField($choice, ['index'])) {
                throw PrismStreamDecodeException::unreadablePiece($provider);
            }

            if ($index !== 0 && $index !== 0.0) {
                continue;
            }

            if ($first !== null || MessageFields::hidesField($choice, [$holds]) || ! self::readable($choice[$holds] ?? [])) {
                throw PrismStreamDecodeException::unreadablePiece($provider);
            }

            $first = $choice;
        }

        return [...$chunk, 'choices' => $first === null ? [] : [$first]];
    }

    /** Whether the tool calls of a piece stand where they are read. */
    protected static function readable(mixed $piece): bool
    {
        if (! self::isObject($piece, ['tool_calls'])) {
            return false;
        }

        $calls = self::listed($piece['tool_calls'] ?? []);

        if (! is_array($calls) || ! array_is_list($calls)) {
            return false;
        }

        foreach ($calls as $call) {
            if (! self::isObject($call, ['index', 'id', 'function']) || is_array($call['type'] ?? null) || ! self::isObject($call['function'] ?? [], ['name', 'arguments'])) {
                return false;
            }
        }

        return true;
    }

    /** Empty text where a list belongs says nothing, as an empty object does. */
    protected static function listed(mixed $value): mixed
    {
        return $value === '' ? [] : $value;
    }

    /**
     * @param  list<string>  $fields
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    protected static function isObject(mixed $value, array $fields): bool
    {
        return is_array($value) && ! MessageFields::hasForeignKey($value) && ! MessageFields::hidesField($value, $fields);
    }
}
