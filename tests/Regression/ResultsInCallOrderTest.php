<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * Where a format pairs results by the tool's name, the provider reads the
 * results of one tool as the answers to its calls, in order. Every row reads
 * the request the way such a provider does and says which text stands under
 * which call.
 */

const CALL_ORDER_REPEATED = 'Tool call was not run because another call in this step has the same id';

/** @param  list<string>  $to  the calls of the reply; none: a text */
function callOrderReply(string $provider, bool $stream, array $to): string
{
    if ($provider === 'ollama') {
        return json_encode([
            'model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1,
            'message' => ['role' => 'assistant', 'content' => $to === [] ? 'DONE' : '', ...($to === [] ? [] : ['tool_calls' => array_map(fn (string $name): array => ['function' => ['name' => 'pay', 'arguments' => ['to' => $name]]], $to)])],
        ])."\n";
    }

    $body = json_encode([
        'candidates' => [['content' => ['role' => 'model', 'parts' => $to === [] ? [['text' => 'DONE']] : array_map(fn (string $name): array => ['functionCall' => ['name' => 'pay', 'args' => ['to' => $name]]], $to)], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
    ]);

    return $stream ? "data: {$body}\n\n" : $body;
}

/**
 * One send. Bob and Ben need a yes, Ann and Cid do not.
 *
 * @param  list<object>  $messages
 * @param  list<string>  $calls  of the first reply; every further reply is a text
 * @return array{code: ?string, ran: list<string>, bodies: list<array<string, mixed>>, stored: list<object>}
 */
function callOrderSend(string $provider, bool $stream, array $messages, array $calls = []): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    $bodies = $ran = $stored = [];
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $provider, $stream, $calls) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(callOrderReply($provider, $stream, count($bodies) === 1 ? $calls : []), 200, ['Content-Type' => 'application/json']);
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval(fn (array $arguments): bool => str_starts_with((string) ($arguments['to'] ?? ''), 'B'));
    $look = Tool::as('look')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => "SAW_{$to}");
    $request = Prism::text()->using($provider, 'm')->withTools([$pay, $look])->withMaxSteps(3)->withMessages($messages);

    try {
        $stored = $stream
            ? [...$messages, ...StreamedMessages::fromEvents(iterator_to_array($request->asStream(), false))->all()]
            : $request->asText()->messages->all();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies, 'stored' => $stored];
}

/**
 * What a provider that pairs by name reads: per call, the text of the next
 * result of its tool that no earlier call of the tool has taken.
 *
 * @param  array<string, mixed>  $body
 * @return list<array{string, ?string}> the argument of a call, and its text
 */
function callOrderRead(array $body): array
{
    $read = $open = [];

    foreach ($body['contents'] ?? $body['messages'] as $message) {
        $calls = array_filter(array_column($message['parts'] ?? [], 'functionCall')) ?: array_column($message['tool_calls'] ?? [], 'function');

        if ($calls !== []) {
            $open = [];
        }

        foreach ($calls as $call) {
            $open[] = [$call['name'], count($read)];
            $read[] = [($call['args'] ?? $call['arguments'])['to'], null];
        }

        $results = array_map(fn (array $response): array => [$response['name'], json_decode((string) $response['response']['content'], true)], array_column($message['parts'] ?? [], 'functionResponse'));

        if (($message['role'] ?? null) === 'tool') {
            $results[] = [$message['tool_name'], $message['content']];
        }

        foreach ($results as [$name, $text]) {
            foreach ($open as $at => [$tool, $place]) {
                if ($tool === $name) {
                    $read[$place][1] = $text;
                    unset($open[$at]);

                    continue 2;
                }
            }

            $read[] = ['no call', $text];
        }
    }

    return $read;
}

/** @param  list<object>  $messages */
function callOrderYes(array $messages): ToolResultMessage
{
    $requests = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $messages));

    return new ToolResultMessage([], array_map(fn (ToolApprovalRequest $request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $requests));
}

/** @param  array<string, mixed>|null  $args */
function callOrderResult(string $id, string $to, string $text, string $tool = 'pay', ?array $args = null): ToolResult
{
    return new ToolResult($id, $tool, $args ?? ['to' => $to], $text);
}

dataset('by name', [
    'gemini, streamed' => ['gemini', true],
    'gemini, whole' => ['gemini', false],
    'vertex, streamed' => ['vertex', true],
    'vertex, whole' => ['vertex', false],
    'ollama, streamed' => ['ollama', true],
    'ollama, whole' => ['ollama', false],
]);

it('goes on with its own conversation when the first of two calls of a tool waited', function (string $provider, bool $stream): void {
    $first = callOrderSend($provider, $stream, [new UserMessage('GO')], ['Bob', 'Ann']);
    $second = callOrderSend($provider, $stream, [...$first['stored'], callOrderYes($first['stored'])]);
    $third = callOrderSend($provider, $stream, [...$second['stored'], new UserMessage('NEXT')]);

    expect([$first['ran'], $second['ran'], $third['ran']])->toBe([['Ann'], ['Bob'], []])
        ->and([$second['code'], $third['code'], count($third['bodies'])])->toBe([null, null, 1])
        ->and(callOrderRead($second['bodies'][0]))->toBe([['Bob', 'PAID_Bob'], ['Ann', 'PAID_Ann']])
        ->and(callOrderRead($third['bodies'][0]))->toBe([['Bob', 'PAID_Bob'], ['Ann', 'PAID_Ann']]);
})->with('by name');

it('goes on with its own conversation when two of three calls of a tool waited', function (string $provider, bool $stream): void {
    $first = callOrderSend($provider, $stream, [new UserMessage('GO')], ['Bob', 'Ann', 'Ben']);
    $second = callOrderSend($provider, $stream, [...$first['stored'], callOrderYes($first['stored'])]);
    $third = callOrderSend($provider, $stream, [...$second['stored'], new UserMessage('NEXT')]);

    expect([$first['ran'], $second['ran'], $third['ran'], $third['code']])->toBe([['Ann'], ['Bob', 'Ben'], [], null])
        ->and(callOrderRead($third['bodies'][0]))->toBe([['Bob', 'PAID_Bob'], ['Ann', 'PAID_Ann'], ['Ben', 'PAID_Ben']]);
})->with('by name');

// Stored calls with ids of their own, under the tool's name, or with none.
it('puts each stored result under its own call', function (string $provider, bool $stream, array $ids, array $results, array $read): void {
    $call = fn (string $id, string $to): ToolCall => new ToolCall($id, 'pay', ['to' => $to]);
    $messages = [new UserMessage('GO'), new AssistantMessage('', array_map($call, $ids, array_slice(['Bob', 'Ann', 'Ben'], 0, count($ids)))), ...array_map(fn (array $of): ToolResultMessage => new ToolResultMessage($of), $results), new AssistantMessage('DONE'), new UserMessage('NEXT')];
    $sent = callOrderSend($provider, $stream, $messages);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and(callOrderRead($sent['bodies'][0]))->toBe($read);
})->with('by name')->with([
    'ids of their own' => [['c1', 'c2'], [[callOrderResult('c2', 'Ann', 'PAID_Ann')], [callOrderResult('c1', 'Bob', 'PAID_Bob')]], [['Bob', 'PAID_Bob'], ['Ann', 'PAID_Ann']]],
    'ids of their own, in one message' => [['c1', 'c2'], [[callOrderResult('c2', 'Ann', 'PAID_Ann'), callOrderResult('c1', 'Bob', 'PAID_Bob')]], [['Bob', 'PAID_Bob'], ['Ann', 'PAID_Ann']]],
    'ids of their own, equal arguments' => [['c1', 'c2'], [[callOrderResult('c2', 'Bob', 'SECOND'), callOrderResult('c1', 'Bob', 'FIRST')]], [['Bob', 'FIRST'], ['Ann', 'SECOND']]],
    'the tool\'s name as id' => [['pay', 'pay'], [[callOrderResult('pay', 'Ann', 'PAID_Ann'), callOrderResult('pay', 'Bob', CALL_ORDER_REPEATED)]], [['Bob', CALL_ORDER_REPEATED], ['Ann', 'PAID_Ann']]],
    'no id' => [['', ''], [[callOrderResult('', 'Ann', 'PAID_Ann'), callOrderResult('', 'Bob', CALL_ORDER_REPEATED)]], [['Bob', CALL_ORDER_REPEATED], ['Ann', 'PAID_Ann']]],
    'three calls under the tool\'s name' => [['pay', 'pay', 'pay'], [[callOrderResult('pay', 'Ann', 'PAID_Ann'), callOrderResult('pay', 'Bob', 'B1'), callOrderResult('pay', 'Ben', 'B2')]], [['Bob', 'B1'], ['Ann', 'PAID_Ann'], ['Ben', 'B2']]],
]);

it('leaves results in the stored order when they do not name one call each', function (string $provider, bool $stream, string $id, array $arguments, array $results): void {
    $messages = [new UserMessage('GO'), new AssistantMessage('', array_map(fn (array $of): ToolCall => new ToolCall($id, 'pay', $of), $arguments)), new ToolResultMessage(array_map(fn (array $of): ToolResult => new ToolResult($id, 'pay', ...$of), $results)), new AssistantMessage('DONE'), new UserMessage('NEXT')];
    $sent = callOrderSend($provider, $stream, $messages);

    expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1])
        ->and(array_column(callOrderRead($sent['bodies'][0]), 1))->toBe(array_column($results, 1));
})->with('by name')->with([
    'equal calls' => ['pay', [['to' => 'Bob'], ['to' => 'Bob']], [[['to' => 'Bob'], 'ONE'], [['to' => 'Bob'], 'TWO']]],
    'equal calls without an id' => ['', [['to' => 'Bob'], ['to' => 'Bob']], [[['to' => 'Bob'], 'ONE'], [['to' => 'Bob'], 'TWO']]],
    'results without arguments' => ['pay', [['to' => 'Bob'], ['to' => 'Ann']], [[[], 'ONE'], [[], 'TWO']]],
    'one of two results without arguments' => ['pay', [['to' => 'Bob'], ['to' => 'Ann']], [[['to' => 'Ann'], 'ONE'], [[], 'TWO']]],
    'two results with the arguments of one call' => ['pay', [['to' => 'Bob'], ['to' => 'Ann']], [[['to' => 'Ann'], 'ONE'], [['to' => 'Ann'], 'TWO']]],
]);

it('knows a call by its arguments whatever the order of their keys', function (string $provider, bool $stream): void {
    $messages = [
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('pay', 'pay', ['to' => 'Bob', 'for' => ['a' => 1, 'b' => [2, 3]]]), new ToolCall('pay', 'pay', ['to' => 'Bob', 'for' => ['a' => 1, 'b' => [3, 2]]])]),
        new ToolResultMessage([new ToolResult('pay', 'pay', ['for' => ['b' => [3, 2], 'a' => 1], 'to' => 'Bob'], 'SECOND'), new ToolResult('pay', 'pay', ['for' => ['b' => [2, 3], 'a' => 1], 'to' => 'Bob'], 'FIRST')]),
        new UserMessage('NEXT'),
    ];

    expect(array_column(callOrderRead(callOrderSend($provider, $stream, $messages)['bodies'][0]), 1))->toBe(['FIRST', 'SECOND']);
})->with('by name');

it('leaves the results of two different tools as they are stored', function (string $provider, bool $stream): void {
    $send = fn (array $results): array => callOrderSend($provider, $stream, [new UserMessage('GO'), new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Bob']), new ToolCall('c2', 'look', ['to' => 'Ann'])]), new ToolResultMessage($results), new UserMessage('NEXT')])['bodies'][0];
    $body = json_encode($send([callOrderResult('c2', 'Ann', 'SAW_Ann', 'look'), callOrderResult('c1', 'Bob', 'PAID_Bob')]));

    expect(strpos($body, 'SAW_Ann'))->toBeInt()->toBeLessThan(strpos($body, 'PAID_Bob'));
})->with('by name');

it('leaves the order alone where a result is sent under the id of its call', function (bool $stream): void {
    $messages = [new UserMessage('GO'), new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Bob']), new ToolCall('c2', 'pay', ['to' => 'Ann'])]), new ToolResultMessage([callOrderResult('c2', 'Ann', 'PAID_Ann'), callOrderResult('c1', 'Bob', 'PAID_Bob')]), new UserMessage('NEXT')];
    $bodies = [];
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'stop here']], 400);
    });
    $request = Prism::text()->using('anthropic', 'm')->withMessages($messages);

    expect(fn (): mixed => $stream ? iterator_to_array($request->asStream(), false) : $request->asText())->toThrow(PrismException::class)
        ->and(array_map(fn (array $block): array => [$block['tool_use_id'], $block['content']], $bodies[0]['messages'][2]['content']))->toBe([['c2', 'PAID_Ann'], ['c1', 'PAID_Bob']]);
})->with(['streamed' => [true], 'whole' => [false]]);
