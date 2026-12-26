<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\CachedContentScope;
use Prism\Prism\Support\CachedContentSends;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\SameOriginRedirects;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

trait InitializesClient
{
    protected function baseClient(): PendingRequest
    {
        $timeout = (int) config('prism.request_timeout');
        // Sees every request this client sends, so a cached resource is
        // stored only for the credential its create actually went out with.
        $sends = new CachedContentSends;

        // Recorded as the state Prism itself builds, so a cache scope can tell
        // when code after this point changed it. createPendingRequest() is a
        // real Factory method, so no Http macro can run before the record.
        return CachedContentScope::baseline(Http::createPendingRequest()
            ->withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request)
            ->withResponseMiddleware(fn (ResponseInterface $response): ResponseInterface => $response)
            ->withMiddleware(SameOriginRedirects::middleware())
            ->withMiddleware(StreamDeadline::middleware())
            ->withMiddleware($sends->middleware())
            // Nearest the transport, so it sees that one's failures only.
            ->withMiddleware(ConnectionErrors::middleware())
            // Recorded so the stream deadline can tell a caller's timeout from this default.
            ->withOptions([StreamDeadline::DEFAULT_TIMEOUT_OPTION => $timeout])
            ->timeout($timeout)
            ->connectTimeout($timeout)
            ->throw(), $sends);
    }
}
