<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\ValueObjects\ToolCall;

trait DeterminesContinuation
{
    /**
     * After `pause_turn`, Anthropic resumes the turn when it is sent back unchanged.
     *
     * @param  ToolCall[]  $toolCalls
     */
    protected function continuationFor(FinishReason $finishReason, array $toolCalls): Continuation
    {
        return match ($finishReason) {
            FinishReason::Pause => Continuation::Continue,
            FinishReason::ToolCalls => $toolCalls === [] ? Continuation::Stop : Continuation::Continue,
            default => Continuation::Stop,
        };
    }
}
