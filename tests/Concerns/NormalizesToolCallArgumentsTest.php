<?php

declare(strict_types=1);

namespace Tests\Concerns;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\TextDeltaEvent;

function chatCompletionResponse(array $message, string $finishReason, bool $stream): PromiseInterface
{
    $body = [
        'id' => 'chat_1',
        'object' => 'chat.completion',
        'created' => 1,
        'model' => 'test-model',
        'choices' => [['index' => 0, $stream ? 'delta' : 'message' => $message, 'finish_reason' => $finishReason]],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
    ];

    return Http::response($stream ? 'data: '.json_encode($body)."\n\ndata: [DONE]\n\n" : $body);
}

function openAIResponse(array $output, bool $stream): PromiseInterface
{
    $response = ['id' => 'resp_1', 'model' => 'gpt-4o', 'status' => 'completed', 'output' => [$output], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

    if (! $stream) {
        return Http::response($response);
    }

    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-4o']],
        ...$output['type'] === 'function_call' ? [
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$output, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => $output['id'], 'arguments' => $output['arguments'] ?? ''],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $output],
        ] : [
            ['type' => 'response.output_text.delta', 'output_index' => 0, 'delta' => 'Sunny'],
        ],
        ['type' => 'response.completed', 'response' => $response],
    ];

    return Http::response(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)));
}

/**
 * Runs a tool call with these raw arguments and returns the final text.
 */
function runToolCallWithArguments(string $provider, bool $stream, mixed $arguments): string
{
    config()->set("prism.providers.{$provider}.api_key", 'test-key');

    $function = Arr::whereNotNull(['name' => 'weather', 'arguments' => $arguments]);

    Http::fake(['*' => Http::sequence($provider === 'openai' ? [
        openAIResponse(['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', ...$function], $stream),
        openAIResponse(['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Sunny', 'annotations' => []]]], $stream),
    ] : [
        chatCompletionResponse(['role' => 'assistant', 'content' => '', 'tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => $function]]], 'tool_calls', $stream),
        chatCompletionResponse(['role' => 'assistant', 'content' => 'Sunny'], 'stop', $stream),
    ])]);

    $request = Prism::text()
        ->using($provider, 'test-model')
        ->withTools([
            Tool::as('weather')
                ->for('Get the weather')
                ->withStringParameter('city', 'The city')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withMaxSteps(2)
        ->withPrompt('What is the weather?');

    if (! $stream) {
        return $request->asText()->text;
    }

    return collect(iterator_to_array($request->asStream(), false))
        ->whereInstanceOf(TextDeltaEvent::class)
        ->map(fn (TextDeltaEvent $event): string => $event->delta)
        ->implode('');
}

it('lets the model retry after missing or invalid tool call arguments', function (string $provider, bool $stream, mixed $arguments): void {
    expect(runToolCallWithArguments($provider, $stream, $arguments))->toBe('Sunny');

    Http::assertSentCount(2);

    expect(Http::recorded()[1][0]->body())
        ->toContain('Parameter validation error')
        ->not->toContain('Sunny in');
})->with(['openai', 'deepseek', 'groq', 'mistral', 'openrouter', 'xai', 'z'])
    ->with(['text' => false, 'stream' => true])
    ->with([
        'truncated JSON' => '{"city": "Paris"',
        'a JSON number' => '1',
        'a JSON null' => 'null',
        'no arguments' => null,
    ]);

it('calls a tool without parameters when Gemini or Ollama leave out its arguments', function (string $provider, array $toolCall, array $answer): void {
    config()->set("prism.providers.{$provider}.api_key", 'test-key');

    Http::fake(['*' => Http::sequence([Http::response($toolCall), Http::response($answer)])]);

    $response = Prism::text()
        ->using($provider, 'test-model')
        ->withTools([Tool::as('ping')->for('Ping the server')->using(fn (): string => 'pong')])
        ->withMaxSteps(2)
        ->withPrompt('Is the server up?')
        ->asText();

    expect($response->text)->toBe('Yes')
        ->and($response->steps[0]->toolResults[0]->result)->toBe('pong');
})->with([
    'gemini' => [
        'gemini',
        ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'ping']]]], 'finishReason' => 'STOP']]],
        ['candidates' => [['content' => ['parts' => [['text' => 'Yes']]], 'finishReason' => 'STOP']]],
    ],
    'ollama' => [
        'ollama',
        ['model' => 'test-model', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'ping']]]], 'done' => true, 'done_reason' => 'stop'],
        ['model' => 'test-model', 'message' => ['role' => 'assistant', 'content' => 'Yes'], 'done' => true, 'done_reason' => 'stop'],
    ],
]);
