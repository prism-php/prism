<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

/**
 * What a step admission hook is told about the step it admits: the provider
 * and model of the request, the step's index within the request (0 for the
 * first step the model returns), and the key the provider pairs a tool result
 * with its call by (one of ToolCallIds::BY_*).
 */
readonly class StepContext
{
    public function __construct(
        public ?string $provider,
        public string $model,
        public int $stepIndex,
        public string $toolResultPairing,
    ) {}
}
