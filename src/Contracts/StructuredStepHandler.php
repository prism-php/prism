<?php

declare(strict_types=1);

namespace Prism\Prism\Contracts;

use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Structured\Request;

interface StructuredStepHandler
{
    /**
     * Takes one step: returns one model response. A handler may discard a
     * response and send the request again, but returns only one.
     *
     * The loop runs the tools and adds the assistant and tool result messages
     * to the request, so a handler must do neither. Only the tool calls passed
     * as the result's executableToolCalls are run.
     */
    public function step(Request $request, StepContext $context): StepResult;
}
