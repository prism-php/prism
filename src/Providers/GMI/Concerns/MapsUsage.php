<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\GMI\Concerns;

use Prism\Prism\ValueObjects\Usage;

trait MapsUsage
{
    /**
     * GMI reports usage in the OpenAI format: `prompt_tokens` includes the
     * cached input and `completion_tokens` includes the reasoning.
     *
     * @param  array<string, mixed>  $usage
     */
    protected function mapUsage(array $usage): Usage
    {
        $cachedTokens = data_get($usage, 'prompt_tokens_details.cached_tokens');
        $reasoningTokens = data_get($usage, 'completion_tokens_details.reasoning_tokens');

        return new Usage(
            promptTokens: max(0, (int) data_get($usage, 'prompt_tokens', 0) - (int) $cachedTokens),
            completionTokens: (int) data_get($usage, 'completion_tokens', 0),
            cacheReadInputTokens: $cachedTokens === null ? null : (int) $cachedTokens,
            thoughtTokens: $reasoningTokens === null ? null : (int) $reasoningTokens,
        );
    }
}
