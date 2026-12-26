<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Within one step, the key a result pairs by names one call: no two calls of
// an assistant message share it, on the formats that pair by id and on
// Responses (its call_id, or its item id), stored items included, and no call
// is answered twice. A later step can use a key again once the call before it has its result.
// Such a request is refused before an approved call runs. Where nothing runs,
// it goes out as it is stored; stored items that share a call_id are refused
// as stored content. Every check reads the wire.

/** @return array{0: int, 1: ?string} requests sent, the refusal code */
function duplicateCallSend(string $provider, string $path, array $messages): array
{
    foreach (['anthropic', 'openai', 'mistral', 'groq', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    $sent = 0;
    Http::fake(function (Request $request) use (&$sent) {
        $sent++;

        return Http::response(['error' => ['message' => 'stop']], 400);
    });
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;
    $code = null;

    try {
        if ($path === 'text') {
            Prism::text()->using($name, 'm')->withMessages($messages)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using($name, 'm')
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->asStructured();
        } else {
            iterator_count(Prism::text()->using($name, 'm')->withMessages($messages)->asStream());
        }
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return [$sent, $code];
}

function duplicateCallCells(array $providers): array
{
    $cells = [];

    foreach ($providers as $provider) {
        foreach (['text', 'stream', 'structured'] as $path) {
            $cells["{$provider}/{$path}"] = [$provider, $path];
        }
    }

    return $cells;
}

$byId = duplicateCallCells(['anthropic', 'openai-chat', 'mistral']);
$responses = duplicateCallCells(['openai-responses']);

$turn = fn (array $calls, array $results, array $stored = []): array => [
    new UserMessage('go'),
    new AssistantMessage('', $calls, $stored),
    ...($results === [] ? [] : [new ToolResultMessage($results)]),
    new UserMessage('next'),
];

it('sends two calls of one message sharing an id, when nothing runs', function (string $provider, string $path, bool $answered) use ($turn): void {
    [$sent, $code] = duplicateCallSend($provider, $path, $turn(
        [new ToolCall('c1', 'lookup', ['q' => 'a']), new ToolCall('c1', 'lookup', ['q' => 'b'])],
        $answered ? [new ToolResult('c1', 'lookup', ['q' => 'a'], 'one')] : [],
    ));

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with($byId)->with(['answered' => [true], 'unanswered' => [false]]);

it('sends a call answered twice, when nothing runs', function (string $provider, string $path) use ($turn): void {
    [$sent, $code] = duplicateCallSend($provider, $path, $turn(
        [new ToolCall('c1', 'lookup', ['q' => 'a'])],
        [new ToolResult('c1', 'lookup', ['q' => 'a'], 'one'), new ToolResult('c1', 'lookup', ['q' => 'a'], 'two')],
    ));

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with($byId);

it('sends two calls sharing an id beside a result of no call, when nothing runs', function (string $provider, string $path) use ($turn): void {
    [$sent, $code] = duplicateCallSend($provider, $path, $turn(
        [new ToolCall('c1', 'lookup', ['q' => 'a']), new ToolCall('c1', 'lookup', ['q' => 'b'])],
        [new ToolResult('zz', 'lookup', ['q' => 'a'], 'one')],
    ));

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with($byId);

it('sends two Responses calls of one message sharing a key, when nothing runs', function (string $provider, string $path, array $first, array $second) use ($turn): void {
    [$sent, $code] = duplicateCallSend($provider, $path, $turn(
        [new ToolCall($first[0], 'lookup', ['q' => 'a'], $first[1]), new ToolCall($second[0], 'lookup', ['q' => 'b'], $second[1])],
        [new ToolResult($first[0], 'lookup', ['q' => 'a'], 'one', $first[1])],
    ));

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with($responses)->with([
    'a call_id' => [['fc_1', 'call_1'], ['fc_2', 'call_1']],
    'an item id' => [['fc_1', 'call_1'], ['fc_1', 'call_2']],
]);

it('refuses two stored Responses function_call items sharing a call_id, and sends two sharing an item id', function (string $provider, string $path, string $key) use ($turn): void {
    $item = fn (string $id, string $callId, string $q): array => ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'name' => 'lookup', 'arguments' => json_encode(['q' => $q])];

    [$sent, $code] = duplicateCallSend($provider, $path, $turn(
        [new ToolCall('fc_1', 'lookup', ['q' => 'a'], 'call_1'), new ToolCall('fc_2', 'lookup', ['q' => 'b'], 'call_2')],
        [new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'one', 'call_1'), new ToolResult('fc_2', 'lookup', ['q' => 'b'], 'two', 'call_2')],
        ['output_items' => $key === 'call_id'
            ? [$item('fc_1', 'call_1', 'a'), $item('fc_2', 'call_1', 'b')]
            : [$item('fc_1', 'call_1', 'a'), $item('fc_1', 'call_2', 'b')]],
    ));

    if ($key === 'call_id') {
        expect([$sent, $code])->toBe([0, 'unreplayable_stored_content']);

        return;
    }

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with($responses)->with(['call_id', 'item id']);

it('sends calls of one message with distinct keys, each answered once', function (string $provider, string $path) use ($turn): void {
    [$sent, $code] = duplicateCallSend($provider, $path, $turn(
        [new ToolCall('fc_1', 'lookup', ['q' => 'a'], 'call_1'), new ToolCall('fc_2', 'lookup', ['q' => 'b'], 'call_2')],
        [new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'one', 'call_1'), new ToolResult('fc_2', 'lookup', ['q' => 'b'], 'two', 'call_2')],
    ));

    expect($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id', 'stored_content_refused']);
    expect($sent)->toBe(1);
})->with([...$byId, ...$responses]);

it('sends one call id reused in a later step, each call with its own result', function (string $provider, string $path, string $between): void {
    [$sent, $code] = duplicateCallSend($provider, $path, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'lookup', ['q' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'lookup', ['q' => 'a'], 'one', 'c1')]),
        ...match ($between) {
            'a user turn' => [new UserMessage('next')],
            'a reply in text' => [new AssistantMessage('ok')],
            default => [],
        },
        new AssistantMessage('', [new ToolCall('c1', 'lookup', ['q' => 'b'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'lookup', ['q' => 'b'], 'two', 'c1')]),
        new UserMessage('again'),
    ]);

    expect($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id', 'stored_content_refused']);
    expect($sent)->toBe(1);
})->with(duplicateCallCells(['anthropic', 'openai-chat', 'mistral', 'groq', 'deepseek', 'openrouter', 'z', 'requesty', 'qwen', 'azure']))
    ->with(['nothing between' => ['nothing'], 'a user turn between' => ['a user turn'], 'a reply in text between' => ['a reply in text']]);

// xAI numbers the calls of each response afresh, so there an id names a call
// of its own step only: such a history is sent as it is, each result in the
// turn of the call it answers.
it('sends an xAI history whose later step reuses an earlier step\'s call id, each result beside its own call', function (string $path, string $between): void {
    [$sent] = duplicateCallSend('xai', $path, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'lookup', ['q' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'lookup', ['q' => 'a'], 'one', 'c1')]),
        ...match ($between) {
            'a user turn' => [new UserMessage('next')],
            'a reply in text' => [new AssistantMessage('ok')],
            default => [],
        },
        new AssistantMessage('', [new ToolCall('c1', 'lookup', ['q' => 'b'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'lookup', ['q' => 'b'], 'two', 'c1')]),
        new UserMessage('again'),
    ]);

    $wire = [];
    foreach (json_decode((string) Http::recorded()[0][0]->body(), true)['messages'] ?? [] as $message) {
        $wire[] = match (true) {
            isset($message['tool_calls']) => array_map(fn (array $c): string => "call {$c['id']} {$c['function']['arguments']}", $message['tool_calls']),
            ($message['role'] ?? null) === 'tool' => ["result {$message['tool_call_id']} {$message['content']}"],
            default => [(string) ($message['role'] ?? '')],
        };
    }

    expect($sent)->toBe(1)
        ->and(array_merge(...$wire))->toBe([
            'user',
            'call c1 {"q":"a"}', 'result c1 one',
            ...match ($between) {
                'a user turn' => ['user'],
                'a reply in text' => ['assistant'],
                default => [],
            },
            'call c1 {"q":"b"}', 'result c1 two',
            'user',
        ]);
})->with(['text', 'stream', 'structured'])
    ->with(['nothing between' => ['nothing'], 'a user turn between' => ['a user turn'], 'a reply in text between' => ['a reply in text']]);
