<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * The conversation holds a kind of message the provider has no field for, so
 * it was not sent. The message names no id, tool or content; the CODE is the
 * contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismUnknownMessageType extends PrismException
{
    public const CODE = 'unknown_message_type';

    public static function toolHistory(string $provider): self
    {
        return new self(sprintf(
            'This conversation holds tool calls or tool results, and %s has no field for them, so it was '
            .'not sent. To go on, send it to a provider that takes tool calls, or start a conversation '
            .'without them.',
            $provider,
        ));
    }

    public function code(): string
    {
        return self::CODE;
    }
}
