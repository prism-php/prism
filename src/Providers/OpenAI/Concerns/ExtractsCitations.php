<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Concerns;

use Prism\Prism\Providers\OpenAI\Maps\CitationsMapper;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\ValueObjects\MessagePartWithCitations;

trait ExtractsCitations
{
    /**
     * @param  array<string,mixed>  $responseData
     * @return null|MessagePartWithCitations[]
     */
    protected function extractCitations(array $responseData, bool $finalMessageOnly = false): ?array
    {
        $citations = [];

        foreach (OutputItems::textParts(data_get($responseData, 'output', []), $finalMessageOnly) as $part) {
            if (($part['annotations'] ?? []) === []) {
                continue;
            }

            $mapped = CitationsMapper::mapFromOpenAI($part);
            if ($mapped instanceof MessagePartWithCitations && $mapped->citations !== []) {
                $citations[] = $mapped;
            }
        }

        return $citations === [] ? null : $citations;
    }
}
