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
     * Takes one step: streams one model response. A handler may discard a
     * response and send the request again, but streams only one.
     *
     * Yields a StreamStartEvent when the response starts, then its content.
     * The loop adds the step events, the tool results and the StreamEndEvent.
     *
     * The loop runs the tools and adds the assistant and tool result messages
     * to the request, so a handler must do neither. Only the tool calls passed
     * as the result's executableToolCalls are run.
     *
     * @return Generator<int, StreamEvent, mixed, StepResult>
     */
    public function step(Request $request, StepContext $context): Generator;
}
