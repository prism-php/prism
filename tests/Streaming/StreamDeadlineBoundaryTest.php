<?php

declare(strict_types=1);

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Batch\GetBatchResultsRequest;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\DeadlineStream;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\ValueObjects\Media\Image;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestDoubles\EndlessStream;
use Tests\TestDoubles\NeverStream;

/*
 * G-421: the stream deadline at its boundaries — the decorator itself, the
 * middleware's options, the test seam, and the streamed downloads that are
 * not generation streams. Tests\TestCase refuses every unfaked request, and
 * every request here is answered by Http::fake, so nothing reaches the network.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

afterEach(function (): void {
    StreamDeadline::useClock(null);
});

/** A deadline of $seconds started at fake time 0, on a clock the test moves. */
function deadlineAt(float $seconds, float &$now): StreamDeadline
{
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });

    return StreamDeadline::fromOptions([StreamDeadline::OPTION => $seconds]);
}

it('discards a read that crosses the deadline and closes the stream', function (): void {
    // Each line takes six fake seconds to arrive; the deadline is ten.
    $inner = new EndlessStream("late\n", secondsPerLine: 6.0);
    StreamDeadline::useClock(fn (): float => $inner->now);
    $stream = new DeadlineStream($inner, StreamDeadline::fromOptions([StreamDeadline::OPTION => 10]));

    expect($stream->read(5))->toBe("late\n");

    // The second line returns at twelve seconds: past the deadline.
    $returned = null;
    $caught = null;
    try {
        $returned = $stream->read(5);
    } catch (PrismStreamDeadlineExceededException $exception) {
        $caught = $exception;
    }

    expect($returned)->toBeNull()
        ->and($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->elapsedSeconds)->toBe(12.0)
        ->and($inner->closed)->toBeTrue()
        // Every later read refuses too, without touching the closed stream.
        ->and(fn (): string => $stream->read(1))->toThrow(PrismStreamDeadlineExceededException::class);
});

it('bounds getContents and string conversion, which read through the deadline', function (): void {
    $now = 0.0;
    $deadline = deadlineAt(5, $now);
    $inner = new EndlessStream("line\n");
    StreamDeadline::useClock(fn (): float => $inner->now);

    expect(fn (): string => (new DeadlineStream($inner, $deadline))->getContents())
        ->toThrow(PrismStreamDeadlineExceededException::class)
        ->and($inner->hitSafetyCap)->toBeFalse();
});

it('refuses to detach, which would hand out a resource the deadline cannot see', function (): void {
    $now = 0.0;
    $inner = Utils::streamFor('body');
    $stream = new DeadlineStream($inner, deadlineAt(5, $now));

    expect(fn () => $stream->detach())->toThrow(PrismException::class, 'cannot be detached')
        ->and($inner->read(4))->toBe('body');
});

it('lowers a longer or missing per-read timeout to the deadline, and leaves the rest alone', function (array $options, array $expected): void {
    $seen = null;
    $handler = function (RequestInterface $request, array $options) use (&$seen): PromiseInterface {
        $seen = $options;

        return Create::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    StreamDeadline::middleware()($handler)(new Request('POST', 'https://offline.invalid'), $options)->wait();

    foreach ($expected as $key => $value) {
        expect($seen[$key] ?? null)->toBe($value);
    }
})->with([
    // An unset or non-positive read_timeout becomes min(deadline, timeout, or
    // Guzzle 8's 60 s idle default when there is no timeout).
    'timeout above the deadline' => [['stream' => true, 'timeout' => 600, StreamDeadline::OPTION => 60], ['timeout' => 60.0, 'read_timeout' => 60.0]],
    'timeout below the deadline' => [['stream' => true, 'timeout' => 30, StreamDeadline::OPTION => 60], ['timeout' => 30, 'read_timeout' => 30.0]],
    'no timeout' => [['stream' => true, 'timeout' => 0, StreamDeadline::OPTION => 60], ['timeout' => 60.0, 'read_timeout' => 60.0]],
    'timeout unset' => [['stream' => true, StreamDeadline::OPTION => 60], ['timeout' => 60.0, 'read_timeout' => 60.0]],
    'long deadline, timeout unset' => [['stream' => true, StreamDeadline::OPTION => 300], ['timeout' => 300.0, 'read_timeout' => 60.0]],
    // A read_timeout Prism sets is rounded up to whole seconds: Guzzle 7
    // scales the fraction of a read_timeout ten times too short.
    'short deadline' => [['stream' => true, 'timeout' => 5, StreamDeadline::OPTION => 0.5], ['timeout' => 0.5, 'read_timeout' => 1.0]],
    'fractional deadline' => [['stream' => true, 'timeout' => 30, StreamDeadline::OPTION => 2.5], ['timeout' => 2.5, 'read_timeout' => 3.0]],
    'fractional timeout' => [['stream' => true, 'timeout' => 7.2, StreamDeadline::OPTION => 60], ['timeout' => 7.2, 'read_timeout' => 8.0]],
    'fractional read_timeout above the deadline' => [['stream' => true, 'timeout' => 30, 'read_timeout' => 90, StreamDeadline::OPTION => 45.5], ['read_timeout' => 46.0]],
    'read_timeout above the deadline' => [['stream' => true, 'timeout' => 30, 'read_timeout' => 900, StreamDeadline::OPTION => 60], ['read_timeout' => 60.0]],
    'read_timeout below the deadline' => [['stream' => true, 'timeout' => 30, 'read_timeout' => 20, StreamDeadline::OPTION => 60], ['read_timeout' => 20]],
    'read_timeout zero' => [['stream' => true, 'timeout' => 30, 'read_timeout' => 0, StreamDeadline::OPTION => 60], ['read_timeout' => 30.0]],
    'read_timeout negative' => [['stream' => true, 'timeout' => 30, 'read_timeout' => -1, StreamDeadline::OPTION => 60], ['read_timeout' => 30.0]],
    'deadline off' => [['stream' => true, 'timeout' => 600, StreamDeadline::OPTION => 0], ['timeout' => 600, 'read_timeout' => null]],
    'not streamed' => [['timeout' => 600, StreamDeadline::OPTION => 60], ['timeout' => 600, 'read_timeout' => null]],
]);

it('reports a read that fails after the deadline as the deadline, keeping the failure as previous', function (): void {
    $inner = new class extends NeverStream
    {
        public float $now = 0.0;

        public bool $closed = false;

        public function read(int $length): string
        {
            $this->now = 2.0;

            throw new RuntimeException('Unable to read from stream: timed out');
        }

        public function close(): void
        {
            $this->closed = true;
        }
    };
    StreamDeadline::useClock(fn (): float => $inner->now);
    $stream = new DeadlineStream($inner, StreamDeadline::fromOptions([StreamDeadline::OPTION => 1]));

    $caught = null;
    try {
        $stream->read(1);
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->getPrevious())->toBeInstanceOf(RuntimeException::class)
        ->and($inner->closed)->toBeTrue();
});

it('keeps a read failure before the deadline as it is', function (): void {
    $inner = new class extends NeverStream
    {
        public function read(int $length): string
        {
            throw new RuntimeException('connection reset');
        }
    };
    StreamDeadline::useClock(fn (): float => 0.5);
    $stream = new DeadlineStream($inner, StreamDeadline::fromOptions([StreamDeadline::OPTION => 1]));

    expect(fn (): string => $stream->read(1))->toThrow(RuntimeException::class, 'connection reset');
});

it('closes the body of every redirect hop in a guarded media fetch', function (): void {
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'media.example' ? ['93.184.216.34'] : [];
        }
    });
    $hop = new EndlessStream("redirect body\n");
    Http::fake(['media.example/*' => Http::sequence()
        ->pushResponse(Create::promiseFor(new Psr7Response(302, ['Location' => '/final.png'], $hop)))
        ->push((string) file_get_contents(__DIR__.'/../Fixtures/diamond.png'), 200)]);

    Image::fromUrl('https://media.example/start.png')->fetchPublicUrlContent();

    expect($hop->closed)->toBeTrue();
});

/** A body whose read fails, after the deadline, with a message naming a signed URL. */
function signedUrlFailureBody(): NeverStream
{
    $body = new class extends NeverStream
    {
        public float $now = 0.0;

        public function read(int $length): string
        {
            $this->now = 1000.0;

            throw new RuntimeException('Unable to read from https://cdn.example/clip?X-Amz-Signature=secret-signature');
        }
    };
    StreamDeadline::useClock(fn (): float => $body->now);

    return $body;
}

it('drops the transport failure from a Replicate download deadline, so no signed URL rides along', function (): void {
    config()->set('prism.providers.replicate.api_key', 'fake-key');
    $body = signedUrlFailureBody();
    Http::fake([
        'https://api.replicate.com/v1/predictions' => Http::response(['id' => 'p1', 'status' => 'succeeded', 'output' => 'https://replicate.delivery/clip'], 201),
        'replicate.delivery/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, [], $body)),
    ]);

    $caught = null;
    try {
        Prism::audio()->using('replicate', 'owned/tts')->withInput('Hello')->withVoice('v')->asAudio();
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->getPrevious())->toBeNull()
        ->and(json_encode($caught))->not->toContain('secret-signature');
});

it('drops the transport failure from a guarded media fetch deadline, so no signed URL rides along', function (): void {
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'media.example' ? ['93.184.216.34'] : [];
        }
    });
    $body = signedUrlFailureBody();
    Http::fake(['media.example/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, [], $body))]);

    $caught = null;
    try {
        Image::fromUrl('https://media.example/picture.png')->fetchPublicUrlContent();
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->getPrevious())->toBeNull();
});

it('refuses the clock seam outside unit tests', function (): void {
    $env = app()['env'];
    app()['env'] = 'production';

    try {
        expect(fn () => StreamDeadline::useClock(fn (): float => 0.0))->toThrow(LogicException::class);
        // Restoring the real clock is always allowed.
        StreamDeadline::useClock(null);
    } finally {
        app()['env'] = $env;
    }
});

it('bounds an Anthropic batch-results download with an endless body', function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    config()->set('prism.stream_deadline', 30);
    $body = new EndlessStream("\n", secondsPerLine: 0.001, safetyLines: 5_000_000);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'application/x-jsonl'], $body)));

    expect(fn (): array => Prism::provider('anthropic')->getBatchResults(new GetBatchResultsRequest('msgbatch_1')))
        ->toThrow(PrismStreamDeadlineExceededException::class)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue();
});

it('bounds a Replicate output download with an endless body', function (): void {
    config()->set('prism.providers.replicate.api_key', 'fake-key');
    config()->set('prism.stream_deadline', 30);
    $body = new EndlessStream("x\n", secondsPerLine: 0.001, safetyLines: 5_000_000);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake([
        'https://api.replicate.com/v1/predictions' => Http::response(['id' => 'p1', 'status' => 'succeeded', 'output' => 'https://replicate.delivery/clip'], 201),
        'replicate.delivery/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, [], $body)),
    ]);

    expect(fn () => Prism::audio()->using('replicate', 'owned/tts')->withInput('Hello')->withVoice('v')->asAudio())
        ->toThrow(PrismStreamDeadlineExceededException::class)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue();
});

it('applies a per-request stream_deadline to a Replicate output download, and nothing else from the request', function (): void {
    config()->set('prism.providers.replicate.api_key', 'fake-key');
    $body = new EndlessStream("x\n", secondsPerLine: 0.001, safetyLines: 5_000_000);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake([
        'https://api.replicate.com/v1/predictions' => Http::response(['id' => 'p1', 'status' => 'succeeded', 'output' => 'https://replicate.delivery/clip'], 201),
        'replicate.delivery/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, [], $body)),
    ]);

    $caught = null;
    try {
        Prism::audio()->using('replicate', 'owned/tts')->withInput('Hello')->withVoice('v')
            ->withClientOptions([StreamDeadline::OPTION => 10, 'headers' => ['X-Api-Only' => 'secret']])
            ->asAudio();
    } catch (PrismStreamDeadlineExceededException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->deadlineSeconds)->toBe(10.0);
    Http::assertSent(fn (Illuminate\Http\Client\Request $request): bool => str_contains($request->url(), 'replicate.delivery')
        && ! $request->hasHeader('X-Api-Only')
        && ! $request->hasHeader('Authorization'));
});

it('bounds a guarded media fetch with an endless body', function (): void {
    config()->set('prism.stream_deadline', 30);
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'media.example' ? ['93.184.216.34'] : [];
        }
    });
    $body = new EndlessStream(str_repeat('x', 63)."\n", secondsPerLine: 0.001, safetyLines: 5_000_000);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake(['media.example/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, [], $body))]);

    expect(fn (): Image => Image::fromUrl('https://media.example/picture.png')->fetchPublicUrlContent(maxBytes: 64 * 1024 * 1024))
        ->toThrow(PrismStreamDeadlineExceededException::class)
        ->and($body->hitSafetyCap)->toBeFalse()
        ->and($body->closed)->toBeTrue();
});

/** Call the middleware once with $options and a handler answering $response. */
function throughMiddleware(array $options, Psr7Response $response): ResponseInterface
{
    $handler = fn (RequestInterface $request, array $options): PromiseInterface => Create::promiseFor($response);

    return StreamDeadline::middleware()($handler)(new Request('GET', 'https://offline.invalid/a'), $options)->wait();
}

it('closes the body of a redirect the client will follow, and wraps one it will not', function (array $options, int $status, bool $closed): void {
    $body = new EndlessStream("x\n");

    throughMiddleware(['stream' => true, StreamDeadline::OPTION => 60, ...$options], new Psr7Response($status, ['Location' => '/b'], $body));

    expect($body->closed)->toBe($closed);
})->with([
    'followed 302' => [['allow_redirects' => true], 302, true],
    'followed 307' => [['allow_redirects' => ['max' => 5]], 307, true],
    'redirects off' => [['allow_redirects' => false], 302, false],
    'on_redirect callback reads it' => [['allow_redirects' => ['max' => 5, 'on_redirect' => fn (): null => null]], 302, false],
    'not a redirect' => [['allow_redirects' => true], 200, false],
    // Guzzle 7 follows any 3xx with a Location; Guzzle 8 does not follow a 304.
    '304 by the installed major' => [['allow_redirects' => true], 304, ClientInterface::MAJOR_VERSION < 8],
]);

it('gives every redirect hop of one send the deadline that started with the first', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    // Laravel creates one on_stats closure per send; Guzzle passes it to each hop.
    $options = ['stream' => true, StreamDeadline::OPTION => 10, 'allow_redirects' => true, 'on_stats' => function (): void {}];

    throughMiddleware($options, new Psr7Response(302, ['Location' => '/b']));
    $now = 8.0;
    $final = throughMiddleware($options, new Psr7Response(200, [], new EndlessStream("x\n", secondsPerLine: 0.0)));

    $now = 10.5;
    expect(fn (): string => $final->getBody()->read(1))->toThrow(PrismStreamDeadlineExceededException::class);

    // A new send (a new closure) starts its own deadline.
    $fresh = throughMiddleware([...$options, 'on_stats' => function (): void {}], new Psr7Response(200, [], new EndlessStream("x\n", secondsPerLine: 0.0)));
    expect($fresh->getBody()->read(1))->toBe('x');
});

it('refuses to send a hop that would start past the deadline', function (): void {
    $now = 20.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $sent = false;
    $handler = function () use (&$sent): PromiseInterface {
        $sent = true;

        return Create::promiseFor(new Psr7Response(200));
    };

    expect(fn () => StreamDeadline::middleware()($handler)(new Request('GET', 'https://offline.invalid'), ['stream' => true, StreamDeadline::OPTION => 10, StreamDeadline::STARTED_AT_OPTION => 5.0]))
        ->toThrow(PrismStreamDeadlineExceededException::class)
        ->and($sent)->toBeFalse();
});

it('ignores a deadline start later than now', function (): void {
    StreamDeadline::useClock(fn (): float => 100.0);

    $deadline = StreamDeadline::fromOptions([StreamDeadline::OPTION => 10], 1_000_000.0);

    expect($deadline->elapsed())->toBe(0.0);
    StreamDeadline::useClock(fn (): float => 111.0);
    expect(fn () => $deadline->enforce())->toThrow(PrismStreamDeadlineExceededException::class);
});

it('carries one deadline across the redirect hops of a guarded media fetch', function (): void {
    config()->set('prism.stream_deadline', 30);
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'media.example' ? ['93.184.216.34'] : [];
        }
    });
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    // Each redirect hop takes 20 s to answer.
    $hop = function (string $next) use (&$now): PromiseInterface {
        $now += 20.0;

        return Create::promiseFor(new Psr7Response(302, ['Location' => $next]));
    };
    Http::fake([
        'media.example/a.png' => fn (): PromiseInterface => $hop('/b.png'),
        'media.example/b.png' => fn (): PromiseInterface => $hop('/c.png'),
        'media.example/c.png' => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/diamond.png')),
    ]);

    expect(fn (): Image => Image::fromUrl('https://media.example/a.png')->fetchPublicUrlContent())
        ->toThrow(PrismStreamDeadlineExceededException::class);
    Http::assertNotSent(fn (Illuminate\Http\Client\Request $request): bool => str_ends_with($request->url(), '/c.png'));
});

it('drops the transport failure on the legacy Replicate stream host only', function (string $streamUrl, bool $kept): void {
    config()->set('prism.providers.replicate.api_key', 'fake-key');
    $body = signedUrlFailureBody();
    Http::fake([
        'api.replicate.com/v1/predictions' => Http::response(['id' => 'p1', 'status' => 'starting', 'urls' => ['stream' => $streamUrl]], 201),
        parse_url($streamUrl, PHP_URL_HOST).'/*' => fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body)),
    ]);

    $caught = null;
    try {
        foreach (Prism::text()->using('replicate', 'meta/meta-llama-3-8b-instruct')->withPrompt('hi')->asStream() as $event) {
            // Drain.
        }
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($caught->getPrevious() instanceof Throwable)->toBe($kept);
})->with([
    'legacy host' => ['https://stream.replicate.com/v1/files/abc', false],
    'current host' => ['https://streaming.api.replicate.com/v1/streams/abc', true],
]);

it('closes a followed redirect by the rule of the installed Guzzle major', function (int $major, int $status, bool $followed): void {
    expect(StreamDeadline::followsRedirect($status, true, ['allow_redirects' => true], $major))->toBe($followed)
        ->and(StreamDeadline::followsRedirect($status, false, ['allow_redirects' => true], $major))->toBeFalse()
        ->and(StreamDeadline::followsRedirect($status, true, ['allow_redirects' => false], $major))->toBeFalse();
})->with([
    'Guzzle 8, 302' => [8, 302, true],
    'Guzzle 8, 308' => [8, 308, true],
    'Guzzle 8, 300' => [8, 300, false],
    'Guzzle 8, 304' => [8, 304, false],
    // Guzzle 7 follows any 3xx with a Location.
    'Guzzle 7, 302' => [7, 302, true],
    'Guzzle 7, 300' => [7, 300, true],
    'Guzzle 7, 304' => [7, 304, true],
    'Guzzle 7, 399' => [7, 399, true],
    'Guzzle 7, 200' => [7, 200, false],
]);

it('drops the transport failure when a guarded media fetch fails waiting for headers after the deadline', function (bool $synchronous): void {
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'media.example' ? ['93.184.216.34'] : [];
        }
    });
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['media.example/*' => function () use (&$now, $synchronous): PromiseInterface {
        $now = 1000.0;
        $failure = new RuntimeException('Connection to https://media.example/picture.png?X-Amz-Signature=secret-signature timed out');
        if ($synchronous) {
            throw $failure;
        }

        return Create::rejectionFor($failure);
    }]);

    $caught = null;
    try {
        Image::fromUrl('https://media.example/picture.png')->fetchPublicUrlContent();
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class, $caught instanceof Throwable ? $caught::class.': '.$caught->getMessage() : 'nothing thrown')
        ->and($caught->getPrevious())->toBeNull();
})->with(['rejected promise' => false, 'thrown synchronously' => true]);

it('lets a batch-results download set its own stream deadline', function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    $body = new EndlessStream("\n", secondsPerLine: 0.01, safetyLines: 5_000_000);
    StreamDeadline::useClock(fn (): float => $body->now);
    Http::fake(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'application/x-jsonl'], $body)));

    $caught = null;
    try {
        Prism::batch()->using('anthropic')->withClientOptions([StreamDeadline::OPTION => 1800])->getResults('msgbatch_1');
    } catch (PrismStreamDeadlineExceededException $exception) {
        $caught = $exception;
    }

    expect($caught?->deadlineSeconds)->toBe(1800.0);
});

it('treats an empty redirect max as redirects off, as Guzzle does', function (mixed $max, bool $followed): void {
    foreach ([7, 8] as $major) {
        expect(StreamDeadline::followsRedirect(302, true, ['allow_redirects' => ['max' => $max]], $major))->toBe($followed);
    }
})->with([
    'max 0' => [0, false],
    'max null' => [null, false],
    'max false' => [false, false],
    'max 5' => [5, true],
]);

it('follows with Guzzle\'s default max when allow_redirects names no max', function (): void {
    expect(StreamDeadline::followsRedirect(302, true, ['allow_redirects' => ['strict' => true]], 8))->toBeTrue();
});
