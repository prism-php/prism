<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;

trait CarriesStepAdmission
{
    protected ?Closure $stepAdmission = null;

    protected int $admittedSteps = 0;

    /** @var array{?string, ?string}|null */
    protected ?array $sentBy = null;

    /**
     * @internal Set from the pending request that built this one: the name of
     * its provider, and the handler of this package that sends for it, null
     * for a custom provider.
     */
    public function isSentBy(?string $provider, ?string $handler): static
    {
        $this->sentBy = [$provider, $handler];

        return $this;
    }

    /**
     * @internal The provider's name and its handler, or null when no pending
     * request built this one. It holds for that name only.
     *
     * @return array{?string, ?string}|null
     */
    public function sentBy(): ?array
    {
        return $this->sentBy;
    }

    /**
     * @internal Set from the pending request that built this one.
     */
    public function admitsStepsWith(?Closure $admit): static
    {
        $this->stepAdmission = $admit;

        return $this;
    }

    /**
     * The caller's step admission hook, if it set one.
     */
    public function stepAdmission(): ?Closure
    {
        return $this->stepAdmission;
    }

    /**
     * @internal The index of the step being admitted, counting from 0.
     */
    public function nextStepIndex(): int
    {
        return $this->admittedSteps++;
    }

    /**
     * @internal A copy for the admission hook: what it changes on it, its
     * messages or its tools reaches neither the request nor the wire.
     */
    public function copyForAdmission(): static
    {
        $copy = clone $this;
        $copy->messages = array_map(fn (object $message): object => clone $message, $this->messages);
        $copy->stored = null;
        $copy->tools = array_map(fn (object $tool): object => clone $tool, $this->tools);

        return $copy;
    }
}
