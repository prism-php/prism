<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;

trait AdmitsSteps
{
    protected ?Closure $stepAdmission = null;

    /**
     * Admit each step the model returns before any of its calls run. The hook
     * is called with a copy of the step's tool calls, a copy of the request,
     * and a StepContext. It returns null to admit the step; a code (lower-case
     * words joined by underscores, at most 64 characters) to refuse it with
     * PrismStepRefused carrying that code; a StepRejection to send results in
     * place of running the calls and go on; anything else refuses it with the
     * code 'step_refused'.
     *
     * The hook is asked only when Prism's own code runs the tools with the
     * request passed along. A custom provider or handler that runs tools
     * itself, or that calls callTools() or one of its variants without the
     * request, is not covered: its tools run without the hook, and without an
     * error.
     */
    public function withStepAdmission(callable $admit): static
    {
        $this->stepAdmission = Closure::fromCallable($admit);

        return $this;
    }
}
