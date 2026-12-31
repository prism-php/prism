<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\ValueObjects\ToolCall;

trait DeterminesContinuation
{
    /**
     * @param  ToolCall[]  $toolCalls
     */
    protected function continuationFor(FinishReason $finishReason, array $toolCalls): Continuation
    {
        return match ($finishReason) {
            // After `pause_turn`, Anthropic resumes the turn when it is sent back unchanged.
            FinishReason::Pause => Continuation::Continue,
            FinishReason::ToolCalls => $toolCalls === [] ? Continuation::Stop : Continuation::Continue,
            default => Continuation::Stop,
        };
    }
}
