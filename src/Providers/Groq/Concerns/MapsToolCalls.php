<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Groq\Concerns;

use Prism\Prism\ValueObjects\ToolCall;

trait MapsToolCalls
{
    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_map(function (array $toolCall): ToolCall {
            $name = data_get($toolCall, 'function.name', '');
            $arguments = data_get($toolCall, 'function.arguments', '{}');

            // Some Llama models put the arguments in the name: `tool_name,{"arg":"val"}`.
            // Groq rejects the next request if that name is sent back.
            if (is_string($name) && str_contains($name, ',{')) {
                [$extractedName, $inlineArgs] = explode(',', $name, 2);
                if (json_decode($inlineArgs) !== null) {
                    $name = $extractedName;
                    $arguments = $inlineArgs;
                }
            }

            return new ToolCall(
                id: data_get($toolCall, 'id'),
                name: $name,
                arguments: $arguments ?: '{}',
            );
        }, $toolCalls);
    }
}
