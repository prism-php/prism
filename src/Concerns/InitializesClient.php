<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

trait InitializesClient
{
    protected function baseClient(): PendingRequest
    {
        $timeout = (int) config('prism.request_timeout');

        return Http::withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request)
            ->withResponseMiddleware(fn (ResponseInterface $response): ResponseInterface => $response)
            ->withMiddleware($this->refuseCrossOriginRedirects())
            ->timeout($timeout)
            ->connectTimeout($timeout)
            ->throw();
    }

    protected function refuseCrossOriginRedirects(): Closure
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $redirects = $options['allow_redirects'] ?? false;
            $followsRedirects = is_array($redirects) ? ($redirects['max'] ?? 5) > 0 : (bool) $redirects;

            return $handler($request, $options)->then(function (ResponseInterface $response) use ($request, $followsRedirects): ResponseInterface {
                if ($followsRedirects) {
                    $this->ensureRedirectStaysOnOrigin($request, $response);
                }

                return $response;
            });
        };
    }

    protected function ensureRedirectStaysOnOrigin(RequestInterface $request, ResponseInterface $response): void
    {
        $isRedirect = $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;

        if (! $isRedirect || ! $response->hasHeader('Location')) {
            return;
        }

        $target = UriResolver::resolve($request->getUri(), new Uri($response->getHeaderLine('Location')));

        if (UriComparator::isCrossOrigin($request->getUri(), $target)) {
            throw PrismException::crossOriginRedirect($request->getUri(), $target);
        }
    }
}
