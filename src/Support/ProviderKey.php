<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use InvalidArgumentException;

/**
 * A provider key as it goes into a request header.
 *
 * @internal
 */
class ProviderKey
{
    /**
     * A key read from a file often ends in a line break: whitespace around a
     * key is no part of it. A character inside that a request header does not
     * take is refused, and the message does not hold the key.
     *
     * @throws InvalidArgumentException
     */
    public static function clean(#[\SensitiveParameter] string $key, string $field = 'api_key'): string
    {
        $trimmed = trim($key);

        // A key of nothing but whitespace stays one that names nothing.
        // It is not '': a provider that skips an empty key would then drop
        // the header.
        if ($trimmed === '') {
            return $key === '' ? '' : ' ';
        }

        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException("That is not a valid provider {$field}: it must not contain control characters.");
        }

        return $trimmed;
    }
}
