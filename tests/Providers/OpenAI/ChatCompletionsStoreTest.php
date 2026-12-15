<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Text\PendingRequest;
use Tests\Fixtures\FixtureResponse;

/*
 * G-423 / Particle-Academy/prism#203. OpenAI removed `store`'s `default: false`
 * from the Chat Completions spec, so an omitted `store` now follows the
 * project's logging setting. A caller's `store` provider option must reach
 * the request body on every Chat Completions path, exactly as it does on the
 * Responses format: sent as given when set, omitted when unset.
 */

beforeEach(function (): void {
    config()->set('prism.providers.openai.api_key', 'sk-test-1234');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
});

/**
 * @param  array<string, mixed>  $providerOptions
 */
function g423TextRequest(array $providerOptions): PendingRequest
{
    $request = Prism::text()
        ->using(Provider::OpenAI, 'gpt-4o-mini')
        ->withPrompt('Who are you?');

    return $providerOptions === [] ? $request : $request->withProviderOptions($providerOptions);
}

function g423WeatherTool(): \Prism\Prism\Tool
{
    return Tool::as('weather')
        ->for('useful when you need to search for current weather conditions')
        ->withStringParameter('city', 'The city that you want the weather for')
        ->using(fn (string $city): string => 'The weather will be 75° and sunny');
}

/**
 * @param  array<string, mixed>  ...$chunks
 */
function g423Sse(array ...$chunks): string
{
    return collect($chunks)
        ->map(fn (array $chunk): string => 'data: '.json_encode($chunk)."\n\n")
        ->implode('')."data: [DONE]\n\n";
}

/**
 * @param  array<string, mixed>  $delta
 * @return array<string, mixed>
 */
function g423Chunk(array $delta, ?string $finishReason = null): array
{
    return [
        'id' => 'chatcmpl-g423',
        'object' => 'chat.completion.chunk',
        'created' => 1,
        'model' => 'gpt-4o-mini',
        'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finishReason]],
    ];
}

/**
 * Asserts every recorded request body against the expected `store`.
 * `null` means the field must be ABSENT, not present with a null value.
 */
function g423AssertStore(?bool $expected, int $requests): void
{
    $recorded = Http::recorded();

    expect($recorded)->toHaveCount($requests);

    foreach ($recorded as [$request]) {
        /** @var Request $request */
        expect($request->url())->toContain('chat/completions');

        $body = $request->data();

        if ($expected === null) {
            expect($body)->not->toHaveKey('store');
        } else {
            expect($body)->toHaveKey('store')
                ->and($body['store'])->toBe($expected);
        }
    }
}

dataset('g423 store option', [
    'store true' => [['store' => true], true],
    'store false' => [['store' => false], false],
    'store unset' => [[], null],
]);

describe('the store provider option on chat/completions', function (): void {
    it('reaches the text request body', function (array $options, ?bool $expected): void {
        FixtureResponse::fakeResponseSequence('chat/completions', 'openai-chat-completions/generate-text');

        g423TextRequest($options)->generate();

        g423AssertStore($expected, 1);
    })->with('g423 store option');

    it('reaches every request of a text tool loop', function (array $options, ?bool $expected): void {
        FixtureResponse::fakeResponseSequence('chat/completions', 'openai-chat-completions/generate-text-with-tool-calls');

        g423TextRequest($options)
            ->withTools([g423WeatherTool()])
            ->withMaxSteps(2)
            ->generate();

        g423AssertStore($expected, 2);
    })->with('g423 store option');

    it('reaches the structured request body', function (array $options, ?bool $expected): void {
        FixtureResponse::fakeResponseSequence('chat/completions', 'openai-chat-completions/structured');

        $request = Prism::structured()
            ->using(Provider::OpenAI, 'gpt-4o-mini')
            ->withSchema(new ObjectSchema('output', 'the output object', [
                new StringSchema('weather', 'The weather forecast'),
            ], ['weather']))
            ->withPrompt('What is the weather?');

        if ($options !== []) {
            $request->withProviderOptions($options);
        }

        $request->asStructured();

        g423AssertStore($expected, 1);
    })->with('g423 store option');

    it('reaches the stream request body', function (array $options, ?bool $expected): void {
        FixtureResponse::fakeStreamResponses('chat/completions', 'openai-chat-completions/stream-basic-text');

        iterator_to_array(g423TextRequest($options)->asStream(), false);

        g423AssertStore($expected, 1);
    })->with('g423 store option');

    it('reaches every request of a streamed tool loop', function (array $options, ?bool $expected): void {
        Http::fake([
            '*' => Http::sequence()
                ->push(g423Sse(
                    g423Chunk(['tool_calls' => [[
                        'index' => 0,
                        'id' => 'call_g423',
                        'type' => 'function',
                        'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}'],
                    ]]], 'tool_calls'),
                ), 200, ['Content-Type' => 'text/event-stream'])
                ->push(g423Sse(
                    g423Chunk(['content' => 'Sunny.']),
                    g423Chunk([], 'stop'),
                ), 200, ['Content-Type' => 'text/event-stream']),
        ])->preventStrayRequests();

        iterator_to_array(g423TextRequest($options)
            ->withTools([g423WeatherTool()])
            ->withMaxSteps(3)
            ->asStream(), false);

        g423AssertStore($expected, 2);
    })->with('g423 store option');
});
