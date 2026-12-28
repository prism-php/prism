<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Prism\Prism\ValueObjects\ToolCall;

/**
 * A server can repeat a streamed call's tool name in later pieces, or send the
 * whole call again. A repeated name alone changes nothing: the arguments go
 * on. A named piece that begins a new JSON object after a complete one states
 * the call anew, and the last statement is the call. Any other piece is added
 * to the arguments as it came.
 */
class RepeatedToolCall
{
    /** The arguments a call holds once a piece with this name and this fragment is added. */
    public static function arguments(string $held, mixed $name, mixed $fragment): string
    {
        $statedAnew = is_string($name) && $name !== ''
            && is_string($fragment) && str_starts_with(ltrim($fragment), '{')
            && self::isWholeObject($held);

        return ToolCall::appendArgumentFragment($statedAnew ? '' : $held, $fragment);
    }

    protected static function isWholeObject(string $arguments): bool
    {
        $arguments = trim($arguments);

        return str_starts_with($arguments, '{') && str_ends_with($arguments, '}') && is_array(json_decode($arguments, true));
    }
}
