<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\ValueObjects;

use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Providers\OpenAI\Support\StreamedFunctionCalls;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\ValueObjects\Usage;

class OpenAIStreamState extends StreamState
{
    /** @var array<int, array<string, mixed>> */
    protected array $outputItems = [];

    /** @var array<string, string> */
    protected array $refusalParts = [];

    /** @var array<string, mixed> */
    protected array $terminalResponse = [];

    protected ?Usage $stepUsage = null;

    protected ?StreamedFunctionCalls $functionCalls = null;

    /**
     * Completed output items from response.output_item.done, keyed by output
     * index. Function calls are held by functionCalls() instead.
     *
     * @param  array<string, mixed>  $item
     */
    public function addOutputItem(int $outputIndex, array $item): self
    {
        $this->outputItems[$outputIndex] = $item;

        return $this;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function outputItems(): array
    {
        $placed = array_map(fn (int $index, array $item): array => [$index, $item], array_keys($this->outputItems), $this->outputItems);

        foreach ($this->functionCalls()->inOrder() as $call) {
            $item = $call->outputItem();

            if ($item !== null) {
                $placed[] = [$call->index ?? PHP_INT_MAX, $item];
            }
        }

        usort($placed, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($placed, 1);
    }

    public function appendRefusal(string $partKey, string $delta): self
    {
        $this->refusalParts[$partKey] = ($this->refusalParts[$partKey] ?? '').$delta;

        return $this;
    }

    public function withRefusal(string $partKey, string $refusal): self
    {
        $this->refusalParts[$partKey] = $refusal;

        return $this;
    }

    public function refusal(): ?string
    {
        if ($this->refusalParts !== []) {
            return implode('', $this->refusalParts);
        }

        return OutputItems::refusal($this->outputItems());
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function withTerminalResponse(array $response): self
    {
        $this->terminalResponse = $response;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function terminalResponse(): array
    {
        return $this->terminalResponse;
    }

    public function withStepUsage(Usage $usage): self
    {
        $this->stepUsage = $usage;

        return $this;
    }

    public function stepUsage(): ?Usage
    {
        return $this->stepUsage;
    }

    /** The step's function calls, each held once. */
    public function functionCalls(): StreamedFunctionCalls
    {
        return $this->functionCalls ??= new StreamedFunctionCalls;
    }

    #[\Override]
    public function reset(): self
    {
        parent::reset();

        $this->finishReason = null;
        $this->outputItems = [];
        $this->refusalParts = [];
        $this->terminalResponse = [];
        $this->stepUsage = null;
        $this->functionCalls = null;

        return $this;
    }
}
