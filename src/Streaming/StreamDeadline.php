<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use LogicException;
use Prism\Prism\Exceptions\PrismCachedContentRefusedException;
use Prism\Prism\Exceptions\PrismInvalidStreamDeadlineException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Support\CachedContentScope;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * The total wall-clock deadline of one streamed request: from the moment the
 * request is sent to the moment its body has been read to the end.
 *
 * The client `timeout` is not a total limit on a streamed body, so a reply
 * that keeps arriving (text deltas, or keep-alive pings a handler drops
 * without yielding) was never bounded at all. The deadline is:
 *
 * - the `stream_deadline` client option, in seconds, when a request sets it;
 * - otherwise the `prism.stream_deadline` config value (env
 *   `PRISM_STREAM_DEADLINE`), 300 seconds by default; an empty value is
 *   unset;
 * - raised to a longer `timeout` the caller set for the request (not the
 *   `prism.request_timeout` default every provider client starts with);
 * - turned off by `0` as the option or the config value.
 *
 * Every read of the body checks it, before and after the read, so lines a
 * handler drops are checked as well. Past the deadline the body is closed and
 * PrismStreamDeadlineExceededException is thrown; nothing read after the
 * deadline is returned, and a read that fails after the deadline is reported
 * as the deadline.
 *
 * The checks run when a read returns, so a connection that sends nothing at
 * all is bounded by the client's own limits: `timeout`, which limits each
 * wait while connecting and receiving the response headers, not their total
 * (on Guzzle 7 it also limits each read), and `read_timeout`, which limits
 * each read of the body.
 * The middleware lowers both to the deadline (see boundReadTimeouts()), so a
 * silent connection ends within at most twice the deadline, plus up to a
 * second of rounding.
 */
class StreamDeadline
{
    /** The client option that sets the deadline explicitly, in seconds. */
    public const OPTION = 'stream_deadline';

    /**
     * The client option on which a provider client records the
     * `prism.request_timeout` default it started with, so a `timeout` the
     * caller set can be told apart from it.
     *
     * @internal
     */
    public const DEFAULT_TIMEOUT_OPTION = 'prism_default_timeout';

    /**
     * The client option carrying when a request's deadline started, for code
     * that sends the parts of one request (for example redirect hops it
     * follows itself) as separate requests and wants one deadline across
     * them; a later value than now is ignored. Prism's own media fetch bounds
     * its hops through its sink and timeout instead.
     *
     * @internal
     */
    public const STARTED_AT_OPTION = 'prism_stream_started_at';

    /** The deadline when neither the request nor the config sets one. */
    public const DEFAULT_SECONDS = 300;

    /** The shortest deadline accepted, in seconds. */
    public const MINIMUM_SECONDS = 0.001;

    /** The longest deadline accepted, in seconds (one day). */
    public const MAXIMUM_SECONDS = 86400;

    /** Guzzle 8's idle read timeout when `read_timeout` is not set. */
    protected const DEFAULT_READ_TIMEOUT = 60.0;

    private static ?Closure $clock = null;

    /**
     * When each in-flight transfer's deadline started, keyed by the
     * `on_stats` closure Laravel creates for every send. Guzzle passes the
     * same options, and so the same closure, to every redirect hop it
     * follows, so the hops share one deadline. Entries go when the send does.
     *
     * @var WeakMap<Closure, float>|null
     */
    private static ?WeakMap $transfers = null;

    protected function __construct(
        public readonly float $seconds,
        private readonly float $startedAt,
    ) {}

    /**
     * HTTP client middleware: bounds every streamed request (`stream =>
     * true`) by its deadline, from sending it, across any redirects the client
     * follows, to the end of the body. Other requests pass through.
     */
    public static function middleware(): callable
    {
        return static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler) {
            // Started before the request is sent, so the time to the response
            // headers, and any earlier redirect hops, count towards it.
            $deadline = empty($options['stream']) ? null : self::fromOptions($options, self::transferStart($options));

            if (! $deadline instanceof self) {
                return $handler($request, $options);
            }

            // A request that would start past the deadline is not sent.
            $deadline->enforce();

            try {
                $promise = $handler($request, self::boundReadTimeouts($options, $deadline->seconds));
            } catch (Throwable $failure) {
                // A handler that fails synchronously after the deadline
                // failed because of it, as a rejected one does below.
                $deadline->enforce(null, $failure);

                throw $failure;
            }

            return $promise->then(
                static function (ResponseInterface $response) use ($deadline, $options): ResponseInterface {
                    // A redirect the client is about to follow: its body is
                    // never read, so its connection is released now.
                    if (self::followsRedirect($response->getStatusCode(), $response->hasHeader('Location'), $options, self::guzzleMajorVersion())) {
                        $response->getBody()->close();

                        return $response;
                    }

                    return $response->withBody(new DeadlineStream($response->getBody(), $deadline));
                },
                static function (mixed $reason) use ($deadline): never {
                    // A request that failed after the deadline (typically the
                    // timeout waiting for headers) failed because of it.
                    if ($reason instanceof Throwable) {
                        $deadline->enforce(null, $reason);

                        throw $reason;
                    }

                    throw new RuntimeException('The HTTP request was rejected with a '.get_debug_type($reason).'.');
                }
            );
        };
    }

    /**
     * Laravel `retry()` arguments for a provider client's `withClientRetry()`
     * settings, with a passed deadline and an invalid deadline value made
     * final: neither is retried, whatever the caller's predicate says, since a
     * retry would start a new deadline and an invalid value cannot succeed.
     * Every other failure is retried as the caller's predicate (or Laravel's
     * default) decides.
     *
     * @param  array<int, mixed>  $retry
     * @return array<int, mixed>
     */
    public static function retryArguments(array $retry): array
    {
        $when = $retry[2] ?? null;

        $retry[1] ??= 0;
        $predicate = static function (mixed $exception, mixed ...$context) use ($when): bool {
            if (self::isFinal($exception)) {
                return false;
            }

            if (! is_callable($when)) {
                return true;
            }

            // The caller's callback is handed the live client, so from here
            // on no cached resource created on it is stored.
            foreach ($context as $client) {
                if ($client instanceof PendingRequest) {
                    CachedContentScope::exposed($client);
                }
            }

            return (bool) $when($exception, ...$context);
        };
        // Without a caller predicate this one runs no caller code, so a
        // cached-content scope may still derive a key for the client.
        $retry[2] = is_callable($when) ? $predicate : CachedContentScope::ownRetryPredicate($predicate);
        $retry[3] ??= true;
        ksort($retry);

        return $retry;
    }

    /** Whether a failure, or any failure it wraps, is one a retry must not repeat. */
    public static function isFinal(mixed $exception): bool
    {
        for ($failure = $exception; $failure instanceof Throwable; $failure = $failure->getPrevious()) {
            if ($failure instanceof PrismStreamDeadlineExceededException
                || $failure instanceof PrismInvalidStreamDeadlineException
                || $failure instanceof PrismCachedContentRefusedException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Start a deadline for a request with these client options, or null when
     * the deadline is turned off. $startedAt is when an earlier part of the
     * same request (a redirect hop) started it; a later value than now is
     * ignored.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function fromOptions(array $options, ?float $startedAt = null): ?self
    {
        $seconds = self::secondsFrom($options);

        if ($seconds === null) {
            return null;
        }

        $now = self::now();

        return new self($seconds, $startedAt === null ? $now : min($startedAt, $now));
    }

    /**
     * The deadline for a request with these client options, in seconds; null
     * when it is turned off.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function secondsFrom(array $options): ?float
    {
        if (array_key_exists(self::OPTION, $options) && $options[self::OPTION] !== null) {
            return self::validSeconds($options[self::OPTION], 'The stream_deadline client option');
        }

        $configured = function_exists('config') ? config('prism.stream_deadline') : null;

        // An empty PRISM_STREAM_DEADLINE is unset, not invalid.
        if ($configured === null || $configured === '') {
            $configured = self::DEFAULT_SECONDS;
        }

        $seconds = self::validSeconds($configured, 'The prism.stream_deadline config value');

        if ($seconds === null) {
            return null;
        }

        $callerTimeout = self::callerTimeout($options);

        return $callerTimeout !== null && $callerTimeout > $seconds ? min($callerTimeout, (float) self::MAXIMUM_SECONDS) : $seconds;
    }

    public function elapsed(): float
    {
        return max(0.0, self::now() - $this->startedAt);
    }

    /**
     * Throw once the deadline has passed, after calling $close to release the
     * underlying stream. $previous is a read failure the deadline replaces.
     *
     * @param  (Closure(): mixed)|null  $close
     */
    public function enforce(?Closure $close = null, ?Throwable $previous = null): void
    {
        $elapsed = $this->elapsed();

        if ($elapsed <= $this->seconds) {
            return;
        }

        if ($close instanceof Closure) {
            $close();
        }

        throw new PrismStreamDeadlineExceededException($this->seconds, $elapsed, $previous);
    }

    /**
     * Replace the monotonic clock (seconds as a float) in the package's own
     * tests. Refused outside unit tests; null restores the real clock.
     *
     * @internal
     *
     * @param  (Closure(): float)|null  $clock
     */
    public static function useClock(?Closure $clock): void
    {
        if ($clock instanceof Closure && ! (function_exists('app') && app()->runningUnitTests())) {
            throw new LogicException('StreamDeadline::useClock() is a test seam and is refused outside unit tests.');
        }

        self::$clock = $clock;
    }

    public static function now(): float
    {
        return self::$clock instanceof Closure ? (float) (self::$clock)() : hrtime(true) / 1_000_000_000;
    }

    /**
     * Whether the client will follow a redirect response, by the rule of the
     * installed Guzzle major: Guzzle 8 follows 301, 302, 303, 307 and 308,
     * Guzzle 7 any 3xx, in both cases only with a Location and when redirects
     * are allowed with a non-empty max. A response an `on_redirect` callback receives is treated as
     * not followed, so it is left open for the callback.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function followsRedirect(int $status, bool $hasLocation, array $options, int $guzzleMajor): bool
    {
        $redirects = $options['allow_redirects'] ?? false;

        if (empty($redirects) || ! $hasLocation) {
            return false;
        }

        // Guzzle fills in its default max when none is named, and follows
        // nothing when the max given is empty.
        if (is_array($redirects) && (isset($redirects['on_redirect']) || (array_key_exists('max', $redirects) && empty($redirects['max'])))) {
            return false;
        }

        return $guzzleMajor >= 8
            ? in_array($status, [301, 302, 303, 307, 308], true)
            : $status >= 300 && $status <= 399;
    }

    /**
     * The `timeout` the caller set for this request, when it differs from the
     * default the provider client recorded; null otherwise, and for a client
     * that recorded no default.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function callerTimeout(array $options): ?float
    {
        if (! array_key_exists(self::DEFAULT_TIMEOUT_OPTION, $options)) {
            return null;
        }

        $timeout = self::positive($options['timeout'] ?? null);

        return $timeout !== null && $timeout !== self::positive($options[self::DEFAULT_TIMEOUT_OPTION]) ? $timeout : null;
    }

    /**
     * When this transfer's deadline started: the STARTED_AT_OPTION a caller
     * passed, else the start recorded for this send's `on_stats` closure, else
     * null (now).
     *
     * @param  array<array-key, mixed>  $options
     */
    protected static function transferStart(array $options): ?float
    {
        $given = $options[self::STARTED_AT_OPTION] ?? null;

        if (! is_bool($given) && is_numeric($given) && is_finite((float) $given)) {
            return (float) $given;
        }

        $send = $options['on_stats'] ?? null;

        if (! $send instanceof Closure) {
            return null;
        }

        if (! self::$transfers instanceof WeakMap) {
            /** @var WeakMap<Closure, float> $transfers */
            $transfers = new WeakMap;
            self::$transfers = $transfers;
        }

        return self::$transfers[$send] ??= self::now();
    }

    /**
     * The installed Guzzle major version; 7 when it cannot be read.
     */
    protected static function guzzleMajorVersion(): int
    {
        // Read by name: the package does not depend on Guzzle directly.
        $constant = 'GuzzleHttp\\ClientInterface::MAJOR_VERSION';

        return defined($constant) ? constant($constant) : 7;
    }

    /**
     * Lower the client's own limits to the deadline, so a silent connection
     * cannot outlive it by more than one wait:
     *
     * - `timeout` (each wait while connecting and receiving the response
     *   headers, not their total; each read on Guzzle
     *   7) becomes the deadline when it is longer, zero or unset;
     * - `read_timeout` (each read of the body) becomes the deadline when it
     *   is longer, and min(deadline, timeout) when it is zero or unset, with
     *   Guzzle 8's 60-second idle default standing in for an unset timeout;
     *   either way rounded up to whole seconds.
     *
     * A stream that finishes within the deadline never waits longer than that
     * for its headers or for one read, so it is unaffected by the first rule
     * and by the lowering of a longer read_timeout. The second rule keeps an
     * unset read_timeout no longer than the request's own timeout, which on
     * Guzzle 7 already limited each read.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<array-key, mixed>
     */
    protected static function boundReadTimeouts(array $options, float $seconds): array
    {
        $timeout = self::positive($options['timeout'] ?? null);
        $readTimeout = self::positive($options['read_timeout'] ?? null);

        if ($timeout === null || $timeout > $seconds) {
            $options['timeout'] = $seconds;
        }

        // Rounded up to whole seconds: Guzzle 7 scales the fraction of a
        // read_timeout ten times too short (0.5 s would become 50 ms).
        if ($readTimeout === null) {
            $options['read_timeout'] = ceil(min($seconds, $timeout ?? self::DEFAULT_READ_TIMEOUT));
        } elseif ($readTimeout > $seconds) {
            $options['read_timeout'] = ceil($seconds);
        }

        return $options;
    }

    protected static function positive(mixed $value): ?float
    {
        return ! is_bool($value) && is_numeric($value) && is_finite((float) $value) && (float) $value > 0 ? (float) $value : null;
    }

    protected static function validSeconds(mixed $value, string $source): ?float
    {
        // "-0" is zero, like any other spelling of it.
        $invalid = is_bool($value) || ! is_numeric($value) || ! is_finite((float) $value)
            || (float) $value < 0 || ((float) $value > 0 && (float) $value < self::MINIMUM_SECONDS)
            || (float) $value > self::MAXIMUM_SECONDS;

        if ($invalid) {
            throw new PrismInvalidStreamDeadlineException($source.' must be a number of seconds from 0.001 to 86400, or zero to turn the total stream deadline off.');
        }

        return (float) $value > 0 ? (float) $value : null;
    }
}
