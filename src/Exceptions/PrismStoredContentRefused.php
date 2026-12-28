<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * Stored provider content replayed with an assistant message did not belong
 * to it, so the request was not sent. The message names no id, tool or
 * content; the CODE is the contract.
 *
 * A METHOD rather than a property, as on `PrismUrlRefused`: `Exception::$code`
 * is an untyped int, and a subclass cannot redeclare it as a string.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismStoredContentRefused extends PrismException
{
    public const CODE = 'unreplayable_stored_content';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ??
            'Stored provider content in this request holds a tool call that is not one of the '
            .'calls of its turn, or a block or item that does not belong where it is, so the '
            .'request was not sent. To go on, rebuild that assistant message from its text, tool '
            .'calls and approval requests, without its additional content.'
        );
    }

    public static function inReply(): self
    {
        return new self(
            'The reply holds a block or item that a later request could not send back, so it was '
            .'refused and none of its tool calls ran.'
        );
    }

    public function code(): string
    {
        return self::CODE;
    }
}
