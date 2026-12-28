<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A result Prism adds for a call that waited for a decision is sent directly
 * after its call, whatever was said after the call. Every row reads what ran
 * and the bodies of the requests.
 */

/** A reply in text, whole or streamed. */
function placementReply(string $format, bool $stream): string
{
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));

    if ($format === 'ollama') {
        return json_encode(['model' => 'm', 'created_at' => '2026-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => $text], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
    }

    if (in_array($format, ['gemini', 'vertex'], true)) {
        $reply = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];

        return $stream ? $sse([$reply]) : (string) json_encode($reply);
    }

    if ($format === 'chat') {
        $chunk = fn (array $choice): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];

        return $stream
            ? $sse([$chunk(['delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null]), $chunk(['delta' => (object) [], 'finish_reason' => 'stop'])])."data: [DONE]\n\n"
            : (string) json_encode($chunk(['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']));
    }

    if ($format === 'responses') {
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => $usage];

        return $stream ? $sse([
            ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
            ['type' => 'response.completed', 'response' => $response],
        ]) : (string) json_encode($response);
    }

    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage];

    return $stream ? $sse([
        ['type' => 'message_start', 'message' => $message],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]) : (string) json_encode([...$message, 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
}

function placementTurn(string $format, string $id): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall("item_{$id}", 'pay', ['to' => $id], $format === 'responses' ? "call_{$id}" : null)], [], [new ToolApprovalRequest("apr_{$id}", "item_{$id}")]);
}

/**
 * The marks of the last request's body, in the order they stand in it.
 *
 * @param  list<string>  $marks
 * @return list<string>
 */
function placementOrder(string $body, array $marks): array
{
    $at = array_filter(array_combine($marks, array_map(fn (string $mark): int|false => strpos($body, $mark), $marks)), is_int(...));
    asort($at);

    return array_keys($at);
}

/**
 * @param  list<object>  $messages
 * @param  list<string>  $ran
 * @param  list<string>  $bodies
 * @return array{0: ?string, 1: list<object>} the refusal, and the messages the reply holds
 */
function placementSend(string $format, string $mode, array $messages, array &$ran, array &$bodies): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.ollama.url', 'http://localhost:11434');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $mode) {
        $bodies[] = $request->body();

        return Http::response(placementReply($format, $mode === 'stream'), 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval();
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withTools([$tool])->withMessages($messages);

    try {
        if ($mode === 'stream') {
            iterator_to_array($pending->asStream(), false);

            return [null, []];
        }

        return [null, $mode === 'structured' ? $pending->asStructured()->steps->last()->messages : $pending->asText()->messages->all()];
    } catch (PrismException $e) {
        return [$e->code(), []];
    }
}

// Structured output on the Chat Completions format runs no tools.
dataset('placement sends', function (): Generator {
    foreach (['anthropic', 'gemini', 'responses', 'chat'] as $format) {
        foreach ($format === 'chat' ? ['text', 'stream'] : ['text', 'structured', 'stream'] as $mode) {
            yield "{$format}, {$mode}" => [$format, $mode];
        }
    }
});

dataset('what was said after the call', [
    'a question' => [['question'], [], 'No approval response provided'],
    'a question, then a yes' => [['question', 'yes'], ['Bob'], 'PAID_Bob'],
    'a yes, then a question' => [['yes', 'question'], ['Bob'], 'PAID_Bob'],
    'a question, then a no' => [['question', 'no'], [], 'TOO_RISKY'],
    'a no, then a question' => [['no', 'question'], [], 'TOO_RISKY'],
]);

/** @return list<object> */
function placementHistory(string $format, array $after): array
{
    return [new UserMessage('go'), placementTurn($format, 'Bob'), ...array_map(fn (string $step): object => match ($step) {
        'question' => new UserMessage('NEXT_1'),
        'yes' => new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', true)]),
        'no' => new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', false, 'TOO_RISKY')]),
    }, $after)];
}

it('sends the result directly after its call', function (string $format, string $mode, array $after, array $runs, string $answer): void {
    $ran = $bodies = [];
    [$refusal] = placementSend($format, $mode, placementHistory($format, $after), $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, $runs, 1])
        ->and(placementOrder($bodies[0], ['"pay"', $answer, 'NEXT_1']))->toBe(['"pay"', $answer, 'NEXT_1'])
        ->and(substr_count($bodies[0], $answer))->toBe(1);
})->with('placement sends')->with('what was said after the call');

it('goes on for two more questions from what the reply holds', function (string $format, string $mode, array $after, array $runs, string $answer): void {
    $ran = $bodies = [];
    [, $history] = placementSend($format, $mode, placementHistory($format, $after), $ran, $bodies);
    [, $history] = placementSend($format, $mode, [...$history, new UserMessage('NEXT_2')], $ran, $bodies);
    [$refusal] = placementSend($format, $mode, [...$history, new UserMessage('NEXT_3')], $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, $runs, 3])
        ->and(placementOrder((string) end($bodies), ['"pay"', $answer, 'NEXT_1', 'NEXT_2', 'NEXT_3']))->toBe(['"pay"', $answer, 'NEXT_1', 'NEXT_2', 'NEXT_3']);
})->with(['anthropic', 'gemini', 'responses'])->with(['text', 'structured'])->with('what was said after the call');

it('answers the call of a replaced step directly after it', function (string $format, string $mode, bool $approved, string $answer): void {
    $ran = $bodies = [];
    [$refusal] = placementSend($format, $mode, [
        new UserMessage('go'),
        placementTurn($format, 'Bob'),
        new UserMessage('NEXT_1'),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', $approved)]),
        new AssistantMessage('', [new ToolCall('item_Ann', 'pay', ['to' => 'Ann'], $format === 'responses' ? 'call_Ann' : null)]),
        new ToolResultMessage([new ToolResult('item_Ann', 'pay', ['to' => 'Ann'], 'PAID_Ann', $format === 'responses' ? 'call_Ann' : null)]),
        new UserMessage('NEXT_2'),
    ], $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, [], 1])
        ->and(placementOrder($bodies[0], ['"pay"', $answer, 'NEXT_1', 'PAID_Ann', 'NEXT_2']))->toBe(['"pay"', $answer, 'NEXT_1', 'PAID_Ann', 'NEXT_2'])
        // The message that held only the decision leaves no empty turn behind.
        ->and(array_filter(json_decode($bodies[0], true)['messages'] ?? [], fn (array $message): bool => ($message['content'] ?? null) === []))->toBe([]);
})->with('placement sends')->with([
    'approved' => [true, 'Tool call has no stored result, it may have run'],
    'denied' => [false, 'Tool call was not run because a later step replaced it'],
]);

it('sends a stored result that stands after a question beside its call', function (string $format): void {
    $ran = $bodies = [];
    [$refusal] = placementSend($format, 'text', [
        new UserMessage('go'),
        placementTurn($format, 'Bob'),
        new UserMessage('NEXT_1'),
        new ToolResultMessage([new ToolResult('item_Bob', 'pay', ['to' => 'Bob'], 'PAID_Bob', $format === 'responses' ? 'call_Bob' : null)], [new ToolApprovalResponse('apr_Bob', true)]),
    ], $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, [], 1])
        ->and(placementOrder($bodies[0], ['"pay"', 'PAID_Bob', 'NEXT_1']))->toBe(['"pay"', 'PAID_Bob', 'NEXT_1']);
})->with(['anthropic', 'gemini', 'responses', 'chat']);

it('sends a stored result and a result it adds beside their calls', function (string $format): void {
    $responses = $format === 'responses';
    $ran = $bodies = [];
    [$refusal] = placementSend($format, 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('item_Eve', 'mail', ['to' => 'Eve'], $responses ? 'call_Eve' : null), ...placementTurn($format, 'Bob')->toolCalls], [], [new ToolApprovalRequest('apr_Bob', 'item_Bob')]),
        new UserMessage('NEXT_1'),
        new ToolResultMessage([new ToolResult('item_Eve', 'mail', ['to' => 'Eve'], 'MAILED_Eve', $responses ? 'call_Eve' : null)], [new ToolApprovalResponse('apr_Bob', true)]),
    ], $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, ['Bob'], 1])
        ->and(placementOrder($bodies[0], ['"pay"', 'PAID_Bob', 'NEXT_1']))->toBe(['"pay"', 'PAID_Bob', 'NEXT_1'])
        ->and(placementOrder($bodies[0], ['"pay"', 'MAILED_Eve', 'NEXT_1']))->toBe(['"pay"', 'MAILED_Eve', 'NEXT_1']);
})->with(['anthropic', 'gemini', 'responses', 'chat']);

/**
 * Each call of the request with the result the provider reads for it: by id,
 * or, where a format sends no id, the nth result of a name for its nth call.
 *
 * @return array<string, string>
 */
function placementPairs(string $body): array
{
    $calls = $results = [];
    $walk = function (mixed $node) use (&$walk, &$calls, &$results): void {
        if (! is_array($node)) {
            return;
        }

        $arguments = $node['functionCall']['args'] ?? $node['function']['arguments'] ?? match ($node['type'] ?? null) {
            'tool_use' => $node['input'],
            'function_call' => $node['arguments'],
            default => null,
        };

        if ($arguments !== null) {
            $calls[] = [$node['call_id'] ?? $node['id'] ?? null, (is_string($arguments) ? json_decode($arguments, true) : $arguments)['to']];
        }

        if (preg_match('/PAID_\w+/', (string) json_encode($node['functionResponse'] ?? $node['content'] ?? $node['output'] ?? null), $paid) === 1 && (isset($node['functionResponse']) || ($node['role'] ?? null) === 'tool' || in_array($node['type'] ?? null, ['tool_result', 'function_call_output'], true))) {
            $results[] = [$node['tool_use_id'] ?? $node['call_id'] ?? $node['tool_call_id'] ?? null, $paid[0]];
        }

        array_map($walk, $node);
    };
    $walk(json_decode($body, true));

    $pairs = [];

    foreach ($calls as $place => [$id, $to]) {
        $own = $id === null || array_filter(array_column($results, 0)) === [] ? $results[$place] ?? null : array_values(array_filter($results, fn (array $result): bool => $result[0] === $id))[0] ?? null;
        $pairs[$to] = $own[1] ?? 'none';
    }

    return $pairs;
}

/** @return list<object> two calls of one tool, the one waiting with a yes, the other with this many results, no two alike */
function placementTwoCalls(string $format, string $waits, string $answered, int $results = 1): array
{
    $result = fn (string $text): ToolResult => new ToolResult("item_{$answered}", 'pay', ['to' => $answered], $text, $format === 'responses' ? "call_{$answered}" : null);

    return [
        new UserMessage('go'),
        new AssistantMessage('', [...placementTurn($format, 'Bob')->toolCalls, ...placementTurn($format, 'Ann')->toolCalls], [], [new ToolApprovalRequest('apr_1', "item_{$waits}")]),
        new ToolResultMessage(array_map($result, array_slice(["PAID_{$answered}", "PAID_{$answered}_AGAIN"], 0, $results))),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

it('sends each of two calls to one tool its own result', function (string $format, string $mode, string $waits, string $answered, bool $captures): void {
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', $captures);
    $ran = $bodies = [];
    [$refusal] = placementSend($format, $mode, placementTwoCalls($format, $waits, $answered), $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, [$waits], 1])
        ->and(placementPairs($bodies[0]))->toBe(['Bob' => 'PAID_Bob', 'Ann' => 'PAID_Ann'])
        ->and(placementOrder($bodies[0], ['PAID_Bob', 'PAID_Ann']))->toBe(['PAID_Bob', 'PAID_Ann']);
})->with(['anthropic', 'gemini', 'vertex', 'ollama', 'responses', 'chat'])->with(['text', 'stream'])->with([
    'the first waits' => ['Bob', 'Ann'],
    'the second waits' => ['Ann', 'Bob'],
])->with(['without captured content' => [false], 'with captured content' => [true]]);

it('refuses a call answered twice before anything runs', function (string $format, string $mode): void {
    $ran = $bodies = [];
    [$refusal] = placementSend($format, $mode, placementTwoCalls($format, 'Bob', 'Ann', results: 2), $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe(['duplicate_tool_call_id', [], 0]);
})->with(['anthropic', 'gemini', 'vertex', 'ollama', 'responses', 'chat'])->with(['text', 'stream']);

/** @return list<object> an answered call, what follows its result, and a payment to Eve with a yes */
function placementAnswered(string $format, object ...$after): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', placementTurn($format, 'Bob')->toolCalls),
        placementResult($format, 'Bob', 'PAID_Bob'),
        ...$after,
        new UserMessage('NEXT_1'),
        placementTurn($format, 'Eve'),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_Eve', true)]),
    ];
}

function placementResult(string $format, string $to, string $text): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult("item_{$to}", 'pay', ['to' => $to], $text, $format === 'responses' ? "call_{$to}" : null)]);
}

it('sends two different results of a call on Responses when any assistant message stands between them', function (string $mode, bool $calls): void {
    $between = $calls
        ? [new AssistantMessage('', placementTurn('responses', 'Ann')->toolCalls), placementResult('responses', 'Ann', 'PAID_Ann')]
        : [new AssistantMessage('')];
    $ran = $bodies = [];
    [$refusal] = placementSend('responses', $mode, placementAnswered('responses', ...[...$between, placementResult('responses', 'Bob', 'OTHER_Bob')]), $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, ['Eve'], 1])
        ->and(placementOrder($bodies[0], ['PAID_Bob', 'OTHER_Bob', 'NEXT_1', 'PAID_Eve']))->toBe(['PAID_Bob', 'OTHER_Bob', 'NEXT_1', 'PAID_Eve']);
})->with(['text', 'stream'])->with(['it sends no item' => [false], 'it makes another call' => [true]]);

it('refuses two different results of a call before an approved call runs', function (string $format, ?object $between): void {
    foreach ([[[], [null, ['Eve'], 1]], [[...($between === null ? [] : [$between]), placementResult($format, 'Bob', 'OTHER_Bob')], ['duplicate_tool_call_id', [], 0]]] as [$after, $wanted]) {
        $ran = $bodies = [];
        [$refusal] = placementSend($format, 'text', placementAnswered($format, ...$after), $ran, $bodies);

        expect([$refusal, $ran, count($bodies)])->toBe($wanted);
    }
})->with([
    'anthropic, a reply between them' => ['anthropic', new AssistantMessage('WAIT')],
    'chat, a reply between them' => ['chat', new AssistantMessage('WAIT')],
    'gemini, a reply between them' => ['gemini', new AssistantMessage('WAIT')],
    'vertex, a reply between them' => ['vertex', new AssistantMessage('WAIT')],
    'ollama, a reply between them' => ['ollama', new AssistantMessage('WAIT')],
    'responses, nothing between them' => ['responses', null],
    'responses, a question between them' => ['responses', new UserMessage('WAIT')],
]);

it('sends the same result stored twice once, and runs the approved call', function (string $format, bool $reply): void {
    $ran = $bodies = [];
    [$refusal] = placementSend($format, 'text', placementAnswered($format, ...[...($reply ? [new AssistantMessage('WAIT')] : []), placementResult($format, 'Bob', 'PAID_Bob')]), $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, ['Eve'], 1])
        ->and(substr_count($bodies[0], 'PAID_Bob'))->toBe(1);
})->with(['anthropic', 'gemini', 'vertex', 'ollama', 'responses', 'chat'])->with(['nothing between them' => [false], 'a reply between them' => [true]]);

it('sends stored results in the order of their calls, where names pair them', function (string $mode): void {
    $ran = $bodies = [];
    [$refusal] = placementSend('gemini', $mode, [
        new UserMessage('go'),
        new AssistantMessage('', [...placementTurn('gemini', 'Bob')->toolCalls, ...placementTurn('gemini', 'Ann')->toolCalls]),
        new ToolResultMessage([new ToolResult('item_Ann', 'pay', ['to' => 'Ann'], 'PAID_Ann'), new ToolResult('item_Bob', 'pay', ['to' => 'Bob'], 'PAID_Bob')]),
        placementTurn('gemini', 'Eve'),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_Eve', true)]),
    ], $ran, $bodies);

    expect([$refusal, $ran, count($bodies)])->toBe([null, ['Eve'], 1])
        ->and(strpos($bodies[0], 'PAID_Bob'))->toBeLessThan(strpos($bodies[0], 'PAID_Ann'));
})->with(['text', 'structured', 'stream']);

it('reports no denial for a conversation it refuses', function (string $format, string $code): void {
    config()->set("prism.providers.{$format}.api_key", 'k');
    Http::fake();
    $reported = [];
    $refusal = null;
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => 'ok')->requiresApproval();

    try {
        foreach (Prism::text()->using($format, 'm')->withTools([$tool])->withMessages([
            new UserMessage('go'),
            // Bob has a yes and would run; Ann has no answer and would be denied.
            new AssistantMessage('', [...placementTurn($format, 'Bob')->toolCalls, ...placementTurn($format, 'Ann')->toolCalls], [], [new ToolApprovalRequest('apr_Bob', 'item_Bob'), new ToolApprovalRequest('apr_Ann', 'item_Ann')]),
            new ToolResultMessage([new ToolResult('item_Eve', 'mail', ['to' => 'Eve'], 'MAILED_Eve')], [new ToolApprovalResponse('apr_Bob', true)]),
        ])->asStream() as $event) {
            $reported[] = $event::class;
        }
    } catch (PrismException $e) {
        $refusal = $e->code();
    }

    expect([$refusal, $reported])->toBe([$code, []]);
    Http::assertNothingSent();
})->with([['anthropic', 'unresolved_tool_result'], ['gemini', 'unresolved_tool_result']]);
