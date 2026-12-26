<?php

declare(strict_types=1);

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Streaming\DeadlineStream;
use Prism\Prism\Streaming\StreamDeadline;
use Psr\Http\Message\RequestInterface;

/*
 * G-421: the stream deadline against the REAL installed HTTP handler (Guzzle's
 * StreamHandler), not a fake. Each test starts one synthetic server on a
 * loopback port (tests/Fixtures/stream-deadline-server.php). Tests\TestCase
 * refuses every request that is not to loopback, and this file asserts that
 * every request it makes is to 127.0.0.1.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::allowStrayRequests(['http://127.0.0.1*']);
});

/**
 * Start the server in $mode, request it through the deadline middleware and
 * read until something stops the read.
 *
 * @return array{caught: ?Throwable, seconds: float, waited: float, url: string} waited: the time the HTTP handler took to answer or fail
 */
function readLoopbackStream(string $mode, float $deadline, float $timeout): array
{
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prism-deadline-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/../Fixtures/stream-deadline-server.php', $folder, $mode],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes,
    );

    try {
        $readyAt = microtime(true) + 10;
        while (! is_file($folder.'/ready.json') && microtime(true) < $readyAt) {
            usleep(20_000);
        }
        $url = json_decode((string) file_get_contents($folder.'/ready.json'), true, flags: JSON_THROW_ON_ERROR)['url'];
        expect($url)->toStartWith('http://127.0.0.1:');

        $started = hrtime(true);
        $caught = null;
        $waited = INF;
        // Runs inside the deadline middleware, so it ends before the deadline is checked.
        $measure = function (callable $handler) use (&$waited): callable {
            return function (RequestInterface $request, array $options) use ($handler, &$waited): PromiseInterface {
                $sent = hrtime(true);

                try {
                    return $handler($request, $options);
                } finally {
                    $waited = (hrtime(true) - $sent) / 1e9;
                }
            };
        };

        try {
            $response = Http::withMiddleware(StreamDeadline::middleware())
                ->withMiddleware($measure)
                ->withOptions(['stream' => true, 'timeout' => $timeout, StreamDeadline::OPTION => $deadline])
                ->get($url);
            $body = $response->toPsrResponse()->getBody();

            while (! $body->eof()) {
                $body->read(64);
            }
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        return ['caught' => $caught, 'seconds' => (hrtime(true) - $started) / 1e9, 'waited' => $waited, 'url' => $url];
    } finally {
        proc_terminate($process);
        proc_close($process);
        @unlink($folder.'/ready.json');
        @rmdir($folder);
    }
}

it('ends a trickling stream at its deadline on the real handler', function (): void {
    $result = readLoopbackStream('trickle', deadline: 0.5, timeout: 5);

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class, describeFailure($result['caught']))
        ->and($result['seconds'])->toBeGreaterThanOrEqual(0.5)
        // One 50 ms keep-alive late at most, plus scheduling slack.
        ->and($result['seconds'])->toBeLessThan(1.5);
});

it('ends a stream that stalls after its headers within the deadline plus one rounded read timeout on the real handler', function (): void {
    // timeout is 5 s: without the lowered read timeout, the stalled read would
    // wait for that long (or, with no read timeout at all, for the server's 20 s).
    $result = readLoopbackStream('stall', deadline: 0.5, timeout: 5);

    // The stalled read times out at the lowered read timeout, after the
    // deadline, and that is reported as the deadline. Depending on PHP and
    // Guzzle, the timed-out read either throws (kept as the previous
    // exception) or returns nothing (no previous); both end here.
    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class, describeFailure($result['caught']))
        ->and($result['seconds'])->toBeGreaterThanOrEqual(0.5)
        // The deadline (0.5 s), then one read timeout rounded up to 1 s, plus slack.
        ->and($result['seconds'])->toBeLessThan(0.5 + 1.0 + 0.75);
});

/** What stopped the read, for a failure message: class, message and the chain. */
function describeFailure(?Throwable $caught): string
{
    $parts = [];
    for ($e = $caught; $e instanceof Throwable; $e = $e->getPrevious()) {
        $parts[] = $e::class.': '.$e->getMessage();
    }

    return $parts === [] ? 'nothing was thrown' : implode(' <- ', $parts);
}

it('ends a request whose server never sends headers at the deadline on the real handler', function (): void {
    // timeout is 5 s; the deadline lowers it to 0.5 s, and a request that
    // fails after the deadline is reported as the deadline.
    $result = readLoopbackStream('silent', deadline: 0.5, timeout: 5);
    $caught = $result['caught'];

    // Windows can end that wait a few milliseconds early. The deadline has not
    // passed then, and the client's own timeout is what comes out.
    if ($caught instanceof ConnectionException && $result['waited'] <= 0.5) {
        expect([get_debug_type($caught->getPrevious()), $caught->getMessage()])->toBe(ClientInterface::MAJOR_VERSION < 8
            ? [ConnectException::class, 'Connection refused for URI '.$result['url']]
            : [NetworkTimeoutException::class, 'Timed out while receiving the response headers']);
    } else {
        expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class, describeFailure($caught));
    }

    expect($result['seconds'])->toBeGreaterThanOrEqual(0.45)
        ->and($result['seconds'])->toBeLessThan(0.5 + 0.75);
});

it('carries one deadline across same-origin redirects the client follows on the real handler', function (): void {
    // Two redirect hops take 0.4 s each before the final stream starts. With
    // one deadline for the whole request, the stream ends about 1 s after it
    // was sent, not 1 s after the last hop.
    $result = readLoopbackStream('redirect', deadline: 1.0, timeout: 5);

    expect($result['caught'])->toBeInstanceOf(PrismStreamDeadlineExceededException::class, describeFailure($result['caught']))
        ->and($result['caught']->elapsedSeconds)->toBeGreaterThan(1.0)
        ->and($result['seconds'])->toBeGreaterThanOrEqual(1.0)
        ->and($result['seconds'])->toBeLessThan(1.5);
});

it('closes a 300 or 305 redirect body only where the installed Guzzle follows it, on the real handler', function (string $mode): void {
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prism-deadline-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/../Fixtures/stream-deadline-server.php', $folder, $mode],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes,
    );
    $hopClosed = function () use ($folder): bool {
        $until = microtime(true) + 3;
        while (! is_file($folder.'/hop-closed.txt') && microtime(true) < $until) {
            usleep(20_000);
        }

        return is_file($folder.'/hop-closed.txt');
    };

    try {
        $readyAt = microtime(true) + 10;
        while (! is_file($folder.'/ready.json') && microtime(true) < $readyAt) {
            usleep(20_000);
        }
        $url = json_decode((string) file_get_contents($folder.'/ready.json'), true, flags: JSON_THROW_ON_ERROR)['url'];
        expect($url)->toStartWith('http://127.0.0.1:');

        $response = Http::withMiddleware(StreamDeadline::middleware())
            ->withOptions(['stream' => true, 'timeout' => 5, StreamDeadline::OPTION => 1.0])
            ->get($url);
        $body = $response->toPsrResponse()->getBody();

        if (ClientInterface::MAJOR_VERSION < 8) {
            // Guzzle 7 follows any 3xx with a Location: the hop's body was
            // closed (the server could only serve /final after that).
            expect($response->status())->toBe(200)
                ->and($hopClosed())->toBeTrue()
                ->and($body)->toBeInstanceOf(DeadlineStream::class);
        } else {
            // Guzzle 8 does not follow a 300 or 305: the response is the
            // caller's, wrapped by the deadline and left open to read.
            expect($response->status())->toBe($mode === 'status300' ? 300 : 305)
                ->and($body)->toBeInstanceOf(DeadlineStream::class)
                ->and($body->read(8))->toBe('xxxxxxxx')
                ->and(is_file($folder.'/hop-closed.txt'))->toBeFalse();
            $body->close();
            expect($hopClosed())->toBeTrue();
        }
    } finally {
        proc_terminate($process);
        proc_close($process);
        @unlink($folder.'/ready.json');
        @unlink($folder.'/hop-closed.txt');
        @rmdir($folder);
    }
})->with(['status300', 'status305']);
