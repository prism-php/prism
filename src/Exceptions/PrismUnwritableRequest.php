<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * The request holds something JSON cannot: text that is not valid UTF-8, a
 * number that is not finite, or nesting that is too deep. It was refused
 * before an approved tool of its conversation ran. The message names no
 * content; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismUnwritableRequest extends PrismException
{
    public const CODE = 'unwritable_request';

    public function __construct()
    {
        parent::__construct(
            'This request could not be written as JSON, so it was not sent and no approved tool '
            .'call was run. To go on, correct the text that is not valid UTF-8, or the value JSON '
            .'cannot hold, in its messages, system prompts, tools, schema or options, and send it again.'
        );
    }

    public function code(): string
    {
        return self::CODE;
    }
}
