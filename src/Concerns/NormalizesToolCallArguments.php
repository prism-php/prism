<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use JsonException;
use Prism\Prism\ValueObjects\ToolCall;

trait NormalizesToolCallArguments
{
    /**
     * Models write tool call arguments, so they can be missing or invalid JSON.
     * Those become arguments that `ToolCall` can always read: the tool then
     * reports them to the model as a validation error, and the model can retry.
     *
     * @return string|array<string, mixed>
     */
    protected static function normalizeToolCallArguments(mixed $arguments): string|array
    {
        if (is_array($arguments)) {
            return $arguments;
        }

        if (! is_string($arguments)) {
            return [];
        }

        try {
            (new ToolCall(id: '', name: '', arguments: $arguments))->arguments();
        } catch (JsonException) {
            return ['raw' => $arguments];
        }

        return $arguments;
    }
}
