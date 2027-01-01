<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\GMI\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\GMI\Maps\FinishReasonMap;

trait MapsFinishReason
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        return FinishReasonMap::map(data_get($data, 'choices.0.finish_reason', ''));
    }
}
