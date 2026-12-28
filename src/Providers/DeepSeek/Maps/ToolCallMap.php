<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\DeepSeek\Maps;

use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    public static function map(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: ToolCallIds::receivedId(data_get($toolCall, 'id')),
            name: ToolCallIds::receivedName(data_get($toolCall, 'function.name')),
            arguments: data_get($toolCall, 'function.arguments'),
        ), $toolCalls);
    }
}
