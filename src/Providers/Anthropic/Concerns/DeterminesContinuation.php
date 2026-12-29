<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\ValueObjects\ToolCall;

trait DeterminesContinuation
{
    /**
     * Anthropic returns stop_reason="pause_turn" when a long-running server-side
     * tool (e.g. web_search, web_fetch) needs the client to continue the turn.
     * Per Anthropic's docs, the client should append the assistant message to
     * the conversation and re-send the request unchanged so the model can resume.
     *
     * Refusal and unknown reasons resolve gracefully (prism-php/prism#996); the
     * response carries the mapped finish reason for the caller.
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
