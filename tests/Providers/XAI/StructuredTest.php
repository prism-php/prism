<?php

declare(strict_types=1);

namespace Tests\Providers\XAI;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest;
use RuntimeException;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.xai.api_key', env('XAI_API_KEY', 'fake-key'));
});

it('returns structured output', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema(
        name: 'movie_review',
        description: 'A structured movie review',
        properties: [
            new StringSchema('title', 'The movie title'),
            new StringSchema('rating', 'Rating out of 5 stars'),
            new StringSchema('summary', 'Brief review summary'),
        ],
        requiredFields: ['title', 'rating', 'summary']
    );

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('Review the movie Inception')
        ->asStructured();

    expect($response->structured)
        ->toBeArray()
        ->and($response->structured)->toHaveKeys([
            'title',
            'rating',
            'summary',
        ])
        ->and($response->structured['title'])->toBeString()
        ->and($response->structured['rating'])->toBeString()
        ->and($response->structured['summary'])->toBeString()
        ->and($response->usage->toArray())->toBe([
            'prompt_tokens' => 42,
            'completion_tokens' => 215,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => 7,
            'thought_tokens' => 183,
        ]);

    // Verify the HTTP request
    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://api.x.ai/v1/chat/completions'
            && $body['model'] === 'grok-4'
            && isset($body['response_format'])
            && $body['response_format']['type'] === 'json_schema'
            && isset($body['response_format']['json_schema']);
    });
});

it('can generate structured output with system prompt', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('weather', 'The weather forecast'),
            new StringSchema('game_time', 'The tigers game time'),
            new BooleanSchema('coat_required', 'whether a coat is required'),
        ],
        ['weather', 'game_time', 'coat_required']
    );

    $response = Prism::structured()
        ->withSchema($schema)
        ->using(Provider::XAI, 'grok-4')
        ->withSystemPrompt('You are a helpful weather and sports assistant.')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();

    expect($response->structured)->toBeArray();

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://api.x.ai/v1/chat/completions'
            && count($body['messages']) === 2
            && $body['messages'][0]['role'] === 'system'
            && $body['messages'][1]['role'] === 'user';
    });
});

it('schema strict defaults to null', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('weather', 'The weather forecast'),
            new StringSchema('game_time', 'The tigers game time'),
            new BooleanSchema('coat_required', 'whether a coat is required'),
        ],
    );

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withSystemPrompt('The game time is 3pm and the weather is 80° and sunny')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();

    Http::assertSent(function (Request $request): true {
        $body = json_decode($request->body(), true);

        expect(array_keys(data_get($body, 'response_format.json_schema')))->not->toContain('strict');

        return true;
    });
});

it('uses meta to define strict mode', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-with-meta');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('weather', 'The weather forecast'),
            new StringSchema('game_time', 'The tigers game time'),
            new BooleanSchema('coat_required', 'whether a coat is required'),
        ],
        ['weather', 'game_time', 'coat_required']
    );

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->withProviderOptions([
            'schema' => ['strict' => true],
        ])
        ->asStructured();

    Http::assertSent(function (Request $request): true {
        $body = json_decode($request->body(), true);

        expect(data_get($body, 'response_format.json_schema.strict'))->toBeTrue();

        return true;
    });
});

it('handles content returned as object instead of string', function (): void {
    // Some OpenAI-compatible providers (e.g. Cloudflare Workers AI) return
    // content as a parsed object instead of a JSON string with no "parsed" field.
    Http::fake([
        'v1/chat/completions' => Http::response([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'created' => 1731710832,
            'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
            'choices' => [
                [
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant',
                        'content' => [
                            'title' => 'Inception',
                            'rating' => '4.5',
                            'summary' => 'A mind-bending masterpiece.',
                        ],
                        'refusal' => null,
                    ],
                    'finish_reason' => 'stop',
                ],
            ],
            'usage' => [
                'prompt_tokens' => 49,
                'completion_tokens' => 32,
                'total_tokens' => 81,
            ],
        ]),
    ]);

    $schema = new ObjectSchema(
        name: 'movie_review',
        description: 'A structured movie review',
        properties: [
            new StringSchema('title', 'The movie title'),
            new StringSchema('rating', 'Rating out of 5 stars'),
            new StringSchema('summary', 'Brief review summary'),
        ],
        requiredFields: ['title', 'rating', 'summary']
    );

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('Review the movie Inception')
        ->asStructured();

    expect($response->structured)
        ->toBeArray()
        ->and($response->structured)->toHaveKeys(['title', 'rating', 'summary'])
        ->and($response->structured['title'])->toBe('Inception')
        ->and($response->structured['rating'])->toBe('4.5')
        ->and($response->structured['summary'])->toBe('A mind-bending masterpiece.');
});

it('handles empty structured response gracefully', function (): void {
    Http::fake([
        'v1/chat/completions' => Http::response([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'created' => 1731710832,
            'model' => 'grok-4',
            'choices' => [
                [
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant',
                        'content' => '{}',
                        'parsed' => null,
                        'refusal' => null,
                    ],
                    'finish_reason' => 'stop',
                ],
            ],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 2,
                'total_tokens' => 12,
            ],
        ]),
    ]);

    $schema = new ObjectSchema('output', 'the output object', [
        new StringSchema('result', 'The result'),
    ]);

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('Test prompt')
        ->asStructured();

    expect($response->structured)
        ->toBeArray()
        ->and($response->structured)->toBeEmpty();
});

it('throws an exception when there is a refusal', function (): void {
    $this->expectException(PrismException::class);
    $this->expectExceptionMessage('XAI Refusal: Could not process your request');

    Http::fake([
        'v1/chat/completions' => Http::response([
            'choices' => [
                [
                    'message' => [
                        'refusal' => 'Could not process your request',
                        'content' => null,
                        'parsed' => null,
                    ],
                ],
            ],
        ]),
    ]);

    Http::preventStrayRequests();

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('weather', 'The weather forecast'),
            new StringSchema('game_time', 'The tigers game time'),
            new BooleanSchema('coat_required', 'whether a coat is required'),
        ],
        ['weather', 'game_time', 'coat_required']
    );

    Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();
});

it('handles max_tokens parameter correctly', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('answer', 'A simple answer'),
        ],
        ['answer']
    );

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withMaxTokens(1000)
        ->withPrompt('What is 2+2?')
        ->asStructured();

    // Verify the HTTP request
    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://api.x.ai/v1/chat/completions'
            && $body['max_tokens'] === 1000;
    });
});

it('uses default max_tokens when not specified', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('answer', 'A simple answer'),
        ],
        ['answer']
    );

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('What is 2+2?')
        ->asStructured();

    // Verify the HTTP request
    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://api.x.ai/v1/chat/completions'
            && $body['max_tokens'] === 2048;
    });
});

it('handles large max_tokens values', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema('output', 'the output object', [
        new StringSchema('answer', 'A simple answer'),
    ]);

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withMaxTokens(8192)
        ->withPrompt('What is 2+2?')
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['max_tokens'] === 8192;
    });
});

it('excludes null parameters from request', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'xai/structured-basic-response');

    $schema = new ObjectSchema('output', 'the output object', [
        new StringSchema('answer', 'A simple answer'),
    ]);

    $response = Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema($schema)
        ->withPrompt('What is 2+2?')
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        // Should not include temperature or top_p when not set
        expect($body)->not
            ->toHaveKey('temperature')
            ->and($body)->not->toHaveKey('top_p');

        return true;
    });
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function xaiStructuredCompletion(string $finishReason, array $message): array
{
    return [
        'id' => 'completion-1',
        'model' => 'grok-4',
        'choices' => [['index' => 0, 'finish_reason' => $finishReason, 'message' => ['role' => 'assistant', ...$message]]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    ];
}

/**
 * @return array<string, mixed>
 */
function xaiStructuredToolCall(string $finishReason): array
{
    return xaiStructuredCompletion($finishReason, ['content' => '', 'tool_calls' => [
        ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}']],
    ]]);
}

function xaiStructuredWithWeatherTool(?Closure $using = null): PendingRequest
{
    return Prism::structured()
        ->using(Provider::XAI, 'grok-4')
        ->withSchema(new ObjectSchema('weather', 'Weather', [new StringSchema('answer', 'The answer')], ['answer']))
        ->withTools([
            Tool::as('weather')
                ->for('Look up the weather')
                ->withStringParameter('city', 'The city')
                ->using($using ?? fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withPrompt('What is the weather in Detroit?');
}

it('calls tools and returns the structured output', function (): void {
    Http::fakeSequence()
        ->push(xaiStructuredToolCall('tool_calls'))
        ->push(xaiStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = xaiStructuredWithWeatherTool()->withMaxSteps(2)->asStructured();

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->data());

    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toHaveKeys(['tools', 'response_format'])
        ->and($requests[1])->toHaveKeys(['tools', 'response_format'])
        ->and(collect($requests[1]['messages'])->firstWhere('role', 'tool')['content'])->toBe('Sunny in Detroit')
        ->and($response->toolResults[0]->result)->toBe('Sunny in Detroit')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('does not run a tool call that was cut off while asking for structured output', function (): void {
    Http::fake(['*' => Http::response(xaiStructuredToolCall('length'))])->preventStrayRequests();

    $response = xaiStructuredWithWeatherTool()->withMaxSteps(2)->asStructured();

    Http::assertSentCount(1);
    expect($response->toolResults)->toBe([])
        ->and($response->finishReason)->toBe(FinishReason::Length);
});

it('forces a tool only on the first step of a structured output', function (): void {
    Http::fakeSequence()
        ->push(xaiStructuredToolCall('tool_calls'))
        ->push(xaiStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = xaiStructuredWithWeatherTool()->withToolChoice('weather')->withMaxSteps(2)->asStructured();

    expect(Http::recorded()[0][0]->data()['tool_choice'])->toBe(['type' => 'function', 'function' => ['name' => 'weather']])
        ->and(Http::recorded()[1][0]->data()['tool_choice'] ?? 'auto')->toBe('auto')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('sends the error of a failing tool to the model and still returns the structured output', function (): void {
    Http::fakeSequence()
        ->push(xaiStructuredToolCall('tool_calls'))
        ->push(xaiStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = xaiStructuredWithWeatherTool(fn (string $city): string => throw new RuntimeException('Station offline'))
        ->withMaxSteps(2)
        ->asStructured();

    expect(collect(Http::recorded()[1][0]->data()['messages'])->firstWhere('role', 'tool')['content'])->toContain('Station offline')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('runs the tool but returns no structured output when there is no step left for the answer', function (): void {
    Http::fake(['*' => Http::response(xaiStructuredToolCall('tool_calls'))])->preventStrayRequests();

    $response = xaiStructuredWithWeatherTool()->asStructured();

    Http::assertSentCount(1);
    expect($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->toolResults[0]->result)->toBe('Sunny in Detroit')
        ->and($response->structured)->toBe([]);
});
