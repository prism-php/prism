<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Support;

use JsonException;
use Prism\Prism\ValueObjects\ToolCall;

class ToolInput
{
    /**
     * The model writes a streamed tool input, so it can be cut off or not be an
     * object. Invalid JSON is kept under `raw`: the tool reports it to the model
     * as a validation error, and Anthropic only takes an object back.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $json): array
    {
        try {
            return (new ToolCall(id: '', name: '', arguments: $json))->arguments();
        } catch (JsonException) {
            return ['raw' => $json];
        }
    }
}
