<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Throwable;

/**
 * A streamed response did not finish within its total deadline.
 *
 * The stream is closed before this is thrown, and nothing read after the
 * deadline is handed to the consumer. See StreamDeadline for how the deadline
 * is chosen.
 */
class PrismStreamDeadlineExceededException extends PrismException
{
    public function __construct(
        public readonly float $deadlineSeconds,
        public readonly float $elapsedSeconds,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf(
            'The provider stream did not finish within its %s-second deadline; it was stopped after %s seconds.',
            $this->format($deadlineSeconds),
            $this->format($elapsedSeconds),
        ), previous: $previous);
    }

    public function code(): string
    {
        return 'stream_deadline_exceeded';
    }

    protected function format(float $seconds): string
    {
        return rtrim(rtrim(number_format($seconds, 3, '.', ''), '0'), '.');
    }
}
