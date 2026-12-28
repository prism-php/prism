<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

/**
 * What a tool returned, as text a request can carry.
 *
 * @internal
 */
class ToolResultText
{
    public const NOT_SHOWN = 'The tool ran, but its result could not be written as JSON, so it is not shown. Running it again may repeat what it did.';

    /**
     * Every provider is sent JSON, which cannot hold text that is not UTF-8.
     * Such a result is replaced, so that the call still has an answer.
     */
    public static function writable(string $result): string
    {
        return json_encode($result) === false ? self::NOT_SHOWN : $result;
    }
}
