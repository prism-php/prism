<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * Approval decisions were resolved for a request whose provider could not be
 * determined, so its request could not be checked and no approved tool call
 * was run. The message names no id, tool or content; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismProviderUnresolved extends PrismException
{
    public const CODE = 'unresolved_provider';

    public function __construct()
    {
        parent::__construct(
            'The provider of this request could not be determined, so its request could not be '
            .'checked and no approved tool call was run. To go on, register the provider with '
            .'extend(), or configure it, and name it on the request.'
        );
    }

    public function code(): string
    {
        return self::CODE;
    }
}
