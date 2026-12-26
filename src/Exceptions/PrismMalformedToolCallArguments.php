<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * A tool call's arguments are not a JSON object that can be read, so the call
 * cannot be sent as written. A call a later result answers is sent with no
 * arguments instead; one nobody answered is refused with this. The message
 * names the tool only; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismMalformedToolCallArguments extends PrismException
{
    public const CODE = 'malformed_tool_call_arguments';

    public function code(): string
    {
        return self::CODE;
    }
}
