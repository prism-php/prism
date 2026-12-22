<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Gemini\Maps;

use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    /**
     * @param  array<array<string, mixed>>  $toolCalls
     * @return array<ToolCall>
     */
    public static function map(array $toolCalls): array
    {
        if ($toolCalls === []) {
            return [];
        }

        $filteredToolCalls = array_values(array_filter($toolCalls, fn (array $item): bool => isset($item['functionCall'])));
        $seen = [];

        return array_map(function (array $toolCall) use (&$seen): ToolCall {
            $name = data_get($toolCall, 'functionCall.name');
            $id = data_get($toolCall, 'functionCall.id');

            // Gemini pairs a response with its call by name and position, and
            // sends an id only sometimes. Without one the name stands in, but
            // two calls of one function in a turn would then share an id and
            // no result could be told apart from the other's: the second and
            // later calls of a name get its position. Derived from the
            // response alone, so every read of one response agrees.
            if (! is_string($id) || $id === '') {
                $occurrence = $seen[$name] = ($seen[$name] ?? 0) + 1;
                $id = $occurrence === 1 ? $name : $name.'#'.$occurrence;
            }

            return new ToolCall(
                id: $id,
                name: $name,
                arguments: data_get($toolCall, 'functionCall.args'),
                reasoningId: data_get($toolCall, 'thoughtSignature'),
            );
        }, $filteredToolCalls);
    }
}
