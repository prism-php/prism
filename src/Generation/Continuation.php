<?php

declare(strict_types=1);

namespace Prism\Prism\Generation;

enum Continuation
{
    case Stop;
    case Continue;
    case ContinuePastLimit;
}
