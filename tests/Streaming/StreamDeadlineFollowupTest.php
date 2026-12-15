<?php

declare(strict_types=1);

use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Utils;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Azure\Azure;
use Prism\Prism\Providers\Azure\Handlers\Stream;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\BoundedSink;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Tests\TestDoubles\EndlessStream;

/*
 * G-421 follow-ups: the deadline is final under client retries, values are
 * capped, "-0" is zero, an invalid config value leaves non-streamed Perplexity
 * alone, a silent Azure v1 stream ends even with the deadline off, and the
 * guarded media fetch has a total bound including the wait for headers
 * (G-422). Every request here is faked, or goes to a server on 127.0.0.1, or
 * to a process-local stream wrapper; Tests\TestCase refuses anything else.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::allowStrayRequests(['http://127.0.0.1*']);
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
});

afterEach(function (): void {
    StreamDeadline::useClock(null);
    Media::useTestSeams(null);
});

/** The guarded fetch over loopback: 127.0.0.1 allowed (unit tests only), a short idle limit. */
function allowLoopbackFetch(array $seams = []): void
{
    Media::useTestSeams(['allowLoopback' => true, 'idleLimitSeconds' => 1, ...$seams]);
}

const FOLLOWUP_PING = "event: ping\ndata: {\"type\": \"ping\"}\n\n";

/**
 * @param  iterable<mixed>  $stream
 */
function drainFollowup(iterable $stream): ?Throwable
{
    try {
        foreach ($stream as $event) {
            // Drain.
        }
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

it('never retries a deadline that passed, whatever the retry predicate says', function (bool $withPredicate): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $sends = 0;
    $asked = 0;
    // Each send waits past the deadline for headers and then fails.
    Http::fake(function () use (&$now, &$sends): PromiseInterface {
        $sends++;
        $now += 20.0;

        return Create::rejectionFor(new RuntimeException('timed out waiting for headers'));
    });

    $caught = drainFollowup(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions([StreamDeadline::OPTION => 10])
        ->withClientRetry(3, 0, $withPredicate ? function () use (&$asked): bool {
            $asked++;

            return true;
        } : null)
        ->withPrompt('hi')
        ->asStream());

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($sends)->toBe(1)
        ->and($asked)->toBe(0);
})->with(['default predicate' => false, 'a predicate that retries everything' => true]);

it('never retries an invalid stream deadline', function (): void {
    $asked = 0;
    Http::fake();

    $caught = drainFollowup(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions([StreamDeadline::OPTION => 'soon'])
        ->withClientRetry(3, 0, function () use (&$asked): bool {
            $asked++;

            return true;
        })
        ->withPrompt('hi')
        ->asStream());

    expect($caught)->toBeInstanceOf(PrismException::class)
        ->and($caught->getMessage())->toContain('stream_deadline')
        ->and($asked)->toBe(0);
    Http::assertNothingSent();
});

it('still retries other failures as the predicate says', function (): void {
    $sends = 0;
    Http::fake(function () use (&$sends): PromiseInterface {
        $sends++;

        return Create::rejectionFor(new RuntimeException('connection reset'));
    });

    drainFollowup(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientRetry(3, 0)
        ->withPrompt('hi')
        ->asStream());

    expect($sends)->toBe(3);
});

it('refuses a stream deadline above 86400 seconds', function (string $where, mixed $value, bool $refused): void {
    $body = new EndlessStream(FOLLOWUP_PING, secondsPerLine: 100.0);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)));
    if ($where === 'config') {
        config()->set('prism.stream_deadline', $value);
    }

    $caught = drainFollowup(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions($where === 'option' ? [StreamDeadline::OPTION => $value] : [])
        ->withPrompt('hi')
        ->asStream());

    if ($refused) {
        expect($caught)->toBeInstanceOf(PrismException::class)
            ->and($caught)->not->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
            ->and($caught->getMessage())->toContain('86400');

        return;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->deadlineSeconds)->toBe(86400.0);
})->with([
    'option at the cap' => ['option', 86400, false],
    'option over the cap' => ['option', 86401, true],
    'option huge' => ['option', 1e9, true],
    'config over the cap' => ['config', '100000', true],
]);

it('caps a deadline raised by a caller timeout at 86400 seconds', function (): void {
    $body = new EndlessStream(FOLLOWUP_PING, secondsPerLine: 100.0);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)));

    $caught = drainFollowup(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions(['timeout' => 1e9])
        ->withPrompt('hi')
        ->asStream());

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->deadlineSeconds)->toBe(86400.0);
});

it('reads "-0" as zero, which turns the deadline off', function (string $where): void {
    $body = new EndlessStream(FOLLOWUP_PING, safetyLines: 300);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)));
    if ($where === 'config') {
        config()->set('prism.stream_deadline', '-0');
    }

    $caught = drainFollowup(Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withClientOptions($where === 'option' ? [StreamDeadline::OPTION => '-0'] : [])
        ->withPrompt('hi')
        ->asStream());

    expect($caught)->not->toBeInstanceOf(PrismException::class)
        ->and($body->hitSafetyCap)->toBeTrue();
})->with(['option', 'config']);

it('leaves non-streamed Perplexity deep research alone when the stream deadline config is invalid', function (): void {
    config()->set('prism.providers.perplexity.api_key', 'fake-key');
    config()->set('prism.stream_deadline', 'later');
    Http::fake(['*' => Http::response(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/perplexity/agent-generate-text-with-a-prompt-1.json'), true))]);

    $response = Prism::text()->using('perplexity', 'sonar-deep-research')->withPrompt('Research')->asText();

    expect($response->text)->not->toBe('');
});

/** A native fopen transport that never sends anything and never ends; never opens a connection. */
class SilentAzureStreamWrapper
{
    public $context;

    public static int $reads = 0;

    public static mixed $followLocation = null;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Unexpected URL refused by native fixture.');
        }

        self::$followLocation = stream_context_get_options($this->context)['http']['follow_location'] ?? null;

        return true;
    }

    public function stream_read(int $count): string
    {
        self::$reads++;

        return '';
    }

    public function stream_eof(): bool
    {
        // The test's own guard: report the end only after far more reads
        // than the handler may make, so a missing cap fails instead of hanging.
        return self::$reads >= 500;
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }

    public function stream_close(): void {}
}

it('ends a silent Azure v1 stream with an error even with the deadline off', function (): void {
    config()->set('prism.stream_deadline', 0);
    SilentAzureStreamWrapper::$reads = 0;
    SilentAzureStreamWrapper::$followLocation = null;
    Http::fake();

    expect(stream_wrapper_unregister('https'))->toBeTrue();
    expect(stream_wrapper_register('https', SilentAzureStreamWrapper::class))->toBeTrue();
    $reporting = error_reporting(E_ALL & ~E_WARNING);

    try {
        $handler = new Stream(
            Http::baseUrl('https://offline.invalid'),
            new Azure('https://offline.invalid/openai/v1', 'fake-key', 'v1'),
        );
        $caught = drainFollowup($handler->handle(new Request(model: 'owned', messages: [new UserMessage('hi')])));
    } finally {
        error_reporting($reporting);
        stream_wrapper_restore('https');
    }

    expect($caught)->toBeInstanceOf(PrismException::class)
        ->and($caught->getMessage())->toContain('Azure')
        ->and(SilentAzureStreamWrapper::$reads)->toBeLessThan(500)
        // A redirect would re-send the api-key header; the native stream never follows one.
        ->and(SilentAzureStreamWrapper::$followLocation)->toBe(0);
    Http::assertNothingSent();
});

/**
 * Start the deadline test server in $mode on 127.0.0.1.
 *
 * @return array{url: string, stop: Closure(): void}
 */
function startFollowupServer(string $mode): array
{
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prism-deadline-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/../Fixtures/stream-deadline-server.php', $folder, $mode],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes,
    );
    $readyAt = microtime(true) + 10;
    while (! is_file($folder.'/ready.json') && microtime(true) < $readyAt) {
        usleep(20_000);
    }
    $url = json_decode((string) file_get_contents($folder.'/ready.json'), true, flags: JSON_THROW_ON_ERROR)['url'];
    expect($url)->toStartWith('http://127.0.0.1:');

    return ['url' => $url, 'stop' => function () use ($process, $folder): void {
        proc_terminate($process);
        proc_close($process);
        @unlink($folder.'/ready.json');
        @rmdir($folder);
    }];
}

/** The guarded fetch's own request, for a URL the address check would refuse (a local test server). */
class LoopbackImage extends Image
{
    public function requestOnce(string $url, float $startedAt, int $maxBytes): mixed
    {
        return $this->guardedRequest($url, $startedAt, $maxBytes);
    }

    public static function totalTimeoutFor(?float $remaining, ?float $clientTimeout): float
    {
        return self::totalTimeout($remaining, $clientTimeout);
    }
}

it('bounds the guarded media fetch in total, including a server that trickles its headers', function (): void {
    config()->set('prism.stream_deadline', 1);
    $server = startFollowupServer('trickleheaders');

    $started = hrtime(true);
    $caught = null;
    try {
        (new LoopbackImage(url: $server['url']))->requestOnce($server['url'], StreamDeadline::now(), 1024 * 1024);
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught?->getPrevious())->toBeNull()
        ->and($seconds)->toBeLessThan(1.0 + 2.0);
});

it('stops the guarded media fetch at its byte cap while the body is still arriving', function (): void {
    $server = startFollowupServer('trickle');

    $caught = null;
    try {
        (new LoopbackImage(url: $server['url']))->requestOnce($server['url'], StreamDeadline::now(), 64);
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }

    expect($caught)->toBeInstanceOf(PrismUrlRefused::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->code())->toBe('media_too_large');
});

it('ends a guarded media fetch whose body keeps arriving at the deadline', function (): void {
    config()->set('prism.stream_deadline', 1);
    $server = startFollowupServer('trickle');

    $started = hrtime(true);
    $caught = null;
    try {
        (new LoopbackImage(url: $server['url']))->requestOnce($server['url'], StreamDeadline::now(), 32 * 1024 * 1024);
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught?->getPrevious())->toBeNull()
        ->and($seconds)->toBeLessThan(1.0 + 2.0);
});

it('refuses to fetch an untrusted URL without ext-curl, before any request', function (): void {
    Http::fake();

    $caught = null;
    allowLoopbackFetch(['curlAvailable' => false]);

    try {
        Image::fromUrl('http://127.0.0.1:9/picture.png?sig=secret-signature')->fetchPublicUrlContent();
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->getMessage())->toContain('curl')
        ->and($caught->getMessage())->not->toContain('secret-signature');
    Http::assertNothingSent();
});

it('caps a sink, refuses a write past the cap, and throws on the write after', function (): void {
    [$sink, $id] = BoundedSink::open(4, null);

    try {
        expect(fwrite($sink, 'abc'))->toBe(3)
            ->and(fwrite($sink, 'def'))->toBe(0)
            ->and(BoundedSink::refusal($id))->toBe(BoundedSink::REFUSED_SIZE)
            // Every write after the first refusal is refused, even one that
            // would fit under the cap.
            ->and(fn (): int|false => fwrite($sink, 'g'))->toThrow(RuntimeException::class);
        rewind($sink);
        expect(stream_get_contents($sink))->toBe('abc');
    } finally {
        BoundedSink::release($id);
        fclose($sink);
    }
});

it('refuses a sink write past its deadline, and a discarded sink takes nothing', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    [$late, $lateId] = BoundedSink::open(1024, StreamDeadline::fromOptions([StreamDeadline::OPTION => 5]));
    [$dropped, $droppedId] = BoundedSink::open(1024, null);

    try {
        expect(fwrite($late, 'ok'))->toBe(2);
        $now = 6.0;
        expect(fwrite($late, 'late'))->toBe(0)
            ->and(BoundedSink::refusal($lateId))->toBe(BoundedSink::REFUSED_DEADLINE);

        BoundedSink::discard($droppedId);
        expect(fwrite($dropped, 'body'))->toBe(0)
            ->and(BoundedSink::refusal($droppedId))->toBe(BoundedSink::REFUSED_DISCARDED)
            ->and(BoundedSink::written($droppedId))->toBe(0);
    } finally {
        BoundedSink::release($lateId);
        BoundedSink::release($droppedId);
        fclose($late);
        fclose($dropped);
    }
});

/** @return array{0: ?Throwable, 1: float} */
function fetchOverLoopback(string $mode, string $suffix = '', int $maxBytes = 32 * 1024 * 1024): array
{
    allowLoopbackFetch();
    $server = startFollowupServer($mode);
    $started = hrtime(true);
    $caught = null;
    try {
        Image::fromUrl($server['url'].$suffix)->fetchPublicUrlContent(maxBytes: $maxBytes);
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }

    return [$caught, (hrtime(true) - $started) / 1e9];
}

it('bounds fetchPublicUrlContent in total when the server trickles its headers', function (): void {
    config()->set('prism.stream_deadline', 1);

    [$caught, $seconds] = fetchOverLoopback('trickleheaders');

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->getPrevious())->toBeNull()
        ->and($seconds)->toBeLessThan(1.0 + 2.0);
});

it('stops fetchPublicUrlContent at its byte cap promptly', function (): void {
    [$caught, $seconds] = fetchOverLoopback('trickle', maxBytes: 64);

    expect($caught)->toBeInstanceOf(PrismUrlRefused::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->code())->toBe('media_too_large')
        ->and($seconds)->toBeLessThan(3.0);
});

it('stops a silent server at the idle limit when the deadline is off, without the transport failure', function (): void {
    config()->set('prism.stream_deadline', 0);

    [$caught, $seconds] = fetchOverLoopback('silent', '?sig=secret-signature');

    expect($caught)->toBeInstanceOf(PrismException::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->getPrevious())->toBeNull()
        ->and($caught)->not->toBeInstanceOf(PrismUrlRefused::class)
        ->and($caught->getMessage())->not->toContain('secret-signature')
        // It waited for the 1 s idle limit, and not much longer.
        ->and($seconds)->toBeGreaterThan(0.9)
        ->and($seconds)->toBeLessThan(1.0 + 3.0);
});

it('refuses a declared Content-Length over the cap when the headers arrive, without the query', function (): void {
    // The server declares 1 GB, sends a few bytes and then stays open. Only a
    // refusal when the headers arrive is this quick: the check after the
    // request would wait for the 3 s deadline first.
    config()->set('prism.stream_deadline', 3);

    [$caught, $seconds] = fetchOverLoopback('biglength', '?sig=secret-signature', maxBytes: 1024 * 1024);

    expect($caught)->toBeInstanceOf(PrismUrlRefused::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->code())->toBe('media_too_large')
        ->and($caught->getMessage())->not->toContain('secret-signature')
        ->and($seconds)->toBeLessThan(2.5);
});

/** A native fopen transport that records the per-read timeout it was given and refuses to open; never opens a connection. */
class RecordingAzureOpenWrapper
{
    public $context;

    public static mixed $timeout = null;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Unexpected URL refused by native fixture.');
        }
        self::$timeout = stream_context_get_options($this->context)['http']['timeout'] ?? null;

        return false;
    }
}

it('derives the Azure v1 per-read timeout from read_timeout, then timeout, then 300, capped by the deadline', function (array $clientOptions, float $expected): void {
    RecordingAzureOpenWrapper::$timeout = null;
    Http::fake(['offline.invalid/*' => Http::response(['choices' => [['message' => ['content' => 'fallback'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);

    expect(stream_wrapper_unregister('https'))->toBeTrue();
    expect(stream_wrapper_register('https', RecordingAzureOpenWrapper::class))->toBeTrue();
    $reporting = error_reporting(E_ALL & ~E_WARNING);

    try {
        $handler = new Stream(
            Http::baseUrl('https://offline.invalid')->withOptions($clientOptions),
            new Azure('https://offline.invalid/openai/v1', 'fake-key', 'v1'),
        );
        drainFollowup($handler->handle(new Request(model: 'owned', messages: [new UserMessage('hi')])));
    } finally {
        error_reporting($reporting);
        stream_wrapper_restore('https');
    }

    expect((float) RecordingAzureOpenWrapper::$timeout)->toBe($expected);
})->with([
    // StreamDeadline::DEFAULT_TIMEOUT_OPTION is what a provider client records
    // for prism.request_timeout; a timeout equal to it is not the caller's.
    'read_timeout first, under a long deadline' => [[StreamDeadline::OPTION => 600, StreamDeadline::DEFAULT_TIMEOUT_OPTION => 30, 'read_timeout' => 450, 'timeout' => 30], 450.0],
    'then a caller timeout, under a long deadline' => [[StreamDeadline::OPTION => 600, StreamDeadline::DEFAULT_TIMEOUT_OPTION => 30, 'timeout' => 400], 400.0],
    'not the request_timeout default: 300, as before' => [[StreamDeadline::OPTION => 600, StreamDeadline::DEFAULT_TIMEOUT_OPTION => 30, 'timeout' => 30], 300.0],
    'the default 300 under the default deadline' => [[StreamDeadline::DEFAULT_TIMEOUT_OPTION => 30, 'timeout' => 30], 300.0],
    'then 300 when neither is set, under a long deadline' => [[StreamDeadline::OPTION => 600, 'timeout' => 0], 300.0],
    'capped by a shorter deadline' => [[StreamDeadline::OPTION => 120, StreamDeadline::DEFAULT_TIMEOUT_OPTION => 30, 'timeout' => 400], 120.0],
    'with the deadline off' => [[StreamDeadline::OPTION => 0, 'timeout' => 0], 300.0],
]);

it('keeps the client timeout as the only total bound when the deadline is off', function (): void {
    config()->set('prism.stream_deadline', 0);
    $server = startFollowupServer('trickleheaders');
    $started = hrtime(true);
    $caught = null;
    // The production idle limit, so only the client's own 1 s timeout can end it.
    allowLoopbackFetch(['idleLimitSeconds' => 30, 'clientTimeout' => 1]);

    try {
        Image::fromUrl($server['url'])->fetchPublicUrlContent();
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($caught)->toBeInstanceOf(PrismException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($seconds)->toBeLessThan(1.0 + 3.0);
});

it('refuses a later redirect hop that points at a private address', function (): void {
    [$caught] = fetchOverLoopback('redirectprivate');

    expect($caught)->toBeInstanceOf(PrismUrlRefused::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->code())->toBe('redirect_refused');
});

it('discards an endless 302 body and reaches the next hop promptly', function (): void {
    $server = startFollowupServer('redirectendless');
    $started = hrtime(true);
    $caught = null;
    $image = null;
    allowLoopbackFetch();
    try {
        $image = Image::fromUrl($server['url'])->fetchPublicUrlContent(maxBytes: 1024);
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($caught)->toBeNull($caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : '')
        ->and($image?->rawContent())->toBe('final body')
        ->and($seconds)->toBeLessThan(3.0);
});

it('refuses a redirect to a private address without either query in the message', function (): void {
    [$caught] = fetchOverLoopback('redirectprivate', '?token=secret-source');

    expect($caught)->toBeInstanceOf(PrismUrlRefused::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->code())->toBe('redirect_refused')
        ->and($caught->getMessage())->not->toContain('secret-source')
        ->and($caught->getMessage())->not->toContain('secret-target');
});

it('refuses the guarded fetch test seams outside unit tests', function (): void {
    $env = app()['env'];
    app()['env'] = 'production';

    try {
        expect(fn () => Media::useTestSeams(['allowLoopback' => true]))->toThrow(LogicException::class);
        Media::useTestSeams(null);
    } finally {
        app()['env'] = $env;
    }
});

it('still refuses loopback when the seams are not set', function (): void {
    Http::fake();

    expect(fn (): Image => Image::fromUrl('http://127.0.0.1:9/picture.png')->fetchPublicUrlContent())
        ->toThrow(PrismUrlRefused::class);
    Http::assertNothingSent();
});

it('treats a deadline wrapped in another failure as final', function (): void {
    $deadline = new PrismStreamDeadlineExceededException(10, 11);

    expect(StreamDeadline::isFinal(new RuntimeException('wrapped', 0, $deadline)))->toBeTrue()
        ->and(StreamDeadline::isFinal(new RuntimeException('other', 0, new RuntimeException('cause'))))->toBeFalse();
});

it('sends a guarded fetch through curl even when Guzzle would choose another handler', function (): void {
    allowLoopbackFetch();
    $server = startFollowupServer('trickleheaders');
    config()->set('prism.stream_deadline', 1);
    // A default handler that is not curl, as an app or a missing curl_multi
    // could make Guzzle choose.
    Utils::setDefaultHandlerFactory(fn (): callable => new StreamHandler);
    $started = hrtime(true);
    $caught = null;
    try {
        Image::fromUrl($server['url'])->fetchPublicUrlContent();
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        Utils::setDefaultHandlerFactory(null);
        ($server['stop'])();
    }

    // Only curl bounds trickled headers in total.
    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(3.0);
})->skip(! method_exists(Utils::class, 'setDefaultHandlerFactory'), 'Guzzle 7 has no default handler factory to override.');

it('sends each guarded fetch request through curl, on every Guzzle major', function (): void {
    allowLoopbackFetch();
    $server = startFollowupServer('ok');
    try {
        $response = (new LoopbackImage(url: $server['url']))->requestOnce($server['url'], StreamDeadline::now(), 1024);
    } finally {
        ($server['stop'])();
    }

    // Only Guzzle's curl handler reports curl_getinfo() as the handler stats.
    expect($response->status())->toBe(200)
        ->and($response->handlerStats())->toHaveKey('total_time')
        ->and($response->handlerStats())->toHaveKey('primary_ip');
});

it('lets a stricter client timeout than the deadline bound the fetch', function (): void {
    // The deadline leaves 30 s; the client allows 1 s. The client wins.
    config()->set('prism.stream_deadline', 30);
    allowLoopbackFetch(['idleLimitSeconds' => 30, 'clientTimeout' => 1]);
    $server = startFollowupServer('trickleheaders');
    $started = hrtime(true);
    $caught = null;
    try {
        Image::fromUrl($server['url'])->fetchPublicUrlContent();
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ($server['stop'])();
    }

    expect($caught)->toBeInstanceOf(PrismException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0 + 3.0);
});

it('never leaves the guarded fetch without a total timeout', function (?float $remaining, ?float $clientTimeout, float $expected): void {
    expect(LoopbackImage::totalTimeoutFor($remaining, $clientTimeout))->toBe($expected);
})->with([
    // The deadline off and no client timeout (Guzzle reads 0 as none): 300 s.
    'deadline off, no client timeout' => [null, null, 300.0],
    'deadline off, client timeout' => [null, 30.0, 30.0],
    'deadline on, no client timeout' => [5.0, null, 5.01],
    'deadline on, stricter client timeout' => [5.0, 2.0, 2.0],
    'deadline on, looser client timeout' => [5.0, 30.0, 5.01],
]);

it('stops a guarded fetch at its byte cap by the decoded size, not the size on the wire', function (): void {
    if (! function_exists('gzencode')) {
        $this->markTestSkipped('zlib is needed to build the compressed body.');
    }

    // About 4 KB on the wire, so the declared Content-Length passes the 1 MiB
    // cap; 4 MiB once curl decodes it.
    [$caught] = fetchOverLoopback('gzipbomb', maxBytes: 1024 * 1024);

    expect($caught)->toBeInstanceOf(PrismUrlRefused::class, $caught ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->code())->toBe('media_too_large');
});
