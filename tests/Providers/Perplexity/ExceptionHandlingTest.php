<?php

declare(strict_types=1);

namespace Tests\Providers\Perplexity;

use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRequestTooLargeException;
use Prism\Prism\Facades\Prism;

beforeEach(function (): void {
    config()->set('prism.providers.perplexity.api_key', 'test-key');
});

function sendFailingPerplexityRequest(string $mode, int $status, string $body): void
{
    // A streamed response body is not buffered and can only be read once.
    Http::fake([
        '*' => Http::response($mode === 'stream' ? new NoSeekStream(Utils::streamFor($body)) : $body, $status),
    ])->preventStrayRequests();

    $request = Prism::text()
        ->using(Provider::Perplexity, 'sonar')
        ->withPrompt('Who are you?');

    $mode === 'stream'
        ? iterator_to_array($request->asStream())
        : $request->asText();
}

it('reports the provider error when a request fails', function (string $mode): void {
    $body = (string) json_encode([
        'error' => ['type' => 'invalid_model', 'message' => 'Invalid model specified'],
    ]);

    expect(fn () => sendFailingPerplexityRequest($mode, 400, $body))
        ->toThrow(PrismException::class, 'Perplexity Error [400]: invalid_model - Invalid model specified');
})->with(['text', 'stream']);

it('reports the status when the error body is not JSON', function (string $mode): void {
    expect(fn () => sendFailingPerplexityRequest($mode, 401, '<html>401 Authorization Required</html>'))
        ->toThrow(PrismException::class, 'Perplexity Error [401]: Unknown error');
})->with(['text', 'stream']);

it('throws a specific exception for a recognised status', function (int $status, string $exception, string $mode): void {
    expect(fn () => sendFailingPerplexityRequest($mode, $status, '{"error":{"message":"Nope"}}'))->toThrow($exception);
})->with([
    'request too large' => [413, PrismRequestTooLargeException::class],
    'rate limited' => [429, PrismRateLimitedException::class],
    'overloaded' => [529, PrismProviderOverloadedException::class],
])->with(['text', 'stream']);
