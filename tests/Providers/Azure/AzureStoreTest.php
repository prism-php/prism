<?php

declare(strict_types=1);

namespace Tests\Providers\Azure;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Text\PendingRequest;

/*
 * G-426 (follow-up to G-423 / Particle-Academy/prism#203). Azure builds its own
 * Chat Completions payloads, and like the OpenAI chat_completions format it
 * never sent the `store` provider option. A caller's `store` must reach every
 * Azure Chat Completions request exactly as it does on OpenAI: sent as given
 * when set, omitted when unset.
 */

beforeEach(function (): void {
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.azure.api_key', 'azure-key-1234');
    config()->set('prism.providers.azure.api_version', '2024-10-21');
    config()->set('prism.providers.azure.deployment_name', 'gpt-4o');
});

/**
 * A process-local `https` transport for the Azure v1 native stream, which
 * bypasses Http::fake(). It refuses any other URL, never opens a connection,
 * and records each request body it is handed.
 */
class G426NativeStream
{
    /** @var resource|null */
    public $context;

    /** @var list<string> */
    public static array $bodies = [];

    /** @var list<array<string, mixed>> */
    public static array $sent = [];

    private string $body = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Unexpected URL refused by the native fixture.');
        }

        $http = is_resource($this->context) ? (stream_context_get_options($this->context)['http'] ?? []) : [];
        self::$sent[] = json_decode((string) ($http['content'] ?? ''), true, flags: JSON_THROW_ON_ERROR);
        $this->body = array_shift(self::$bodies) ?? '';

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->body);
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

/**
 * @param  array<string, mixed>  $providerOptions
 */
function g426Text(array $providerOptions): PendingRequest
{
    $request = Prism::text()
        ->using(Provider::Azure, 'gpt-4o')
        ->withPrompt('Hello');

    return $providerOptions === [] ? $request : $request->withProviderOptions($providerOptions);
}

function g426Tool(): \Prism\Prism\Tool
{
    return Tool::as('weather')
        ->for('Get the weather for a city')
        ->withStringParameter('city', 'The city')
        ->using(fn (string $city): string => "Sunny in {$city}");
}

/**
 * @param  list<array<string, mixed>>|null  $toolCalls
 * @return array<string, mixed>
 */
function g426Completion(?array $toolCalls = null): array
{
    $message = ['role' => 'assistant', 'content' => $toolCalls === null ? 'Hello from Azure!' : null];

    if ($toolCalls !== null) {
        $message['tool_calls'] = $toolCalls;
    }

    return [
        'id' => 'chatcmpl-g426',
        'model' => 'gpt-4o',
        'choices' => [[
            'index' => 0,
            'message' => $message,
            'finish_reason' => $toolCalls === null ? 'stop' : 'tool_calls',
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ];
}

/**
 * @param  array<string, mixed>  ...$deltas
 */
function g426Sse(array ...$deltas): string
{
    return collect($deltas)
        ->map(fn (array $chunk): string => 'data: '.json_encode([
            'id' => 'chatcmpl-g426',
            'object' => 'chat.completion.chunk',
            'model' => 'gpt-4o',
            'choices' => [['index' => 0, 'delta' => $chunk['delta'], 'finish_reason' => $chunk['finish'] ?? null]],
        ])."\n\n")
        ->implode('')."data: [DONE]\n\n";
}

function g426ToolCallSse(): string
{
    return g426Sse(
        ['delta' => ['role' => 'assistant', 'tool_calls' => [[
            'index' => 0, 'id' => 'call_g426', 'type' => 'function',
            'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}'],
        ]]]],
        ['delta' => [], 'finish' => 'tool_calls'],
    );
}

function g426TextSse(): string
{
    return g426Sse(
        ['delta' => ['role' => 'assistant', 'content' => 'Sunny.']],
        ['delta' => [], 'finish' => 'stop'],
    );
}

/**
 * `null` means the field must be ABSENT, not present with a null value.
 *
 * @param  list<array<string, mixed>>  $bodies
 */
function g426AssertBodies(array $bodies, ?bool $expected, int $requests): void
{
    expect($bodies)->toHaveCount($requests);

    foreach ($bodies as $body) {
        if ($expected === null) {
            expect($body)->not->toHaveKey('store');
        } else {
            expect($body)->toHaveKey('store')
                ->and($body['store'])->toBe($expected);
        }
    }
}

function g426AssertRecorded(?bool $expected, int $requests): void
{
    /** @var list<array<string, mixed>> $recorded */
    $recorded = collect(Http::recorded())->map(function (array $pair): array {
        /** @var Request $request */
        [$request] = $pair;
        expect($request->url())->toContain('chat/completions');

        return $request->data();
    })->values()->all();

    g426AssertBodies($recorded, $expected, $requests);
}

/**
 * Runs $run with the native `https` transport replaced, and always restores it.
 *
 * @param  list<string>  $bodies
 * @return list<array<string, mixed>>
 */
function g426WithNativeStream(array $bodies, callable $run): array
{
    G426NativeStream::$bodies = $bodies;
    G426NativeStream::$sent = [];

    expect(stream_wrapper_unregister('https'))->toBeTrue()
        ->and(stream_wrapper_register('https', G426NativeStream::class))->toBeTrue();

    try {
        $run();
    } finally {
        stream_wrapper_restore('https');
    }

    return G426NativeStream::$sent;
}

dataset('g426 store option', [
    'store true' => [['store' => true], true],
    'store false' => [['store' => false], false],
    'store unset' => [[], null],
]);

describe('the store provider option on Azure chat/completions', function (): void {
    it('reaches the text request body', function (array $options, ?bool $expected): void {
        Http::fake(['*' => Http::response(g426Completion())])->preventStrayRequests();

        g426Text($options)->asText();

        g426AssertRecorded($expected, 1);
    })->with('g426 store option');

    it('reaches every request of a text tool loop', function (array $options, ?bool $expected): void {
        Http::fake(['*' => Http::sequence()
            ->push(g426Completion([[
                'id' => 'call_g426', 'type' => 'function',
                'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}'],
            ]]))
            ->push(g426Completion()),
        ])->preventStrayRequests();

        g426Text($options)->withTools([g426Tool()])->withMaxSteps(3)->asText();

        g426AssertRecorded($expected, 2);
    })->with('g426 store option');

    it('reaches the structured request body', function (array $options, ?bool $expected): void {
        $completion = g426Completion();
        $completion['choices'][0]['message']['content'] = '{"weather":"sunny"}';
        Http::fake(['*' => Http::response($completion)])->preventStrayRequests();

        $request = Prism::structured()
            ->using(Provider::Azure, 'gpt-4o')
            ->withSchema(new ObjectSchema('output', 'the output', [
                new StringSchema('weather', 'The weather'),
            ], ['weather']))
            ->withPrompt('What is the weather?');

        if ($options !== []) {
            $request->withProviderOptions($options);
        }

        $request->asStructured();

        g426AssertRecorded($expected, 1);
    })->with('g426 store option');

    it('reaches the stream request body', function (array $options, ?bool $expected): void {
        Http::fake(['*' => Http::response(g426TextSse(), 200, ['Content-Type' => 'text/event-stream'])])
            ->preventStrayRequests();

        iterator_to_array(g426Text($options)->asStream(), false);

        g426AssertRecorded($expected, 1);
    })->with('g426 store option');

    it('reaches every request of a streamed tool loop', function (array $options, ?bool $expected): void {
        Http::fake(['*' => Http::sequence()
            ->push(g426ToolCallSse(), 200, ['Content-Type' => 'text/event-stream'])
            ->push(g426TextSse(), 200, ['Content-Type' => 'text/event-stream']),
        ])->preventStrayRequests();

        iterator_to_array(g426Text($options)->withTools([g426Tool()])->withMaxSteps(3)->asStream(), false);

        g426AssertRecorded($expected, 2);
    })->with('g426 store option');

    it('reaches the stream retry and the non-stream fallback request', function (array $options, ?bool $expected): void {
        Http::fake(['*' => Http::sequence()
            ->push('', 200, ['Content-Type' => 'text/event-stream'])
            ->push('', 200, ['Content-Type' => 'text/event-stream'])
            ->push(g426Completion()),
        ])->preventStrayRequests();

        iterator_to_array(g426Text($options)->asStream(), false);

        g426AssertRecorded($expected, 3);
    })->with('g426 store option');

    it('reaches the v1 native stream and its tool loop', function (array $options, ?bool $expected): void {
        config()->set('prism.providers.azure.url', 'https://offline.invalid/openai/v1');
        config()->set('prism.providers.azure.api_version', 'v1');
        Http::fake()->preventStrayRequests();

        $sent = g426WithNativeStream([g426ToolCallSse(), g426TextSse()], function () use ($options): void {
            iterator_to_array(g426Text($options)->withTools([g426Tool()])->withMaxSteps(3)->asStream(), false);
        });

        g426AssertBodies($sent, $expected, 2);
        Http::assertNothingSent();
    })->with('g426 store option');
});
