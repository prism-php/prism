<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Gemini\Maps;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    /**
     * @param  array<array<string, mixed>>  $toolCalls
     * @param  array<int, Message>  $history  the request's messages, whose ids a call's id must not repeat
     * @return array<ToolCall>
     */
    public static function map(array $toolCalls, array $history = []): array
    {
        if ($toolCalls === []) {
            return [];
        }

        $filteredToolCalls = array_values(array_filter($toolCalls, fn (array $item): bool => isset($item['functionCall'])));
        $ids = ToolCallIds::received(array_map(fn (array $toolCall): mixed => data_get($toolCall, 'functionCall.id'), $filteredToolCalls), 'gm', ToolCallIds::held($history));

        return array_map(fn (array $toolCall, string $id): ToolCall => new ToolCall(
            id: $id,
            name: ToolCallIds::receivedName(data_get($toolCall, 'functionCall.name')),
            arguments: data_get($toolCall, 'functionCall.args'),
            reasoningId: data_get($toolCall, 'thoughtSignature'),
        ), $filteredToolCalls, $ids);
    }
}
