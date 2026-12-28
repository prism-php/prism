<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// On Responses a function_call_output answers the function_call sent under
// the same call_id. One whose call_id equals that of no function_call of the
// request answers nothing: it is refused before an approved call runs, and
// sent as it is stored where nothing runs. A call and a
// result that both have no call_id are sent under the call's own id.

function responsesPairSend(string $path, array $messages): ?Throwable
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    try {
        if ($path === 'text') {
            Prism::text()->using('openai', 'm')->withMessages($messages)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using('openai', 'm')
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->asStructured();
        } else {
            iterator_count(Prism::text()->using('openai', 'm')->withMessages($messages)->asStream());
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** @return array<string, mixed> */
function responsesStoredCall(string $id, string $callId): array
{
    return ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'name' => 'weather', 'arguments' => '{"city":"Paris"}', 'status' => 'completed'];
}

/** @return list<string> the call_ids the outputs of the one request went out under */
function responsesPairOutputs(): array
{
    Http::assertSentCount(1);
    $input = json_decode((string) Http::recorded()[0][0]->body(), true)['input'];

    return array_column(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'call_id');
}

it('refuses an output that answers no function_call sent, sending nothing', function (string $path, string $shape, string $code): void {
    $messages = match ($shape) {
        'a call and its output with an empty call_id' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], '')]),
            new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', '')]),
        ],
    };

    $error = responsesPairSend($path, $messages);

    Http::assertNothingSent();
    expect($error)->toBeInstanceOf(PrismException::class)
        ->and(method_exists($error, 'code') ? $error->code() : null)->toBe($code);
})->with(['text', 'stream', 'structured'])->with([
    ['a call and its output with an empty call_id', 'invalid_tool_call_id'],
]);

// Nothing runs here, so the conversation goes out as it is stored.
it('sends an output that answers no function_call sent under the call_id it has', function (string $path, ?string $callId, string $resultId): void {
    responsesPairSend($path, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $callId)]),
        new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', $resultId)]),
    ]);

    expect(responsesPairOutputs())->toBe([$resultId]);
})->with(['text', 'stream', 'structured'])->with([
    'an output under a call_id never sent' => ['call_1', 'call_2'],
    'a call with no call_id answered under one' => [null, 'call_1'],
]);

it('sends both outputs that are stored for one call', function (string $path): void {
    responsesPairSend($path, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')]),
        new ToolResultMessage([
            new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', 'call_1'),
            new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'rain', 'call_1'),
        ]),
    ]);

    expect(responsesPairOutputs())->toBe(['call_1', 'call_1']);
})->with(['text', 'stream', 'structured']);

it('sends an output under the call_id of a function_call it answers', function (string $path, string $shape): void {
    $messages = match ($shape) {
        'held call' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')]),
            new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', 'call_1')]),
        ],
        'stored call' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')], ['output_items' => [responsesStoredCall('fc_1', 'call_1')]]),
            new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', 'call_1')]),
        ],
        'a call and its output with no call_id' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'])]),
            new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny')]),
        ],
        'a call with no call_id, stored under one' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('call_1', 'weather', ['city' => 'Paris'])], ['output_items' => [responsesStoredCall('fc_1', 'call_1')]]),
            new ToolResultMessage([new ToolResult('call_1', 'weather', ['city' => 'Paris'], 'sunny')]),
        ],
        'two calls over two turns' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1'), new ToolCall('fc_2', 'weather', ['city' => 'Rome'], 'call_2')]),
            new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', 'call_1'), new ToolResult('fc_2', 'weather', ['city' => 'Rome'], 'rain', 'call_2')]),
            new UserMessage('and Oslo'),
            new AssistantMessage('', [new ToolCall('fc_3', 'weather', ['city' => 'Oslo'], 'call_3')]),
            new ToolResultMessage([new ToolResult('fc_3', 'weather', ['city' => 'Oslo'], 'snow', 'call_3')]),
        ],
    };

    responsesPairSend($path, $messages);

    Http::assertSentCount(1);
    $input = json_decode((string) Http::recorded()[0][0]->body(), true)['input'];
    $calls = array_column(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call'), 'call_id');
    expect($calls)->toBe(match ($shape) {
        'a call and its output with no call_id' => ['fc_1'],
        'two calls over two turns' => ['call_1', 'call_2', 'call_3'],
        default => ['call_1'],
    });
    $outputs = array_column(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'call_id');
    expect($outputs)->not->toBe([])
        ->and(array_values(array_diff($outputs, $calls)))->toBe([]);
})->with(['text', 'stream', 'structured'])->with(['held call', 'stored call', 'a call and its output with no call_id', 'a call with no call_id, stored under one', 'two calls over two turns']);
