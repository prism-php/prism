<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Where a result pairs with its call by an id, a call the provider sends under
// the id of a call without its result cannot be told apart from that call. It
// is refused as a duplicate when it arrives: nothing runs, and no further
// request is sent. Once that call has its one result, the id names the new
// call. On Responses the call_id and the item id are each judged that way;
// a call_id equal to an item id is not the same key, and is sent. xAI numbers
// the calls of each response afresh, so there such a call is given an id of
// its own instead, runs under it, and leaves the history as it was. Every
// check reads what ran and what was sent.

/** @return array{0: string, 1: string} the first response and the final one */
function receivedCollisionBodies(string $provider, string $path, string $id, string $callId): array
{
    $stream = $path === 'stream';
    $done = $path === 'structured' ? '{"a":"x"}' : 'done';
    $sse = fn (array $events): string => implode('', array_map(fn (array $e): string => "event: {$e['type']}\ndata: ".json_encode($e)."\n\n", $events));

    if ($provider === 'anthropic') {
        $start = fn (string $mid): array => ['type' => 'message_start', 'message' => ['id' => $mid, 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
        $end = fn (string $reason): array => [
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $reason], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ];

        return $stream ? [
            $sse([$start('msg_1'),
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => 'lookup', 'input' => []]],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']],
                ['type' => 'content_block_stop', 'index' => 0], ...$end('tool_use')]),
            $sse([$start('msg_2'),
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $done]],
                ['type' => 'content_block_stop', 'index' => 0], ...$end('end_turn')]),
        ] : [
            json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'tool_use', 'id' => $id, 'name' => 'lookup', 'input' => ['q' => 'a']]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
            json_encode(['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $done]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
        ];
    }

    if ($provider === 'openai-responses') {
        $item = ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'status' => 'completed', 'name' => 'lookup', 'arguments' => '{"q":"a"}'];
        $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
        $message = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $done, 'annotations' => []]]];
        $response = fn (string $rid, array $output): array => ['id' => $rid, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm', 'output' => $output, 'usage' => $usage];

        return $stream ? [
            $sse([
                ['type' => 'response.created', 'sequence_number' => 0, 'response' => [...$response('resp_1', []), 'status' => 'in_progress']],
                ['type' => 'response.output_item.added', 'sequence_number' => 1, 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
                ['type' => 'response.function_call_arguments.done', 'sequence_number' => 2, 'output_index' => 0, 'item_id' => $id, 'arguments' => '{"q":"a"}'],
                ['type' => 'response.output_item.done', 'sequence_number' => 3, 'output_index' => 0, 'item' => $item],
                ['type' => 'response.completed', 'sequence_number' => 4, 'response' => $response('resp_1', [$item])],
            ]),
            $sse([
                ['type' => 'response.created', 'sequence_number' => 0, 'response' => [...$response('resp_2', []), 'status' => 'in_progress']],
                ['type' => 'response.output_text.delta', 'sequence_number' => 1, 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $done],
                ['type' => 'response.completed', 'sequence_number' => 2, 'response' => $response('resp_2', [$message])],
            ]),
        ] : [json_encode($response('resp_1', [$item])), json_encode($response('resp_2', [$message]))];
    }

    $call = [...($stream ? ['index' => 0] : []), 'id' => $id, 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"q":"a"}']];
    $wrap = fn (array $data): array => $provider === 'qwen'
        ? ['output' => ['choices' => $data['choices']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r']
        : ['id' => 'c', 'object' => $stream ? 'chat.completion.chunk' : 'chat.completion', 'model' => 'm', ...$data, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];

    if (! $stream) {
        return [
            json_encode($wrap(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]], 'finish_reason' => 'tool_calls']]])),
            json_encode($wrap(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $done], 'finish_reason' => 'stop']]])),
        ];
    }

    $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode($wrap(['choices' => [['index' => 0, $provider === 'qwen' ? 'message' : 'delta' => $delta, 'finish_reason' => $finish]]]))."\n\n";
    $end = $provider === 'qwen' ? '' : "data: [DONE]\n\n";

    return [
        $chunk(['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]], null).$chunk([], 'tool_calls').$end,
        $chunk(['role' => 'assistant', 'content' => $done], null).$chunk([], 'stop').$end,
    ];
}

/** @return array{ran: list<string>, sent: int, code: ?string} */
function receivedCollisionRun(string $provider, string $path, array $history, string $id, string $callId = ''): array
{
    foreach (['anthropic', 'openai', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure'] as $key) {
        config()->set("prism.providers.{$key}.api_key", 'k');
    }
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');

    [$first, $final] = receivedCollisionBodies($provider, $path, $id, $callId === '' ? $id : $callId);
    $type = $path === 'stream' ? 'text/event-stream' : 'application/json';
    Http::fake(['*' => Http::sequence()->push($first, 200, ['Content-Type' => $type])->whenEmpty(Http::response($final, 200, ['Content-Type' => $type]))]);

    $ran = [];
    $tool = Tool::as('lookup')->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return "found {$q}";
    });
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;
    $code = null;

    try {
        if ($path === 'structured') {
            Prism::structured()->using($name, 'm')->withTools([$tool])->withMaxSteps(3)
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($history)->asStructured();
        } else {
            $pending = Prism::text()->using($name, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($history);
            $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
        }
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return ['ran' => $ran, 'sent' => Http::recorded()->count(), 'code' => $code];
}

/** A history whose one call, made under $id (and on Responses $callId), is answered. */
function receivedCollisionHistory(string $id, ?string $callId = null, bool $earlier = false): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($id, 'lookup', ['q' => 'z'], $callId)]),
        new ToolResultMessage([new ToolResult($id, 'lookup', ['q' => 'z'], 'found z', $callId)]),
        ...($earlier ? [new UserMessage('more'), new AssistantMessage('ok')] : []),
        new UserMessage('next'),
    ];
}

$byIdCells = [];
foreach (['openai-chat', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure', 'anthropic'] as $provider) {
    foreach (['text', 'stream'] as $path) {
        $byIdCells["{$provider}/{$path}"] = [$provider, $path];
    }
}
foreach (['mistral', 'openrouter', 'requesty', 'anthropic'] as $provider) {
    $byIdCells["{$provider}/structured"] = [$provider, 'structured'];
}
$responsesCells = [];
foreach (['text', 'stream', 'structured'] as $path) {
    $responsesCells["openai-responses/{$path}"] = ['openai-responses', $path];
}

// Mistral takes only nine letters and digits on its wire.
$heldId = fn (string $provider, string $suffix): string => $provider === 'mistral' ? substr(str_pad($suffix, 9, 'x'), 0, 9) : "call_{$suffix}";

$refusingCells = array_filter($byIdCells, fn (array $cell): bool => $cell[0] !== 'xai');

/** @return list<array{0: string, 1: string, 2: string}> each call and result on the wire, in the order sent: kind, id, arguments or content */
function receivedCollisionChatWire(mixed $body): array
{
    $found = [];

    foreach (is_array($body) ? ($body['messages'] ?? []) : [] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $found[] = ['call', (string) ($call['id'] ?? ''), (string) ($call['function']['arguments'] ?? '')];
        }
        if (($message['role'] ?? null) === 'tool') {
            $found[] = ['result', (string) ($message['tool_call_id'] ?? ''), (string) ($message['content'] ?? '')];
        }
    }

    return $found;
}

it('runs a call that arrives under an id a call and its result of the history hold, and sends its result', function (string $provider, string $path, bool $earlier) use ($heldId): void {
    $held = $heldId($provider, 'held');
    // Mistral's structured path asks once more for the structured answer.
    $sent = $provider === 'mistral' && $path === 'structured' ? 3 : 2;

    expect(receivedCollisionRun($provider, $path, receivedCollisionHistory($held, earlier: $earlier), $held))
        ->toBe(['ran' => ['a'], 'sent' => $sent, 'code' => null]);
})->with($refusingCells)->with(['the turn before' => [false], 'an earlier turn' => [true]]);

it('runs an xAI call that arrives under an id the history holds under an id of its own, leaving the history as it was', function (string $path, bool $earlier): void {
    $run = receivedCollisionRun('xai', $path, receivedCollisionHistory('call_held', earlier: $earlier), 'call_held');
    $wire = receivedCollisionChatWire(json_decode((string) Http::recorded()[1][0]->body(), true));

    expect($run)->toBe(['ran' => ['a'], 'sent' => 2, 'code' => null])
        ->and($wire)->toHaveCount(4)
        ->and($wire[0])->toBe(['call', 'call_held', '{"q":"z"}'])
        ->and($wire[1])->toBe(['result', 'call_held', 'found z'])
        ->and($wire[2][0])->toBe('call')
        ->and($wire[2][1])->toMatch('/\Acall_[0-9a-f]{32}\z/')
        ->and($wire[2][2])->toBe('{"q":"a"}')
        ->and($wire[3])->toBe(['result', $wire[2][1], 'found a']);
})->with(['text', 'stream'])->with(['the turn before' => [false], 'an earlier turn' => [true]]);

it('runs a call that arrives under an id the history does not hold, and sends its result', function (string $provider, string $path) use ($heldId): void {
    // Mistral's structured path asks once more for the structured answer.
    $sent = $provider === 'mistral' && $path === 'structured' ? 3 : 2;

    expect(receivedCollisionRun($provider, $path, receivedCollisionHistory($heldId($provider, 'held')), $heldId($provider, 'fresh')))
        ->toBe(['ran' => ['a'], 'sent' => $sent, 'code' => null]);
})->with($byIdCells);

it('refuses a call that arrives under the id of a call of the history without a result, running nothing', function (string $provider, string $path, string $asked) use ($heldId): void {
    $held = $heldId($provider, 'held');

    expect(receivedCollisionRun($provider, $path, [new UserMessage('go'), new AssistantMessage('', [new ToolCall($held, 'lookup', ['q' => $asked])])], $held))
        ->toBe(['ran' => [], 'sent' => 1, 'code' => 'duplicate_tool_call_id']);
})->with($refusingCells)->with(['other arguments' => ['z'], 'the same arguments' => ['a']]);

it('refuses a Responses call whose call_id or item id a call of the history without a result holds, running nothing', function (string $provider, string $path, string $id, string $callId, string $asked): void {
    expect(receivedCollisionRun($provider, $path, [new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_held', 'lookup', ['q' => $asked], 'call_held')])], $id, $callId))
        ->toBe(['ran' => [], 'sent' => 1, 'code' => 'duplicate_tool_call_id']);
})->with($responsesCells)->with([
    'a held call_id' => ['fc_new', 'call_held'],
    'a held item id' => ['fc_held', 'call_new'],
    'both' => ['fc_held', 'call_held'],
])->with(['other arguments' => ['z'], 'the same arguments' => ['a']]);

it('runs a Responses call whose call_id or item id the history holds for a call with its result', function (string $provider, string $path, string $id, string $callId): void {
    expect(receivedCollisionRun($provider, $path, receivedCollisionHistory('fc_held', 'call_held'), $id, $callId))
        ->toBe(['ran' => ['a'], 'sent' => 2, 'code' => null]);
})->with($responsesCells)->with([
    'a held call_id' => ['fc_new', 'call_held'],
    'a held item id' => ['fc_held', 'call_new'],
]);

it('runs a Responses call whose call_id is a held item id, or whose item id is a held call_id: they are not the same key', function (string $provider, string $path, string $id, string $callId): void {
    expect(receivedCollisionRun($provider, $path, receivedCollisionHistory('fc_held', 'call_held'), $id, $callId))
        ->toBe(['ran' => ['a'], 'sent' => 2, 'code' => null]);
})->with($responsesCells)->with([
    'call_id names a held item id' => ['fc_new', 'fc_held'],
    'item id names a held call_id' => ['call_held', 'call_new'],
    'neither is held' => ['fc_new', 'call_new'],
]);

/** Two turns with calls under one id; the later one has its result, the first only when $answered. */
function receivedCollisionTwoTurns(string $id, ?string $callId, bool $answered): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($id, 'lookup', ['q' => 'y'], $callId)]),
        ...($answered ? [new ToolResultMessage([new ToolResult($id, 'lookup', ['q' => 'y'], 'found y', $callId)])] : []),
        new UserMessage('more'),
        new AssistantMessage('', [new ToolCall($id, 'lookup', ['q' => 'z'], $callId)]),
        new ToolResultMessage([new ToolResult($id, 'lookup', ['q' => 'z'], 'found z', $callId)]),
        new UserMessage('next'),
    ];
}

/** One turn with two calls, the second under $second, and a result for each id. */
function receivedCollisionTwoCalls(string $id, string $second, ?string $callId, ?string $secondCallId): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($id, 'lookup', ['q' => 'y'], $callId), new ToolCall($second, 'lookup', ['q' => 'z'], $secondCallId)]),
        new ToolResultMessage([
            new ToolResult($id, 'lookup', ['q' => 'y'], 'found y', $callId),
            ...($second === $id ? [] : [new ToolResult($second, 'lookup', ['q' => 'z'], 'found z', $secondCallId)]),
        ]),
        new UserMessage('next'),
    ];
}

$openIdCells = [];
foreach ($refusingCells as $name => [$provider, $path]) {
    $openIdCells[$name] = [$provider, $path];
}
$openIdCells = [...$openIdCells, ...$responsesCells];

it('runs no call that arrives under an id an earlier call without a result holds, also when a later call has its own', function (string $provider, string $path) use ($heldId): void {
    $held = $heldId($provider, 'held');
    $callId = $provider === 'openai-responses' ? 'call_shared' : null;
    $run = receivedCollisionRun($provider, $path, receivedCollisionTwoTurns($held, $callId, answered: false), $held, $callId ?? '');

    expect($run['ran'])->toBe([])
        ->and($run['code'])->toBe('duplicate_tool_call_id')
        ->and($run['sent'])->toBeLessThan(2);
})->with($openIdCells);

it('runs a call that arrives under an id once both earlier calls have their results', function (string $provider, string $path) use ($heldId): void {
    $held = $heldId($provider, 'held');
    $callId = $provider === 'openai-responses' ? 'call_shared' : null;
    $sent = $provider === 'mistral' && $path === 'structured' ? 3 : 2;

    expect(receivedCollisionRun($provider, $path, receivedCollisionTwoTurns($held, $callId, answered: true), $held, $callId ?? ''))
        ->toBe(['ran' => ['a'], 'sent' => $sent, 'code' => null]);
})->with($openIdCells);

it('runs no call that arrives under an id two calls of one turn hold with one result', function (string $provider, string $path) use ($heldId): void {
    $held = $heldId($provider, 'held');
    $callId = $provider === 'openai-responses' ? 'call_shared' : null;
    $run = receivedCollisionRun($provider, $path, receivedCollisionTwoCalls($held, $held, $callId, $callId), $held, $callId ?? '');

    expect($run['ran'])->toBe([])
        ->and($run['code'])->toBe('duplicate_tool_call_id')
        ->and($run['sent'])->toBeLessThan(2);
})->with($openIdCells);

it('runs a call that arrives under the id of one of two calls of a turn that have their own ids and results', function (string $provider, string $path) use ($heldId): void {
    $held = $heldId($provider, 'held');
    $callId = $provider === 'openai-responses' ? 'call_shared' : null;
    $sent = $provider === 'mistral' && $path === 'structured' ? 3 : 2;
    $history = receivedCollisionTwoCalls($held, $heldId($provider, 'other'), $callId, $callId === null ? null : 'call_other');

    expect(receivedCollisionRun($provider, $path, $history, $held, $callId ?? ''))
        ->toBe(['ran' => ['a'], 'sent' => $sent, 'code' => null]);
})->with($openIdCells);
