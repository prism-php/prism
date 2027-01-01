<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\GMI\Concerns;

use Prism\Prism\Exceptions\PrismException;

trait ValidatesResponses
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if ($data === []) {
            throw PrismException::providerResponseError('GMI Error: Empty response');
        }
    }
}
