<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * A request attempt that carried a cached-content resource Prism derived was
 * refused before it was sent, because the client no longer had the credential
 * or endpoint the resource was resolved for. Never retried.
 */
class PrismCachedContentRefusedException extends PrismException
{
    public function code(): string
    {
        return 'cached_content_scope_changed';
    }
}
