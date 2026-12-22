<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * A `stream_deadline` client option or `prism.stream_deadline` config value
 * that is not a number of seconds Prism accepts. Thrown before any request is
 * sent, and never retried.
 */
class PrismInvalidStreamDeadlineException extends PrismException
{
    public function code(): string
    {
        return 'invalid_stream_deadline';
    }
}
