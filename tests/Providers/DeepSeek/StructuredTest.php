<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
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
