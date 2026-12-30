<?php

declare(strict_types=1);

namespace Prism\Prism\Contracts;

use Generator;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Text\Request;

interface StreamStepHandler
{
    /**
     * @return Generator<int, StreamEvent, mixed, StepResult>
     */
    public function step(Request $request, StepContext $context): Generator;
}
