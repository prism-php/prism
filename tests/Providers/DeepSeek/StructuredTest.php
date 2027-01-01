<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Tests\Fixtures\FixtureResponse;

it('returns structured output', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'deepseek/structured');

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
        ->using(Provider::DeepSeek, 'deepseek-chat')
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
    expect($response->meta->id)->toBe('1920de37-0bb1-4cf8-9c4e-d73ad8d73d6a');
    expect($response->meta->model)->toBe('deepseek-chat');
    expect($response->usage->promptTokens)->toBe(59);
    expect($response->usage->cacheReadInputTokens)->toBe(128);
    expect($response->usage->completionTokens)->toBe(26);
    expect($response->usage->thoughtTokens)->toBeNull();
});

it('forwards deepseek provider options in structured requests without overriding the response format', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'deepseek/structured');

    Prism::structured()
        ->using(Provider::DeepSeek, 'deepseek-chat')
        ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('weather', 'The weather forecast')], ['weather']))
        ->withPrompt('What is the weather?')
        ->withProviderOptions([
            'thinking' => ['type' => 'disabled'],
            'response_format' => ['type' => 'text'],
        ])
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        expect($request->data()['thinking'])->toBe(['type' => 'disabled']);
        expect($request->data()['response_format'])->toBe(['type' => 'json_object']);

        return true;
    });
});

it('sends the max tokens as max_tokens, the parameter DeepSeek reads', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'deepseek/structured');

    Prism::structured()
        ->using(Provider::DeepSeek, 'deepseek-chat')
        ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('weather', 'The weather forecast')], ['weather']))
        ->withPrompt('What is the weather?')
        ->withMaxTokens(100)
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        expect($request->data()['max_tokens'])->toBe(100);
        expect($request->data())->not->toHaveKey('max_completion_tokens');

        return true;
    });
});

it('keeps a max_tokens set through provider options when withMaxTokens is not used', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'deepseek/structured');

    Prism::structured()
        ->using(Provider::DeepSeek, 'deepseek-chat')
        ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('weather', 'The weather forecast')], ['weather']))
        ->withPrompt('What is the weather?')
        ->withProviderOptions(['max_tokens' => 200])
        ->asStructured();

    Http::assertSent(fn (Request $request): bool => $request->data()['max_tokens'] === 200);
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function deepseekStructuredCompletion(string $finishReason, array $message): array
{
    return [
        'id' => 'completion-1',
        'model' => 'deepseek-chat',
        'choices' => [['index' => 0, 'finish_reason' => $finishReason, 'message' => ['role' => 'assistant', ...$message]]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    ];
}

/**
 * @return array<string, mixed>
 */
function deepseekStructuredToolCall(string $finishReason): array
{
    return deepseekStructuredCompletion($finishReason, ['content' => '', 'tool_calls' => [
        ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}']],
    ]]);
}

function deepseekStructuredWithWeatherTool(?Closure $using = null): PendingRequest
{
    return Prism::structured()
        ->using(Provider::DeepSeek, 'deepseek-chat')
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
        ->push(deepseekStructuredToolCall('tool_calls'))
        ->push(deepseekStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = deepseekStructuredWithWeatherTool()->withMaxSteps(2)->asStructured();

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->data());

    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toHaveKeys(['tools', 'response_format'])
        ->and($requests[1])->toHaveKeys(['tools', 'response_format'])
        ->and(collect($requests[1]['messages'])->firstWhere('role', 'tool')['content'])->toBe('Sunny in Detroit')
        ->and($response->toolResults[0]->result)->toBe('Sunny in Detroit')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('does not run a tool call that was cut off while asking for structured output', function (): void {
    Http::fake(['*' => Http::response(deepseekStructuredToolCall('length'))])->preventStrayRequests();

    $response = deepseekStructuredWithWeatherTool()->withMaxSteps(2)->asStructured();

    Http::assertSentCount(1);
    expect($response->toolResults)->toBe([])
        ->and($response->finishReason)->toBe(FinishReason::Length);
});

it('sends the schema instruction once across the steps of a structured output', function (): void {
    Http::fakeSequence()
        ->push(deepseekStructuredToolCall('tool_calls'))
        ->push(deepseekStructuredToolCall('tool_calls'))
        ->push(deepseekStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    deepseekStructuredWithWeatherTool()->withMaxSteps(3)->asStructured();

    expect(collect(Http::recorded()[2][0]->data()['messages'])->where('role', 'system'))->toHaveCount(1);
});

it('forces a tool only on the first step of a structured output', function (): void {
    Http::fakeSequence()
        ->push(deepseekStructuredToolCall('tool_calls'))
        ->push(deepseekStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = deepseekStructuredWithWeatherTool()->withToolChoice('weather')->withMaxSteps(2)->asStructured();

    expect(Http::recorded()[0][0]->data()['tool_choice'])->toBe(['type' => 'function', 'function' => ['name' => 'weather']])
        ->and(Http::recorded()[1][0]->data()['tool_choice'] ?? 'auto')->toBe('auto')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('sends the error of a failing tool to the model and still returns the structured output', function (): void {
    Http::fakeSequence()
        ->push(deepseekStructuredToolCall('tool_calls'))
        ->push(deepseekStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = deepseekStructuredWithWeatherTool(fn (string $city): string => throw new RuntimeException('Station offline'))
        ->withMaxSteps(2)
        ->asStructured();

    expect(collect(Http::recorded()[1][0]->data()['messages'])->firstWhere('role', 'tool')['content'])->toContain('Station offline')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('runs the tool but returns no structured output when there is no step left for the answer', function (): void {
    Http::fake(['*' => Http::response(deepseekStructuredToolCall('tool_calls'))])->preventStrayRequests();

    $response = deepseekStructuredWithWeatherTool()->asStructured();

    Http::assertSentCount(1);
    expect($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->toolResults[0]->result)->toBe('Sunny in Detroit')
        ->and($response->structured)->toBe([]);
});
