<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\DeepSeek\Maps;

use Prism\Prism\Concerns\NormalizesToolCallArguments;
use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    use NormalizesToolCallArguments;

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    public static function map(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: data_get($toolCall, 'id'),
            name: data_get($toolCall, 'function.name'),
            arguments: self::normalizeToolCallArguments(data_get($toolCall, 'function.arguments')),
        ), $toolCalls);
    }
}
