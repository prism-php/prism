<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use WeakMap;

/**
 * Connection errors as an app gets them: the provider's name and cURL's
 * number, and nothing of what the HTTP library wrote.
 *
 * The library's error is replaced where a request leaves Prism, by a new one
 * with no previous error, so the app's error holds no part of the URL. A retry
 * callback runs earlier and sees the library's.
 *
 * Only errors of a client Prism built are replaced: one thrown by a tool, a
 * hook or a listener that made a connection of its own is the app's.
 *
 * @internal
 */
class ConnectionErrors
{
    /** @var WeakMap<Throwable, true>|null */
    private static ?WeakMap $own = null;

    /** HTTP client middleware: remembers which failures are this client's. */
    public static function middleware(): callable
    {
        return static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler) {
            try {
                $promise = $handler($request, $options);
            } catch (Throwable $failure) {
                self::remember($failure);

                throw $failure;
            }

            return $promise->then(null, static function (mixed $reason): never {
                if ($reason instanceof Throwable) {
                    self::remember($reason);

                    throw $reason;
                }

                throw new RuntimeException('The HTTP request was rejected with a '.get_debug_type($reason).'.');
            });
        };
    }

    /**
     * @template T
     *
     * @param  string  $provider  the name the error gives, not the provider: this method's arguments are part of the error's stack trace
     * @param  Closure(): T  $send
     * @return T
     *
     * @throws ConnectionException
     */
    public static function replaceFrom(string $provider, #[SensitiveParameter] Closure $send): mixed
    {
        // An anonymous class carries the path of its file in its name.
        $provider = explode('@', $provider)[0];

        try {
            return $send();
        } catch (ConnectionException $failure) {
            $text = self::text($failure, $provider);
        } catch (PrismStreamDeadlineExceededException $failure) {
            $text = self::text($failure->getPrevious(), $provider);

            // The deadline keeps the failure that ended the wait, as cleaned.
            if ($text !== null) {
                throw (new PrismStreamDeadlineExceededException($failure->deadlineSeconds, $failure->elapsedSeconds, new ConnectionException($text)))
                    ->withStreamFailureUsage($failure->streamFailureUsage());
            }
        }

        throw $text === null ? $failure : new ConnectionException($text);
    }

    /** The text for a failure of a client Prism built, or null for any other. */
    protected static function text(?Throwable $failure, string $provider): ?string
    {
        for ($own = $failure; $own instanceof Throwable; $own = $own->getPrevious()) {
            if (! isset(self::$own[$own])) {
                continue;
            }

            // The number is all that is taken from the library's text.
            return preg_match('/^cURL error (\d{1,3}):/', $own->getMessage(), $matches) === 1
                ? sprintf('The connection to %s failed (cURL error %d).', $provider, (int) $matches[1])
                : sprintf('The connection to %s failed.', $provider);
        }

        return null;
    }

    protected static function remember(Throwable $failure): void
    {
        /** @var WeakMap<Throwable, true> $own */
        $own = self::$own ?? new WeakMap;
        $own[$failure] = true;
        self::$own = $own;
    }
}
