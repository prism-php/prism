<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @param  null|array<int, array<string, mixed>>  $reasonings
     * @param  bool  $endedEarly  whether the response stopped at the token limit, so that its last call can have lost its arguments
     * @return array<int, ToolCall>
     */
    public static function map(?array $toolCalls, ?array $reasonings = null, bool $endedEarly = false): array
    {
        if ($toolCalls === null) {
            return [];
        }

        if ($endedEarly && $toolCalls !== []) {
            $last = array_key_last($toolCalls);
            $toolCalls[$last]['arguments'] = OutputItems::argumentsOfCutOffCall($toolCalls[$last]['arguments'] ?? null);
        }

        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            // Without an item id the call goes by its call_id, and the other way round.
            id: ToolCallIds::receivedId(ToolCallIds::isEmpty($toolCall['id'] ?? null) ? $toolCall['call_id'] ?? null : $toolCall['id']),
            name: ToolCallIds::receivedName(data_get($toolCall, 'name')),
            arguments: data_get($toolCall, 'arguments'),
            resultId: ToolCallIds::receivedId($toolCall['call_id'] ?? $toolCall['id'] ?? null),
            reasoningId: data_get($reasonings, '0.id'),
            reasoningSummary: data_get($reasonings, '0.summary'),
        ), $toolCalls);
    }
}
