<?php

declare(strict_types=1);

namespace Prism\Prism\Generation;

/**
 * What a provider wants to happen after a step.
 */
enum Continuation
{
    case Stop;

    /** Send another request, if the request has steps left. */
    case Continue;

    /** Send another request, with one more step than the limit if none are left. */
    case Require;
}
