<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Response as StructuredResponse;
use Tests\Fixtures\FixtureResponse;

it('returns structured output', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'openrouter/structured');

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
        ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
        ->withSystemPrompt('The tigers game is at 3pm in Detroit, the temperature is expected to be 75º')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();

    // Assert response type
    expect($response)->toBeInstanceOf(StructuredResponse::class);

    // Assert structured data
    expect($response->structured)->toBeArray();
    expect($response->structured)->toHaveKeys([
        'weather',
        'game_time',
        'coat_required',
    ]);
    expect($response->structured['weather'])->toBeString()->toBe('75º');
    expect($response->structured['game_time'])->toBeString()->toBe('3pm');
    expect($response->structured['coat_required'])->toBeBool()->toBeFalse();

    // Assert metadata
    expect($response->meta->id)->toBe('gen-structured-1');
    expect($response->meta->model)->toBe('openai/gpt-4-turbo');
    expect($response->usage->promptTokens)->toBe(187);
    expect($response->usage->completionTokens)->toBe(26);
});

it('handles missing usage data in response', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'openrouter/structured-missing-usage');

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
        ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
        ->withSystemPrompt('The tigers game is at 3pm in Detroit, the temperature is expected to be 75º')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();

    expect($response)->toBeInstanceOf(StructuredResponse::class);
    expect($response->structured)->toBeArray();
    expect($response->usage->promptTokens)->toBe(0);
    expect($response->usage->completionTokens)->toBe(0);
});

it('handles responses with missing id and model fields', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'openrouter/structured-with-missing-meta');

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
        ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
        ->withPrompt('What time is the tigers game today?')
        ->asStructured();

    expect($response)->toBeInstanceOf(StructuredResponse::class);
    expect($response->meta->id)->toBe('');
    expect($response->meta->model)->toBe('openai/gpt-4-turbo');
    expect($response->structured['weather'])->toBe('75º');
});

it('forwards provider options for structured requests', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'openrouter/structured');

    $schema = new ObjectSchema(
        'summary',
        'Structured summary response',
        [
            new StringSchema('bullet', 'Key takeaway'),
        ],
        ['bullet']
    );

    Prism::structured()
        ->withSchema($schema)
        ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
        ->withPrompt('Summarize the update.')
        ->withProviderOptions([
            'stop' => ['END_STRUCTURED'],
            'seed' => 21,
            'models' => ['openai/gpt-4-turbo'],
            'route' => 'fallback',
            'transforms' => ['markdown'],
            'prediction' => [
                'type' => 'content',
                'content' => '{"bullet": ',
            ],
            'user' => 'structured-user-21',
            'verbosity' => 'medium',
        ])
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        $payload = $request->data();

        return $payload['stop'] === ['END_STRUCTURED']
            && $payload['seed'] === 21
            && $payload['models'] === ['openai/gpt-4-turbo']
            && $payload['route'] === 'fallback'
            && $payload['transforms'] === ['markdown']
            && $payload['prediction'] === [
                'type' => 'content',
                'content' => '{"bullet": ',
            ]
            && $payload['user'] === 'structured-user-21'
            && $payload['verbosity'] === 'medium';
    });
});

it('throws enriched exception when content is empty', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'openrouter/structured-empty-content');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('data', 'Some data'),
        ],
        ['data']
    );

    expect(fn () => Prism::structured()
        ->withSchema($schema)
        ->using(Provider::OpenRouter, 'anthropic/claude-3.5-sonnet')
        ->withPrompt('Give me some data')
        ->asStructured()
    )->toThrow(PrismStructuredDecodingException::class);
});

it('throws the error OpenRouter sends in the body of a 200 response', function (array $error, string $message): void {
    Http::fake([
        'v1/chat/completions' => Http::response(['id' => 'gen-abc123', 'error' => $error]),
    ])->preventStrayRequests();

    $schema = new ObjectSchema('output', 'the output object', [new StringSchema('data', 'Some data')], ['data']);

    expect(fn () => Prism::structured()
        ->withSchema($schema)
        ->using(Provider::OpenRouter, 'openai/gpt-4o')
        ->withPrompt('Give me some data')
        ->asStructured()
    )->toThrow(PrismException::class, $message);
})->with([
    'an error of OpenRouter' => [
        ['code' => 429, 'message' => 'Rate limit exceeded', 'metadata' => ['error_type' => 'rate_limit_exceeded']],
        'OpenRouter Error [429]: Rate limit exceeded',
    ],
    'an error of the provider' => [
        ['code' => 502, 'message' => 'Provider returned error', 'metadata' => ['provider_name' => 'Azure', 'raw' => '{"error":{"message":"The server had an error"}}']],
        'OpenRouter Provider Error (Azure): The server had an error',
    ],
]);

it('includes raw response context in decoding exception', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'openrouter/structured-empty-content');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('data', 'Some data'),
        ],
        ['data']
    );

    try {
        Prism::structured()
            ->withSchema($schema)
            ->using(Provider::OpenRouter, 'anthropic/claude-3.5-sonnet')
            ->withPrompt('Give me some data')
            ->asStructured();

        $this->fail('Expected PrismStructuredDecodingException to be thrown');
    } catch (PrismStructuredDecodingException $e) {
        expect($e->getMessage())
            ->toContain('Structured object could not be decoded')
            ->toContain('Model: anthropic/claude-3.5-sonnet')
            ->toContain('Finish reason: stop')
            ->toContain('Raw choices:')
            ->toContain('"content": null');
    }
});

it('reports the final response when decoding fails after a tool step', function (): void {
    Http::fake([
        'v1/chat/completions' => Http::sequence()
            ->push([
                'id' => 'gen-tool-step',
                'model' => 'openai/tool-step-model',
                'choices' => [[
                    'finish_reason' => 'tool_calls',
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Let me look that up.',
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}'],
                        ]],
                    ],
                ]],
            ])
            ->push([
                'id' => 'gen-final-step',
                'model' => 'openai/final-step-model',
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['role' => 'assistant', 'content' => 'It is sunny.'],
                ]],
            ]),
    ])->preventStrayRequests();

    $weather = Tool::as('weather')
        ->for('Get the weather of a city')
        ->withStringParameter('city', 'The city')
        ->using(fn (string $city): string => "{$city}: sunny");

    try {
        Prism::structured()
            ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('data', 'Some data')], ['data']))
            ->using(Provider::OpenRouter, 'openai/gpt-4o')
            ->withTools([$weather])
            ->withMaxSteps(2)
            ->withPrompt('What is the weather in Detroit?')
            ->asStructured();

        $this->fail('Expected PrismStructuredDecodingException to be thrown');
    } catch (PrismStructuredDecodingException $e) {
        expect($e->getMessage())
            ->toContain('Received: It is sunny.')
            ->toContain('Model: openai/final-step-model')
            ->toContain('Finish reason: stop')
            ->toContain('"content": "It is sunny."')
            ->not->toContain('call_1');
    }
});

it('normalizes cached input and reasoning in structured usage', function (): void {
    Http::fake([
        '*' => Http::response([
            'id' => 'gen-structured-usage',
            'model' => 'openai/gpt-5',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => '{"bullet":"Ship it"}'],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 10339,
                'completion_tokens' => 60,
                'total_tokens' => 10399,
                'prompt_tokens_details' => ['cached_tokens' => 10318, 'cache_write_tokens' => 0],
                'completion_tokens_details' => ['reasoning_tokens' => 40],
            ],
        ]),
    ])->preventStrayRequests();

    $response = Prism::structured()
        ->withSchema(new ObjectSchema('summary', 'Structured summary', [new StringSchema('bullet', 'Key takeaway')], ['bullet']))
        ->using(Provider::OpenRouter, 'openai/gpt-5')
        ->withPrompt('Summarize the update.')
        ->asStructured();

    expect($response->structured)->toBe(['bullet' => 'Ship it'])
        ->and($response->usage->promptTokens)->toBe(21)
        ->and($response->usage->cacheReadInputTokens)->toBe(10318)
        ->and($response->usage->cacheWriteInputTokens)->toBe(0)
        ->and($response->usage->completionTokens)->toBe(60)
        ->and($response->usage->thoughtTokens)->toBe(40);
});

it('sends one request when the answer reports tool calls but has none', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'answer-1',
        'model' => 'openai/gpt-4o',
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2],
        'choices' => [['message' => ['role' => 'assistant', 'content' => '{"forecast":"Sunny."}'], 'finish_reason' => 'tool_calls']],
    ])])->preventStrayRequests();

    $response = Prism::structured()
        ->withSchema(new ObjectSchema('weather', 'The weather', [new StringSchema('forecast', 'The forecast')], ['forecast']))
        ->using(Provider::OpenRouter, 'openai/gpt-4o')
        ->withMaxSteps(3)
        ->withPrompt('What is the weather?')
        ->asStructured();

    Http::assertSentCount(1);
    expect($response->text)->toBe('{"forecast":"Sunny."}');
});
