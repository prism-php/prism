<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use JsonException;
use stdClass;

/**
 * A provider can state one streamed call's arguments more than once. They
 * agree when they are the same text, or JSON of the same value.
 *
 * @internal
 */
class StatedArguments
{
    public static function same(mixed $a, mixed $b): bool
    {
        [$a, $b] = [self::text($a), self::text($b)];

        if ($a === $b) {
            return true;
        }

        // Which of two values a repeated name has is up to the reader.
        if (self::repeatsAName($a) || self::repeatsAName($b)) {
            return false;
        }

        try {
            return self::sameValue(
                json_decode($a, false, 512, JSON_THROW_ON_ERROR),
                json_decode($b, false, 512, JSON_THROW_ON_ERROR),
            );
        } catch (JsonException) {
            return false;
        }
    }

    protected static function text(mixed $arguments): string
    {
        return match (true) {
            is_string($arguments) => $arguments,
            $arguments === [] => '{}',
            default => json_encode($arguments, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '',
        };
    }

    protected static function repeatsAName(string $json): bool
    {
        if (preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"(\s*:)?|[{}]/s', $json, $tokens, PREG_SET_ORDER) === false) {
            return true;
        }

        $open = [];

        foreach ($tokens as $token) {
            if ($token[0] === '{') {
                $open[] = [];
            } elseif ($token[0] === '}') {
                array_pop($open);
            } elseif (isset($token[1]) && $open !== []) {
                $name = 'name '.json_decode(rtrim(substr($token[0], 0, -1)));

                if (isset($open[count($open) - 1][$name])) {
                    return true;
                }

                $open[count($open) - 1][$name] = true;
            }
        }

        return false;
    }

    protected static function sameValue(mixed $a, mixed $b): bool
    {
        if ($a instanceof stdClass && $b instanceof stdClass) {
            [$a, $b] = [get_object_vars($a), get_object_vars($b)];
        }

        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }

        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $key => $value) {
            if (! array_key_exists($key, $b) || ! self::sameValue($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }
}
