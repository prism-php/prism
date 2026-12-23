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

beforeEach(function (): void {
    config()->set('prism.providers.gmi.api_key', env('GMI_API_KEY', 'gmi-test-key'));
});

it('returns structured output', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/structured');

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
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withSystemPrompt('The tigers game is at 3pm in Detroit, the temperature is expected to be 75º')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asStructured();

    expect($response)->toBeInstanceOf(StructuredResponse::class);
    expect($response->structured)->toBe([
        'weather' => '75º',
        'game_time' => '3pm',
        'coat_required' => false,
    ]);

    expect($response->meta->id)->toBe('chatcmpl-3c4d5e6f7a8b49c0d1e2f3a4b5c6d7e8');
    expect($response->meta->model)->toBe('deepseek-ai/DeepSeek-V4-Flash');
    expect($response->usage->promptTokens)->toBe(187);
    expect($response->usage->completionTokens)->toBe(26);

    Http::assertSent(function (Request $request): true {
        expect($request->url())->toBe('https://api.gmi-serving.com/v1/chat/completions');
        expect($request->data()['response_format'])->toBe(['type' => 'json_object']);
        expect(end($request->data()['messages'])['role'])->toBe('system');
        expect(end($request->data()['messages'])['content'])->toContain('coat_required');

        return true;
    });
});

it('forwards provider options in structured requests without overriding the response format', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/structured');

    Prism::structured()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withSchema(new ObjectSchema('output', 'the output object', [new StringSchema('weather', 'The weather forecast')], ['weather']))
        ->withPrompt('What is the weather?')
        ->withProviderOptions([
            'top_k' => 20,
            'response_format' => ['type' => 'text'],
        ])
        ->asStructured();

    Http::assertSent(function (Request $request): bool {
        expect($request->data()['top_k'])->toBe(20);
        expect($request->data()['response_format'])->toBe(['type' => 'json_object']);

        return true;
    });
});
