<?php

declare(strict_types=1);

namespace Tests\Providers\Ollama;

use Closure;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest;
use RuntimeException;
use Tests\Fixtures\FixtureResponse;

it('returns structured output', function (): void {
    FixtureResponse::fakeResponseSequence('api/chat', 'ollama/structured');

    $profile = file_get_contents('tests/Fixtures/profile.md');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('name', 'The users name'),
            new ArraySchema('hobbies', 'a list of the users hobbies',
                new StringSchema('name', 'the name of the hobby'),
            ),
            new ArraySchema('open_source', 'The users open source contributions',
                new StringSchema('name', 'the name of the project'),
            ),
        ],
        ['name', 'hobbies', 'open_source']
    );

    $response = Prism::structured()
        ->withSchema($schema)
        ->using(Provider::Ollama, 'deepseek-r1:14b-qwen-distill-q8_0')
        ->withSystemPrompt('Extract the name, hobbies, and open source projects from the users profile')
        ->withPrompt($profile)
        ->withClientOptions(['timeout' => 10000])
        ->asStructured();

    expect($response->structured)->toBeArray();
    expect($response->structured)->toHaveKeys([
        'name',
        'hobbies',
        'open_source',
    ]);
    expect($response->structured['name'])->toBeString();
    expect($response->structured['hobbies'])->toBeArray();
    expect($response->structured['open_source'])->toBeArray();

});

it('maps prompt_eval_cached_count on structured responses', function (): void {
    Http::fake(['*' => Http::response([
        'model' => 'qwen3:14b',
        'created_at' => '2026-10-15T17:58:57.192416Z',
        'message' => ['role' => 'assistant', 'content' => '{"answer":"Hi"}'],
        'done_reason' => 'stop',
        'done' => true,
        'prompt_eval_count' => 40,
        'prompt_eval_cached_count' => 32,
        'eval_count' => 9,
    ])])->preventStrayRequests();

    $response = Prism::structured()
        ->using('ollama', 'qwen3:14b')
        ->withSchema(new ObjectSchema('output', 'the output', [new StringSchema('answer', 'The answer')], ['answer']))
        ->withPrompt('Hi')
        ->asStructured();

    expect($response->usage->promptTokens)->toBe(8)
        ->and($response->usage->cacheReadInputTokens)->toBe(32)
        ->and($response->usage->completionTokens)->toBe(9);
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function ollamaStructuredCompletion(string $finishReason, array $message): array
{
    return [
        'model' => 'qwen3',
        'message' => ['role' => 'assistant', ...$message],
        'done' => true,
        'done_reason' => $finishReason,
        'prompt_eval_count' => 10,
        'eval_count' => 5,
    ];
}

/**
 * @return array<string, mixed>
 */
function ollamaStructuredToolCall(string $finishReason): array
{
    return ollamaStructuredCompletion($finishReason, ['content' => '', 'tool_calls' => [
        ['function' => ['name' => 'weather', 'arguments' => ['city' => 'Detroit']]],
    ]]);
}

function ollamaStructuredWithWeatherTool(?Closure $using = null): PendingRequest
{
    return Prism::structured()
        ->using(Provider::Ollama, 'qwen3')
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
        ->push(ollamaStructuredToolCall('stop'))
        ->push(ollamaStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = ollamaStructuredWithWeatherTool()->withMaxSteps(1)->asStructured();

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->data());

    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toHaveKey('tools')->not->toHaveKey('format')
        ->and($requests[1])->toHaveKey('format')->not->toHaveKey('tools')
        ->and(collect($requests[1]['messages'])->firstWhere('role', 'tool')['content'])->toBe('Sunny in Detroit')
        ->and($response->steps[0]->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('replaces free text after a tool call with the structured output and counts the tokens of both', function (): void {
    Http::fakeSequence()
        ->push(ollamaStructuredToolCall('stop'))
        ->push(ollamaStructuredCompletion('stop', ['content' => 'It looks sunny.']))
        ->push(ollamaStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = ollamaStructuredWithWeatherTool()->withMaxSteps(3)->asStructured();

    Http::assertSentCount(3);
    expect($response->structured)->toBe(['answer' => 'Sunny'])
        ->and($response->text)->toBe('{"answer":"Sunny"}')
        ->and($response->usage->promptTokens)->toBe(30)
        ->and($response->usage->completionTokens)->toBe(15);
});

it('sends the error of a failing tool to the model and still returns the structured output', function (): void {
    Http::fakeSequence()
        ->push(ollamaStructuredToolCall('stop'))
        ->push(ollamaStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}']));

    $response = ollamaStructuredWithWeatherTool(fn (string $city): string => throw new RuntimeException('Station offline'))
        ->withMaxSteps(1)
        ->asStructured();

    expect(collect(Http::recorded()[1][0]->data()['messages'])->firstWhere('role', 'tool')['content'])->toContain('Station offline')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});
