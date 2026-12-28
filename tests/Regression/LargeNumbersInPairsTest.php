<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * From 2^53 on, one float can stand for more than one written number. A result
 * holds decoded arguments, so under an id used twice it can fit both calls.
 * What is read is the request, and the code of a refusal.
 */

/** @return array{code: ?string, body: array<string, mixed>} */
function largeNumbersSend(string $provider, array $messages): array
{
    foreach (['openai', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', 'responses');
    $body = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$body, $provider) {
        $body = json_decode((string) $request->body(), true);

        return Http::response($provider === 'gemini'
            ? ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'OK']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]
            : ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });

    try {
        Prism::text()->using($provider, 'm')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'body' => $body];
}

function largeNumbersCall(string $n, string $id = 'call_1'): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall($id, 'look', '{"n":'.$n.'}', $id)]);
}

function largeNumbersResult(int|float $n, string $text, string $id = 'call_1'): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($id, 'look', ['n' => $n], $text, $id)]);
}

/** @return list<string> */
function largeNumbersOutputs(array $body): array
{
    return array_column(array_filter($body['input'] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output');
}

it('sends a call under an id used before when the result after it is its own', function (string $first, string $second, int|float $result): void {
    $sent = largeNumbersSend('openai', [new UserMessage('ONE'), largeNumbersCall($first), new UserMessage('TWO'), largeNumbersCall($second), largeNumbersResult($result, 'SEEN'), new UserMessage('GO')]);

    expect($sent['code'])->toBeNull()
        ->and(largeNumbersOutputs($sent['body']))->toBe(['SEEN']);
})->with([
    '1 and 2' => ['1', '2', 2],
    '1.5 and 2.5' => ['1.5', '2.5', 2.5],
    '2^53 and one more, as whole numbers' => ['9007199254740992', '9007199254740993', 9007199254740993],
    'two large floats' => ['5.5e20', '6.02e23', 6.02e23],
    'the same large number twice' => ['9007199254740993.0', '9007199254740993.0', 9007199254740992.0],
]);

it('sends an id used twice when each call has its own result', function (string $first, string $second, array $results): void {
    $sent = largeNumbersSend('openai', [
        new UserMessage('ONE'), largeNumbersCall($first), largeNumbersResult($results[0], 'FIRST'),
        new UserMessage('TWO'), largeNumbersCall($second), largeNumbersResult($results[1], 'SECOND'),
        new UserMessage('GO'),
    ]);

    expect($sent['code'])->toBeNull()
        ->and(largeNumbersOutputs($sent['body']))->toBe(['FIRST', 'SECOND']);
})->with([
    '1 and a large float' => ['1', '6.02e23', [1, 6.02e23]],
    'a large float and 1' => ['6.02e23', '1', [6.02e23, 1]],
    '2^53 and one more, with a point' => ['9007199254740992.0', '9007199254740993.0', [9007199254740992.0, 9007199254740992.0]],
    '2^54 with a point and as a whole number' => ['18014398509481984.0', '18014398509481984', [18014398509481984.0, 18014398509481984]],
]);

it('refuses it when the result can be that of the call before', function (string $first, string $second, int|float $result): void {
    $sent = largeNumbersSend('openai', [new UserMessage('ONE'), largeNumbersCall($first), new UserMessage('TWO'), largeNumbersCall($second), largeNumbersResult($result, 'SEEN'), new UserMessage('GO')]);

    expect($sent)->toBe(['code' => 'duplicate_tool_call_id', 'body' => []]);
})->with([
    '1 and 2' => ['1', '2', 1],
    '2^53 and one more, as whole numbers' => ['9007199254740992', '9007199254740993', 9007199254740992],
    '2^53 and one more, with a point' => ['9007199254740992.0', '9007199254740993.0', 9007199254740992.0],
    '2^54 with a point and as a whole number' => ['18014398509481984.0', '18014398509481984', 18014398509481984.0],
    '2^54 with a point and as a whole number, read back from storage' => ['18014398509481984.0', '18014398509481984', 18014398509481984],
    '2^54 as a whole number and with a point' => ['18014398509481984', '18014398509481984.0', 18014398509481984],
]);

it('keeps each result with its call by the id, whatever the numbers are', function (string $first, string $second, array $results): void {
    // The first result reads back from storage as 1 where the call has 1.0.
    $sent = largeNumbersSend('openai', [
        new UserMessage('ONE'),
        new AssistantMessage('', [new ToolCall('fc_1', 'look', '{"n":'.$first.'}', 'call_1'), new ToolCall('fc_2', 'look', '{"n":'.$second.'}', 'call_2')]),
        new ToolResultMessage([new ToolResult('fc_1', 'look', ['n' => $results[0]], 'FIRST', 'call_1'), new ToolResult('fc_2', 'look', ['n' => $results[1]], 'SECOND', 'call_2')]),
        new UserMessage('GO'),
    ]);

    expect($sent['code'])->toBeNull()
        ->and(array_column(array_filter($sent['body']['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id'))->toBe(['call_1' => 'FIRST', 'call_2' => 'SECOND']);
})->with([
    '1.0 and 2.0' => ['1.0', '2.0', [1, 2]],
    '2^53 and one more, with a point' => ['9007199254740992.0', '9007199254740993.0', [9007199254740992.0, 9007199254740992.0]],
    '2^54 with a point and as a whole number' => ['18014398509481984.0', '18014398509481984', [18014398509481984, 18014398509481984]],
]);

it('reads the results of one tool in the order of the calls where they are paired by name', function (array $ids, array $order): void {
    $sent = largeNumbersSend('gemini', [
        new UserMessage('ONE'),
        new AssistantMessage('', [new ToolCall($ids[0], 'look', '{"n":9007199254740992.0}'), new ToolCall($ids[1], 'look', '{"n":9007199254740993.0}')]),
        new ToolResultMessage([new ToolResult($ids[1], 'look', ['n' => 9007199254740992.0], 'SECOND'), new ToolResult($ids[0], 'look', ['n' => 9007199254740992.0], 'FIRST')]),
        new UserMessage('GO'),
    ]);
    $texts = array_map(fn (array $response): mixed => json_decode((string) $response['response']['content'], true), array_column(array_merge(...array_column($sent['body']['contents'], 'parts')), 'functionResponse'));

    expect($sent['code'])->toBeNull()
        ->and($texts)->toBe($order);
})->with([
    'the ids say which' => [['g1', 'g2'], ['FIRST', 'SECOND']],
    'without ids they stay as stored' => [['', ''], ['SECOND', 'FIRST']],
]);
