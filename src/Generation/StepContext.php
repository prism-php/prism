<?php

declare(strict_types=1);

namespace Prism\Prism\Generation;

readonly class StepContext
{
    public function __construct(
        public int $number,
        public int $maxSteps,
    ) {}

    public function hasStepsLeft(): bool
    {
        return $this->number < $this->maxSteps;
    }

    /**
     * The extra step a handler gets by returning Continuation::Require.
     */
    public function isPastLimit(): bool
    {
        return $this->number > max(1, $this->maxSteps);
    }
}
