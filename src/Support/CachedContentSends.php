<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Psr\Http\Message\RequestInterface;

/**
 * Watches the requests a client actually sends while a cachedContents
 * resource is being created, so the handle is stored only if every attempt
 * went out with the credential its key names.
 *
 * Prism adds the middleware to every client it builds, before the client's
 * state is recorded, so it is part of the state CachedContentScope expects.
 * Outside a watch it does nothing.
 */
class CachedContentSends
{
    /** Checks one sent attempt; null when nothing is being watched. */
    protected ?Closure $check = null;

    protected bool $held = true;

    protected int $sent = 0;

    /**
     * The Guzzle middleware: it sees each attempt with the options it was
     * sent with, after every other hook has run.
     */
    public function middleware(): Closure
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): mixed {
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
        $this->held = $this->held && ($this->check)($request, $options) === true;
    }

    /**
     * Starts a watch: $check is asked about every attempt sent until finish().
     */
    public function watch(Closure $check): void
    {
        $this->check = $check;
        $this->held = true;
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
}
