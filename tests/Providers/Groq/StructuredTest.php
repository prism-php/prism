<?php

declare(strict_types=1);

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
    FixtureResponse::fakeResponseSequence('chat/completions', 'groq/structured');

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
        ->using(Provider::Groq, 'llama-3.3-70b-versatile')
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
    expect($response->structured['game_time'])->toBeString()->toBe('3pm');
    expect($response->structured['weather'])->toBeString()->toBe('75º');
    expect($response->structured['coat_required'])->toBeBool()->toBeFalse();

    // Assert metadata
    expect($response->meta->id)->toBe('chatcmpl-259cad75-8b85-4980-a0db-5f64b91b1fc5');
    expect($response->meta->model)->toBe('llama-3.3-70b-versatile');
    expect($response->usage->promptTokens)->toBe(172);
    expect($response->usage->completionTokens)->toBe(26);
});

it('maps cached input and reasoning on structured responses', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'chatcmpl-usage',
        'object' => 'chat.completion',
        'model' => 'openai/gpt-oss-120b',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '{"code":"8573"}'], 'finish_reason' => 'stop']],
        'usage' => [
            'prompt_tokens' => 4641,
            'completion_tokens' => 70,
            'total_tokens' => 4711,
            'prompt_tokens_details' => ['cached_tokens' => 4608],
            'completion_tokens_details' => ['reasoning_tokens' => 59],
        ],
    ])])->preventStrayRequests();

    $response = Prism::structured()
        ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('code', 'The code')], ['code']))
        ->using(Provider::Groq, 'openai/gpt-oss-120b')
        ->withPrompt('What is the code of Fact 17?')
        ->asStructured();

    expect($response->usage->toArray())->toBe([
        'prompt_tokens' => 33,
        'completion_tokens' => 70,
        'cache_write_input_tokens' => null,
        'cache_read_input_tokens' => 4608,
        'thought_tokens' => 59,
    ]);
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function groqStructuredCompletion(string $finishReason, array $message): array
{
    return [
        'id' => 'completion-1',
        'model' => 'openai/gpt-oss-20b',
        'choices' => [['index' => 0, 'finish_reason' => $finishReason, 'message' => ['role' => 'assistant', ...$message]]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    ];
}

/**
 * @return array<string, mixed>
 */
function groqStructuredToolCall(string $finishReason): array
{
    return groqStructuredCompletion($finishReason, ['content' => '', 'tool_calls' => [
        ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}']],
    ]]);
}

function groqStructuredWithWeatherTool(?Closure $using = null): PendingRequest
{
    return Prism::structured()
        ->using(Provider::Groq, 'openai/gpt-oss-20b')
        ->withSchema(new ObjectSchema('weather', 'Weather', [new StringSchema('answer', 'The answer')], ['answer']))
        ->withTools([
            Tool::as('weather')
                ->for('Look up the weather')
                ->withStringParameter('city', 'The city')
                ->using($using ?? fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withPrompt('What is the weather in Detroit?');
}

it('calls tools first and takes the structured output from a request without them', function (): void {
    Http::fakeSequence()
        ->push(groqStructuredToolCall('tool_calls'))
        ->push(groqStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = groqStructuredWithWeatherTool()->withMaxSteps(1)->asStructured();

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->data());

    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toHaveKey('tools')->not->toHaveKey('response_format')
        ->and($requests[1])->toHaveKey('response_format')->not->toHaveKey('tools')
        ->and(collect($requests[1]['messages'])->firstWhere('role', 'tool')['content'])->toBe('Sunny in Detroit')
        ->and($response->steps[0]->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('replaces free text after a tool call with the structured output and counts the tokens of both', function (): void {
    Http::fakeSequence()
        ->push(groqStructuredToolCall('tool_calls'))
        ->push(groqStructuredCompletion('stop', ['content' => 'It looks sunny.']))
        ->push(groqStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = groqStructuredWithWeatherTool()->withMaxSteps(3)->asStructured();

    Http::assertSentCount(3);
    expect($response->structured)->toBe(['answer' => 'Sunny'])
        ->and($response->text)->toBe('{"answer":"Sunny"}')
        ->and($response->usage->promptTokens)->toBe(30)
        ->and($response->usage->completionTokens)->toBe(15);
});

it('forces a tool only on the first step of a structured output', function (): void {
    Http::fakeSequence()
        ->push(groqStructuredToolCall('tool_calls'))
        ->push(groqStructuredCompletion('stop', ['content' => 'It looks sunny.']))
        ->push(groqStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = groqStructuredWithWeatherTool()->withToolChoice('weather')->withMaxSteps(3)->asStructured();

    expect(Http::recorded()[0][0]->data()['tool_choice'])->toBe(['type' => 'function', 'function' => ['name' => 'weather']])
        ->and(Http::recorded()[1][0]->data()['tool_choice'] ?? 'auto')->toBe('auto')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('sends the error of a failing tool to the model and still returns the structured output', function (): void {
    Http::fakeSequence()
        ->push(groqStructuredToolCall('tool_calls'))
        ->push(groqStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = groqStructuredWithWeatherTool(fn (string $city): string => throw new RuntimeException('Station offline'))
        ->withMaxSteps(1)
        ->asStructured();

    expect(collect(Http::recorded()[1][0]->data()['messages'])->firstWhere('role', 'tool')['content'])->toContain('Station offline')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});
