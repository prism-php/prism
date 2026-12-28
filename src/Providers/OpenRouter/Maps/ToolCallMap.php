<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Maps;

use JsonException;
use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    /**
     * @param  array<int, mixed>  $toolCalls
     * @return array<int, ToolCall>
     */
    public static function map(array $toolCalls): array
    {
        return array_map(function (array $toolCall): ToolCall {
            $rawArguments = $toolCall['function']['arguments'] ?? '';

            if (is_array($rawArguments)) {
                return new ToolCall(
                    id: $toolCall['id'],
                    name: $toolCall['function']['name'],
                    arguments: $rawArguments,
                );
            }

            $rawArguments = (string) $rawArguments;
            $decoded = json_decode($rawArguments, true);

            $mapped = new ToolCall(
                id: $toolCall['id'],
                name: $toolCall['function']['name'],
                arguments: trim(is_string($decoded) ? $decoded : $rawArguments),
            );

            try {
                $arguments = $mapped->arguments();
            } catch (JsonException) {
                $arguments = ['raw' => $rawArguments];
            }

            return new ToolCall(
                id: $mapped->id,
                name: $mapped->name,
                arguments: $arguments,
            );
        }, $toolCalls);
    }
}
