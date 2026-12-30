<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Tests\Fixtures\FixtureResponse;

it('returns structured output', function (): void {
    FixtureResponse::fakeResponseSequence('chat/completions', 'mistral/structured');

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
        ->using(Provider::Mistral, 'mistral-large-latest')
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
    expect($response->meta->id)->toBe('b63d8ed37d7246c7966aa838da6ed683');
    expect($response->meta->model)->toBe('mistral-large-latest');
    expect($response->usage->promptTokens)->toBe(45);
    expect($response->usage->completionTokens)->toBe(34);
});

it('returns structured output from a reasoning model whose content is an array of parts', function (): void {
    FixtureResponse::fakeResponseSequence('chat/completions', 'mistral/structured-with-reasoning-model');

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
        ->using(Provider::Mistral, 'mistral-large-4')
        ->withSystemPrompt('The tigers game is at 3pm in Detroit, the temperature is expected to be 75º')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();

    expect($response->structured)->toBe([
        'weather' => '75º',
        'game_time' => '3pm',
        'coat_required' => false,
    ]);
    expect($response->text)->toBe("{\n  \"weather\": \"75º\",\n  \"game_time\": \"3pm\",\n  \"coat_required\": false\n}");
    expect($response->meta->model)->toBe('mistral-large-4');
});

it('forwards reasoning_effort provider option for structured requests', function (): void {
    FixtureResponse::fakeResponseSequence('chat/completions', 'mistral/structured');

    $schema = new ObjectSchema(
        'output',
        'the output object',
        [
            new StringSchema('weather', 'The weather forecast'),
        ],
        ['weather']
    );

    Prism::structured()
        ->withSchema($schema)
        ->using(Provider::Mistral, 'mistral-large-latest')
        ->withPrompt('What is the weather?')
        ->withProviderOptions([
            'reasoning_effort' => 'high',
        ])
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        $payload = $request->data();

        return isset($payload['reasoning_effort'])
            && $payload['reasoning_effort'] === 'high';
    });
});

it('maps cached input and reasoning on structured responses', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'structured-usage',
        'object' => 'chat.completion',
        'model' => 'mistral-small-latest',
        'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{"code":"8573"}']]],
        'usage' => [
            'prompt_tokens' => 12777,
            'total_tokens' => 12871,
            'completion_tokens' => 94,
            'prompt_tokens_details' => ['cached_tokens' => 12752],
            'completion_tokens_details' => ['reasoning_tokens' => 87],
        ],
    ])])->preventStrayRequests();

    $response = Prism::structured()
        ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('code', 'The code')], ['code']))
        ->using(Provider::Mistral, 'mistral-small-latest')
        ->withPrompt('What is the code of Fact 17?')
        ->asStructured();

    expect($response->usage->toArray())->toBe([
        'prompt_tokens' => 25,
        'completion_tokens' => 94,
        'cache_write_input_tokens' => null,
        'cache_read_input_tokens' => 12752,
        'thought_tokens' => 87,
    ]);
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function mistralStructuredCompletion(string $finishReason, array $message): array
{
    return [
        'id' => 'cmpl-structured-tools',
        'object' => 'chat.completion',
        'model' => 'mistral-large-latest',
        'choices' => [['index' => 0, 'finish_reason' => $finishReason, 'message' => ['role' => 'assistant', ...$message]]],
        'usage' => ['prompt_tokens' => 10, 'total_tokens' => 15, 'completion_tokens' => 5],
    ];
}

/**
 * @return array<string, mixed>
 */
function mistralStructuredToolCall(): array
{
    return mistralStructuredCompletion('tool_calls', ['content' => '', 'tool_calls' => [
        ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}']],
    ]]);
}

function mistralStructuredWithWeatherTool(): PendingRequest
{
    return Prism::structured()
        ->using(Provider::Mistral, 'mistral-large-latest')
        ->withSchema(new ObjectSchema('weather', 'Weather', [new StringSchema('answer', 'The answer')], ['answer']))
        ->withTools([
            Tool::as('weather')
                ->for('Look up the weather')
                ->withStringParameter('city', 'The city')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withPrompt('What is the weather in Detroit?');
}

it('requests the structured output without tools once the steps run out while calling tools', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(mistralStructuredToolCall())
        ->push(mistralStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}'])),
    ])->preventStrayRequests();

    $response = mistralStructuredWithWeatherTool()->withMaxSteps(1)->asStructured();

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->data());

    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toHaveKey('tools')->not->toHaveKey('response_format')
        ->and($requests[1])->toHaveKey('response_format')->not->toHaveKey('tools')
        ->and($response->toolResults[0]->result)->toBe('Sunny in Detroit')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('does not run tool calls returned with the final structured output', function (): void {
    $toolCalls = mistralStructuredToolCall()['choices'][0]['message']['tool_calls'];

    Http::fake(['*' => Http::sequence()
        ->push(mistralStructuredToolCall())
        ->push(mistralStructuredCompletion('tool_calls', ['content' => '{"answer":"Sunny"}', 'tool_calls' => $toolCalls])),
    ])->preventStrayRequests();

    $response = mistralStructuredWithWeatherTool()->withMaxSteps(1)->asStructured();

    expect($response->toolResults)->toHaveCount(1)
        ->and($response->text)->toBe('{"answer":"Sunny"}');
});

it('discards free text after a tool call and takes the structured output from a new request without tools', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(mistralStructuredToolCall())
        ->push(mistralStructuredCompletion('stop', ['content' => 'It looks sunny in Detroit.']))
        ->push(mistralStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}'])),
    ])->preventStrayRequests();

    $response = mistralStructuredWithWeatherTool()->withMaxSteps(3)->asStructured();

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->data());

    expect($requests)->toHaveCount(3)
        ->and($requests[1])->toHaveKey('tools')->not->toHaveKey('response_format')
        ->and($requests[2])->toHaveKey('response_format')->not->toHaveKey('tools')
        ->and(json_encode($requests[2]['messages']))->not->toContain('It looks sunny in Detroit.')
        ->and($response->text)->toBe('{"answer":"Sunny"}')
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('keeps calling tools for structured output when max steps is zero', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(mistralStructuredToolCall())
        ->push(mistralStructuredToolCall())
        ->push(mistralStructuredCompletion('stop', ['content' => 'It looks sunny in Detroit.']))
        ->push(mistralStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}'])),
    ])->preventStrayRequests();

    $response = mistralStructuredWithWeatherTool()->withMaxSteps(0)->asStructured();

    expect($response->toolResults)->toHaveCount(2)
        ->and($response->structured)->toBe(['answer' => 'Sunny']);
});

it('includes the tool call and its results in the messages of a structured tool step', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(mistralStructuredToolCall())
        ->push(mistralStructuredCompletion('stop', ['content' => 'It looks sunny in Detroit.']))
        ->push(mistralStructuredCompletion('stop', ['content' => '{"answer":"Sunny"}'])),
    ])->preventStrayRequests();

    $response = mistralStructuredWithWeatherTool()->withMaxSteps(3)->asStructured();

    [$assistant, $results] = array_slice($response->steps[0]->messages, -2);

    expect($assistant)->toBeInstanceOf(AssistantMessage::class)
        ->and($assistant->toolCalls[0]->id)->toBe('call_1')
        ->and($results)->toBeInstanceOf(ToolResultMessage::class)
        ->and($results->toolResults[0]->result)->toBe('Sunny in Detroit');
});
