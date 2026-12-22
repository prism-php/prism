<?php

declare(strict_types=1);

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Azure\Azure;
use Prism\Prism\Providers\Azure\Handlers\Stream;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Tests\Fixtures\FixtureResponse;
use Tests\TestDoubles\EndlessStream;

/*
 * G-421 / prism#199: a streamed request is bounded by a TOTAL wall-clock
 * deadline, not only by the transport's per-read timeout. Every request in
 * this file is answered by Http::fake (and Tests\TestCase refuses any stray
 * request), so nothing here reaches the network.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();

    foreach (['anthropic', 'openai', 'gemini', 'mistral', 'groq', 'xai', 'deepseek', 'openrouter', 'qwen', 'requesty', 'perplexity', 'z'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'fake-key');
    }
});

afterEach(function (): void {
    StreamDeadline::useClock(null);
});

/** Answer every request with $body as a 200 event stream, and drive the deadline clock from it. */
function fakeEndlessStream(EndlessStream $body): void
{
    StreamDeadline::useClock(fn (): float => $body->now);

    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)));
}

/**
 * @param  iterable<mixed>  $stream
 * @return array{events: list<mixed>, caught: ?Throwable}
 */
function drainStream(iterable $stream): array
{
    $events = [];
    $caught = null;

    try {
        foreach ($stream as $event) {
            $events[] = $event;
        }
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    return ['events' => $events, 'caught' => $caught];
}

const ANTHROPIC_MESSAGE_START = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"id\":\"msg_1\",\"model\":\"claude-sonnet-5-5\",\"usage\":{\"input_tokens\":5,\"output_tokens\":1}}}\n\n";

const ANTHROPIC_PING = "event: ping\ndata: {\"type\": \"ping\"}\n\n";

it('ends an Anthropic stream that sends nothing but pings at the default 300-second deadline', function (): void {
    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START, secondsPerLine: 10.0);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        // The request timeout is not the total deadline: a stream may
        // outlast it, up to the stream deadline.
        ->withClientOptions(['timeout' => 30])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught'])->toBeInstanceOf(PrismException::class)
        ->and($result['caught']->code())->toBe('stream_deadline_exceeded')
        ->and($result['caught']->deadlineSeconds)->toBe((float) StreamDeadline::DEFAULT_SECONDS)
        ->and($result['caught']->elapsedSeconds)->toBeGreaterThan(300.0)
        // Stopped at the first read past the deadline: one line late at most.
        ->and($result['caught']->elapsedSeconds)->toBeLessThanOrEqual(310.0)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue()
        ->and(array_filter($result['events'], fn ($event): bool => $event instanceof TextDeltaEvent))->toBe([]);
});

it('ends an OpenAI Responses stream of endless deltas at the configured stream deadline', function (): void {
    config()->set('prism.stream_deadline', 20);
    $delta = 'data: '.json_encode(['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'x'])."\n\n";
    $created = 'data: '.json_encode(['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress']])."\n\n";
    $body = new EndlessStream($delta, $created, secondsPerLine: 0.5);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('openai', 'gpt-5')
        ->withPrompt('hi')
        ->asStream());

    $deltas = array_filter($result['events'], fn ($event): bool => $event instanceof TextDeltaEvent);

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(20.0)
        ->and($result['caught']->elapsedSeconds)->toBeLessThanOrEqual(20.5)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue()
        // Deltas flowed until the deadline, and none after it: 20 s of
        // two lines per delta at 0.5 s a line is at most 20 deltas.
        ->and(count($deltas))->toBeGreaterThan(0)
        ->and(count($deltas))->toBeLessThanOrEqual(20);
});

it('bounds every provider stream, including lines it drops without yielding', function (string $provider, string $model, string $unit, array $config = []): void {
    foreach ($config as $key => $value) {
        config()->set($key, $value);
    }

    $body = new EndlessStream($unit);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using($provider, $model)
        ->withClientOptions([StreamDeadline::OPTION => 10])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(10.0)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue();
})->with([
    'anthropic pings' => ['anthropic', 'claude-sonnet-5-5', ANTHROPIC_PING],
    'openai responses comments' => ['openai', 'gpt-5', ": keep-alive\n\n"],
    'openai chat completions comments' => ['openai', 'gpt-5', ": keep-alive\n\n", ['prism.providers.openai.api_format' => 'chat_completions']],
    'gemini empty lines' => ['gemini', 'gemini-2.5-flash', "\n"],
    'vertex empty lines' => ['vertex', 'gemini-2.5-flash', "\n", ['prism.providers.vertex.project_id' => 'test-project', 'prism.providers.vertex.region' => 'us-central1', 'prism.providers.vertex.access_token' => 'fake-token']],
    // Not a gpt-5 model: those take the native v1 path, tested on its own below.
    'azure deployment comments' => ['azure', 'gpt-4o', ": keep-alive\n\n", ['prism.providers.azure.url' => 'https://offline.invalid', 'prism.providers.azure.api_key' => 'fake-key', 'prism.providers.azure.api_version' => '2024-10-21', 'prism.providers.azure.deployment_name' => 'gpt-4o']],
    'mistral comments' => ['mistral', 'mistral-large-latest', ": keep-alive\n\n"],
    'groq comments' => ['groq', 'llama-3.3-70b-versatile', ": keep-alive\n\n"],
    'xai comments' => ['xai', 'grok-4', ": keep-alive\n\n"],
    'deepseek comments' => ['deepseek', 'deepseek-chat', ": keep-alive\n\n"],
    'openrouter comments' => ['openrouter', 'openai/gpt-5', ": OPENROUTER PROCESSING\n\n"],
    'ollama empty lines' => ['ollama', 'llama3', "\n"],
    'qwen comments' => ['qwen', 'qwen-plus', ": keep-alive\n\n"],
    'requesty comments' => ['requesty', 'openai/gpt-5', ": keep-alive\n\n"],
    'perplexity comments' => ['perplexity', 'sonar', ": keep-alive\n\n"],
    'z comments' => ['z', 'glm-4.6', ": keep-alive\n\n"],
]);

it('uses an explicit stream_deadline client option over the config', function (): void {
    config()->set('prism.stream_deadline', 600);
    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions(['timeout' => 300, StreamDeadline::OPTION => 5])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(5.0)
        ->and($result['caught']->elapsedSeconds)->toBeLessThanOrEqual(6.0);
});

it('lets stream_deadline 0 opt out of the total deadline', function (string $where): void {
    if ($where === 'config') {
        config()->set('prism.stream_deadline', 0);
    }

    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START, safetyLines: 300);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions($where === 'option' ? [StreamDeadline::OPTION => 0] : [])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($body->hitSafetyCap)->toBeTrue();
})->with(['option', 'config']);

it('refuses a stream_deadline that is not a non-negative number of seconds', function (mixed $value): void {
    fakeEndlessStream(new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START));

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions([StreamDeadline::OPTION => $value])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismException::class)
        ->and($result['caught'])->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->getMessage())->toContain('stream_deadline');
})->with([-1, 'soon', INF, NAN, 'NAN', '1e999', '', true, 0.0009, '0.0001']);

it('accepts a numeric string, as an env value arrives', function (string $where): void {
    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START);
    fakeEndlessStream($body);
    if ($where === 'config') {
        config()->set('prism.stream_deadline', '7');
    }

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions($where === 'option' ? [StreamDeadline::OPTION => '7'] : [])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(7.0);
})->with(['option', 'config']);

it('treats an empty PRISM_STREAM_DEADLINE as unset, falling back to 300 seconds', function (): void {
    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START, secondsPerLine: 10.0);
    fakeEndlessStream($body);
    config()->set('prism.stream_deadline', '');

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(300.0);
});

it('gives a Perplexity deep-research stream at least its deep-research timeout', function (string $model, array $config, array $clientOptions, float $expected): void {
    config()->set('prism.providers.perplexity.api_key', 'fake-key');
    foreach ($config as $key => $value) {
        config()->set($key, $value);
    }
    $body = new EndlessStream(": keep-alive\n\n", secondsPerLine: 50.0);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('perplexity', $model)
        ->withClientOptions($clientOptions)
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe($expected);
})->with([
    'deep research, default config' => ['sonar-deep-research', [], [], 600.0],
    'deep research, longer config' => ['sonar-deep-research', ['prism.stream_deadline' => 900], [], 900.0],
    'deep research, longer timeout' => ['sonar-deep-research', ['prism.providers.perplexity.deep_research_timeout' => 1200], [], 1200.0],
    'deep research, caller deadline' => ['sonar-deep-research', [], [StreamDeadline::OPTION => 50], 50.0],
    'deep research, longer caller timeout' => ['sonar-deep-research', [], ['timeout' => 1500], 1500.0],
    'deep research, shorter caller timeout' => ['sonar-deep-research', [], ['timeout' => 100], 600.0],
    'deep research, huge caller timeout' => ['sonar-deep-research', [], ['timeout' => 1e9], 86400.0],
    'deep research, huge deep-research timeout' => ['sonar-deep-research', ['prism.providers.perplexity.deep_research_timeout' => 1_000_000_000], [], 86400.0],
    'not deep research' => ['sonar', [], [], 300.0],
    'not deep research, longer caller timeout' => ['sonar', [], ['timeout' => 1500], 1500.0],
]);

it('keeps a Perplexity deep-research stream unbounded when the config turns the deadline off', function (): void {
    config()->set('prism.providers.perplexity.api_key', 'fake-key');
    config()->set('prism.stream_deadline', 0);
    $body = new EndlessStream(": keep-alive\n\n", safetyLines: 300);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('perplexity', 'sonar-deep-research')
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($body->hitSafetyCap)->toBeTrue();
});

it('refuses an invalid prism.stream_deadline config value', function (mixed $value): void {
    fakeEndlessStream(new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START));
    config()->set('prism.stream_deadline', $value);

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismException::class)
        ->and($result['caught'])->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->getMessage())->toContain('prism.stream_deadline');
})->with([-5, 'later', NAN, 0.0005]);

it('raises the deadline to a longer timeout the caller set for the request', function (array $config, array $clientOptions, ?float $expected): void {
    foreach ($config as $key => $value) {
        config()->set($key, $value);
    }
    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START, secondsPerLine: 10.0);
    fakeEndlessStream($body);

    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions($clientOptions)
        ->withPrompt('hi')
        ->asStream());

    if ($expected === null) {
        expect($result['caught'])->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
            ->and($body->hitSafetyCap)->toBeTrue();

        return;
    }

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe($expected);
})->with([
    'caller timeout longer than the deadline' => [[], ['timeout' => 900], 900.0],
    'caller timeout shorter than the deadline' => [[], ['timeout' => 120], 300.0],
    'explicit deadline wins over a caller timeout' => [[], ['timeout' => 900, StreamDeadline::OPTION => 50], 50.0],
    'a long request_timeout in config is not a caller timeout' => [['prism.request_timeout' => 900], [], 300.0],
    'caller timeout does not turn an off deadline back on' => [['prism.stream_deadline' => 0], ['timeout' => 900], null],
]);

it('does not change a stream that finishes within its deadline', function (): void {
    $fixture = (string) file_get_contents(__DIR__.'/../Fixtures/anthropic/stream-basic-text-1.sse');
    Http::fake(fn () => Http::response($fixture, 200, ['Content-Type' => 'text/event-stream']));

    $run = function (array $clientOptions): array {
        // A slow clock: one second per call, so the stream takes real
        // (fake) time but finishes well inside the deadline.
        $now = 0.0;
        StreamDeadline::useClock(function () use (&$now): float {
            return $now += 1.0;
        });

        return drainStream(Prism::text()
            ->using('anthropic', 'claude-3-7-sonnet-20250219')
            ->withClientOptions($clientOptions)
            ->withPrompt('Who are you?')
            ->asStream());
    };

    $bounded = $run([StreamDeadline::OPTION => 86400]);
    $unbounded = $run([StreamDeadline::OPTION => 0]);

    $shape = fn (array $result): array => array_map(
        fn ($event): array => [$event::class, $event instanceof TextDeltaEvent ? $event->delta : null],
        $result['events'],
    );

    expect($bounded['caught'])->toBeNull()
        ->and($unbounded['caught'])->toBeNull()
        ->and($shape($bounded))->toBe($shape($unbounded))
        ->and(end($bounded['events']))->toBeInstanceOf(StreamEndEvent::class);
});

it('leaves a request that is not streamed alone', function (): void {
    FixtureResponse::fakeResponseSequence('v1/messages', 'anthropic/generate-text-with-a-prompt');
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now += 1000.0;
    });

    $response = Prism::text()
        ->using('anthropic', 'claude-3-5-sonnet-20240620')
        ->withClientOptions(['timeout' => 1])
        ->withPrompt('Who are you?')
        ->asText();

    expect($response->text)->not->toBe('');
});

it('ends an endless stream on the real clock, within its deadline', function (): void {
    $body = new EndlessStream(ANTHROPIC_PING, ANTHROPIC_MESSAGE_START, safetyLines: 2_000_000);
    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)));

    $started = hrtime(true);
    $result = drainStream(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions([StreamDeadline::OPTION => 0.3])
        ->withPrompt('hi')
        ->asStream());
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->elapsedSeconds)->toBeGreaterThan(0.3)
        ->and($seconds)->toBeLessThan(3.0)
        ->and($body->hitSafetyCap)->toBeFalse();
});

it('bounds a Replicate stream on both of its streaming hosts', function (string $streamUrl): void {
    config()->set('prism.providers.replicate.api_key', 'fake-key');
    $body = new EndlessStream(": keep-alive\n\n");
    StreamDeadline::useClock(fn (): float => $body->now);

    Http::fake([
        'api.replicate.com/v1/predictions' => Http::response(['id' => 'p1', 'status' => 'starting', 'urls' => ['stream' => $streamUrl]], 201),
        parse_url($streamUrl, PHP_URL_HOST).'/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)),
    ]);

    $result = drainStream(Prism::text()
        ->using('replicate', 'meta/meta-llama-3-8b-instruct')
        ->withClientOptions([StreamDeadline::OPTION => 10])
        ->withPrompt('hi')
        ->asStream());

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(10.0)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue();
})->with([
    'legacy host' => 'https://stream.replicate.com/v1/files/abc',
    'current host' => 'https://streaming.api.replicate.com/v1/streams/abc',
]);

/** A process-local native fopen transport for the Azure v1 path; never opens a connection. */
class EndlessAzureStreamWrapper
{
    public $context;

    public static float $now = 0.0;

    public static int $lines = 0;

    public static bool $closed = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Unexpected URL refused by native fixture.');
        }

        return true;
    }

    public function stream_read(int $count): string
    {
        self::$lines++;
        self::$now += 1.0;

        return ": keep-alive\n";
    }

    public function stream_eof(): bool
    {
        return self::$lines >= 5000;
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

it('bounds the Azure v1 native stream, which does not use the HTTP client', function (): void {
    EndlessAzureStreamWrapper::$now = 0.0;
    EndlessAzureStreamWrapper::$lines = 0;
    EndlessAzureStreamWrapper::$closed = false;
    StreamDeadline::useClock(fn (): float => EndlessAzureStreamWrapper::$now);

    expect(stream_wrapper_unregister('https'))->toBeTrue();
    expect(stream_wrapper_register('https', EndlessAzureStreamWrapper::class))->toBeTrue();

    try {
        $handler = new Stream(
            Http::baseUrl('https://offline.invalid')->withOptions([StreamDeadline::OPTION => 10]),
            new Azure('https://offline.invalid/openai/v1', 'fake-key', 'v1'),
        );
        $result = drainStream($handler->handle(new Request(model: 'owned', messages: [new UserMessage('hi')])));
    } finally {
        stream_wrapper_restore('https');
    }

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($result['caught']->deadlineSeconds)->toBe(10.0)
        ->and(EndlessAzureStreamWrapper::$lines)->toBeLessThan(5000)
        ->and(EndlessAzureStreamWrapper::$closed)->toBeTrue();
});

/** A native fopen transport whose open fails after taking $openSeconds; never opens a connection. */
class FailingAzureOpenWrapper
{
    public $context;

    public static float $now = 0.0;

    public static float $openSeconds = 0.0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Unexpected URL refused by native fixture.');
        }
        self::$now += self::$openSeconds;

        return false;
    }
}

it('does not fall back to a second Azure v1 request when the stream fails to open after the deadline', function (float $openSeconds, bool $warningsReported): void {
    FailingAzureOpenWrapper::$now = 0.0;
    FailingAzureOpenWrapper::$openSeconds = $openSeconds;
    StreamDeadline::useClock(fn (): float => FailingAzureOpenWrapper::$now);
    Http::fake(['offline.invalid/*' => Http::response(['choices' => [['message' => ['content' => 'fallback'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);

    expect(stream_wrapper_unregister('https'))->toBeTrue();
    expect(stream_wrapper_register('https', FailingAzureOpenWrapper::class))->toBeTrue();
    // With warnings reported, the failed open throws ErrorException (as under
    // Laravel's error handler); without, fopen() returns false and the
    // handler's fallback branch runs.
    $reporting = error_reporting($warningsReported ? E_ALL : E_ALL & ~E_WARNING);

    try {
        $handler = new Stream(
            Http::baseUrl('https://offline.invalid')->withOptions([StreamDeadline::OPTION => 10]),
            new Azure('https://offline.invalid/openai/v1', 'fake-key', 'v1'),
        );
        $result = drainStream($handler->handle(new Request(model: 'owned', messages: [new UserMessage('hi')])));
    } finally {
        error_reporting($reporting);
        stream_wrapper_restore('https');
    }

    if ($openSeconds > 10) {
        expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
            ->and($result['caught']->getPrevious())->toBeNull();
        Http::assertNothingSent();

        return;
    }

    // Before the deadline the open failure is handled as it was.
    expect($result['caught'])->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class);
    $warningsReported ? Http::assertNothingSent() : Http::assertSentCount(1);
})->with([
    'open fails after the deadline, warning thrown' => [11.0, true],
    'open fails after the deadline, fopen returns false' => [11.0, false],
    'open fails before the deadline, warning thrown' => [1.0, true],
    'open fails before the deadline, fopen returns false' => [1.0, false],
]);
