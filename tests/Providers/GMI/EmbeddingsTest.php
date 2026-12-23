<?php

declare(strict_types=1);

use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;

it('throws an exception for embeddings', function (): void {
    $this->expectException(PrismException::class);

    Prism::embeddings()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->fromInput('Hello, how are you?')
        ->asEmbeddings();
});
