<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;

/**
 * @implements Arrayable<string, mixed>
 */
readonly class Usage implements Arrayable
{
    public function __construct(
        public int $promptTokens,
        public int $completionTokens,
        public ?int $cacheWriteInputTokens = null,
        public ?int $cacheReadInputTokens = null,
        public ?int $thoughtTokens = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'prompt_tokens' => $this->promptTokens,
            'completion_tokens' => $this->completionTokens,
            'cache_write_input_tokens' => $this->cacheWriteInputTokens,
            'cache_read_input_tokens' => $this->cacheReadInputTokens,
            'thought_tokens' => $this->thoughtTokens,
        ];
    }

    public function plus(Usage $usage): self
    {
        return new self(
            promptTokens: $this->promptTokens + $usage->promptTokens,
            completionTokens: $this->completionTokens + $usage->completionTokens,
            cacheWriteInputTokens: $this->sumNullable($this->cacheWriteInputTokens, $usage->cacheWriteInputTokens),
            cacheReadInputTokens: $this->sumNullable($this->cacheReadInputTokens, $usage->cacheReadInputTokens),
            thoughtTokens: $this->sumNullable($this->thoughtTokens, $usage->thoughtTokens),
        );
    }

    protected function sumNullable(?int $first, ?int $second): ?int
    {
        return $first === null && $second === null ? null : (int) $first + (int) $second;
    }
}
