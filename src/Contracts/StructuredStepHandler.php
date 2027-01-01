<?php

declare(strict_types=1);

namespace Prism\Prism\Contracts;

use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Structured\Request;

interface StructuredStepHandler
{
    public function step(Request $request, StepContext $context): StepResult;
}
