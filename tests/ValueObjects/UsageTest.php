<?php

declare(strict_types=1);

use Prism\Prism\ValueObjects\Usage;

it('adds each token count of two usages', function (): void {
    $total = (new Usage(10, 5, 4, 3, 2))->plus(new Usage(100, 50, 40, 30, 20));

    expect($total->toArray())->toBe([
        'prompt_tokens' => 110,
        'completion_tokens' => 55,
        'cache_write_input_tokens' => 44,
        'cache_read_input_tokens' => 33,
        'thought_tokens' => 22,
    ]);
});

it('keeps a token count unknown when neither usage reports it', function (): void {
    $total = (new Usage(10, 5))->plus(new Usage(100, 50));

    expect($total->toArray())->toBe([
        'prompt_tokens' => 110,
        'completion_tokens' => 55,
        'cache_write_input_tokens' => null,
        'cache_read_input_tokens' => null,
        'thought_tokens' => null,
    ]);
});

it('counts a token count only one usage reports as zero in the other', function (): void {
    $total = (new Usage(10, 5, cacheWriteInputTokens: 4, thoughtTokens: 2))
        ->plus(new Usage(100, 50, cacheReadInputTokens: 30));

    expect($total->toArray())->toBe([
        'prompt_tokens' => 110,
        'completion_tokens' => 55,
        'cache_write_input_tokens' => 4,
        'cache_read_input_tokens' => 30,
        'thought_tokens' => 2,
    ]);
});
