<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Exceptions\PrismCachedContentRefusedException;
use Psr\Http\Message\RequestInterface;

/**
 * Watches the requests a client actually sends where a derived
 * cachedContents resource is involved:
 *
 * - while a resource is being created, so the handle is stored only if every
 *   attempt went out with the credential its key names;
 * - on every later attempt that carries a derived resource, so the resource
 *   is sent only while the client still keys as it did when the resource was
 *   resolved. Any other attempt is refused before it is sent.
 *
 * Prism adds the middleware to every client it builds, before the client's
 * state is recorded, so it is part of the state CachedContentScope expects.
 * Outside a watch, and with no derived resource resolved, it does nothing.
 *
 * @internal
 */
class CachedContentSends
{
    /** Checks one sent attempt; null when nothing is being watched. */
    protected ?Closure $check = null;

    protected bool $held = true;

    protected bool $failed = false;

    protected int $sent = 0;

    /** @var array<string, Closure(): bool> derived resource name => whether it may still be sent */
    protected array $handles = [];

    /**
     * The Guzzle middleware: it sees each attempt with the options it was
     * sent with, after every other hook has run.
     */
    public function middleware(): Closure
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): mixed {
            if ($this->refuses($request)) {
                throw new PrismCachedContentRefusedException('A cached-content resource Prism derived was not sent: the client no longer has the credential or endpoint it was resolved for.');
            }

            $this->saw($request, $options);

            return $handler($request, $options);
        };
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function saw(RequestInterface $request, array $options): void
    {
        if (! $this->check instanceof Closure) {
            return;
        }

        $this->sent++;
        $passed = ($this->check)($request, $options) === true;
        $this->held = $this->held && $passed;
        $this->failed = $this->failed || ! $passed;
    }

    /**
     * Starts a watch: $check is asked about every attempt sent until finish().
     */
    public function watch(Closure $check): void
    {
        $this->check = $check;
        $this->held = true;
        $this->failed = false;
        $this->sent = 0;
    }

    /**
     * Ends the watch. True only when at least one attempt was sent and every
     * one passed the check.
     */
    public function finish(): bool
    {
        $held = $this->check instanceof Closure && $this->held && $this->sent > 0;
        $this->check = null;

        return $held;
    }

    /** Whether an attempt sent during the last watch failed its check. */
    public function failedCheck(): bool
    {
        return $this->failed;
    }

    /**
     * From now on, an attempt that carries $name is sent only while $check
     * holds.
     *
     * @param  Closure(): bool  $check
     */
    public function guard(string $name, Closure $check): void
    {
        $this->handles[$name] = $check;
    }

    protected function refuses(RequestInterface $request): bool
    {
        if ($this->handles === []) {
            return false;
        }

        foreach ($this->carried($request) as $name) {
            $check = $this->handles[$name] ?? null;

            if ($check instanceof Closure && $check() !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The guarded resource names an attempt may carry: the one its JSON body
     * references, or every guarded name when the body cannot be read.
     *
     * @return list<string>
     */
    protected function carried(RequestInterface $request): array
    {
        $body = $request->getBody();

        if (! $body->isSeekable()) {
            return array_keys($this->handles);
        }

        $position = $body->tell();
        $body->rewind();
        $contents = $body->getContents();
        $body->seek($position);

        if ($contents === '') {
            return [];
        }

        $decoded = json_decode($contents, true);

        if (! is_array($decoded)) {
            return array_keys($this->handles);
        }

        $name = $decoded['cachedContent'] ?? null;

        return is_string($name) ? [$name] : [];
    }
}
