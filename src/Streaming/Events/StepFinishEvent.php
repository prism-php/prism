<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming\Events;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\StreamEventType;
use Prism\Prism\ValueObjects\Usage;

readonly class StepFinishEvent extends StreamEvent
{
    /**
     * @param  array<string, mixed>  $additionalContent
     * @param  list<string>  $droppedToolCallIds  calls of this step that a ToolCallEvent told of and that the finished reply does not hold
     */
    public function __construct(
        string $id,
        int $timestamp,
        public ?Usage $usage = null,        // Token usage information
        public array $additionalContent = [],
        public ?FinishReason $finishReason = null,
        public array $droppedToolCallIds = [],
    ) {
        parent::__construct($id, $timestamp);
    }

    public function type(): StreamEventType
    {
        return StreamEventType::StepFinish;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'timestamp' => $this->timestamp,
            'finish_reason' => $this->finishReason?->name,
            'usage' => $this->usage instanceof Usage ? [
                'prompt_tokens' => $this->usage->promptTokens,
                'completion_tokens' => $this->usage->completionTokens,
                'cache_write_input_tokens' => $this->usage->cacheWriteInputTokens,
                'cache_read_input_tokens' => $this->usage->cacheReadInputTokens,
                'thought_tokens' => $this->usage->thoughtTokens,
                'cache_write_5m_input_tokens' => $this->usage->cacheWrite5mInputTokens,
                'cache_write_1h_input_tokens' => $this->usage->cacheWrite1hInputTokens,
            ] : null,
            ...($this->droppedToolCallIds === [] ? [] : ['dropped_tool_call_ids' => $this->droppedToolCallIds]),
        ];
    }
}
