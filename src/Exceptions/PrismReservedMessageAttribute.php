<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * A key among a user message's additional attributes reads like a field the
 * request writes itself (an invisible character, a space at an end or a
 * look-alike letter is all that differs), or holds a control character. The
 * request was not sent. The message names no key; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismReservedMessageAttribute extends PrismException
{
    public const CODE = 'reserved_message_attribute';

    public function __construct()
    {
        parent::__construct(
            'A key among the additional attributes of a user message holds a control character, or '
            .'reads like a field the request writes itself, so the request was not sent. To go on, '
            .'rename that key or leave it out.'
        );
    }

    public function code(): string
    {
        return self::CODE;
    }
}
