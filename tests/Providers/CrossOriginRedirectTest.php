<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;

function fakeRedirectTo(string $location, int $status = 307): void
{
    Http::preventStrayRequests();

    Http::fake([
        'https://provider.test/moved' => Http::response(['error' => 'reached the redirect target'], 400),
        'https://provider.test/hop' => Http::response('', $status, ['Location' => 'https://other.test/stolen']),
        'https://provider.test/*' => Http::response('', $status, ['Location' => $location]),
        '*' => Http::response(['error' => 'reached another origin'], 400),
    ]);
}

function assertOnlyProviderOriginWasContacted(): void
{
    Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://provider.test/'));
}

$providerConfig = ['url' => 'https://provider.test/v1', 'api_key' => 'secret-key'];

$textProviders = [
    'anthropic' => Provider::Anthropic,
    'deepseek' => Provider::DeepSeek,
    'gemini' => Provider::Gemini,
    'groq' => Provider::Groq,
    'mistral' => Provider::Mistral,
    'ollama' => Provider::Ollama,
    'openai' => Provider::OpenAI,
    'openrouter' => Provider::OpenRouter,
    'perplexity' => Provider::Perplexity,
    'xai' => Provider::XAI,
    'z' => Provider::Z,
];

it('refuses to send a text request on to another origin', function (Provider $provider) use ($providerConfig): void {
    fakeRedirectTo('https://other.test/v1');

    expect(fn () => Prism::text()->using($provider, 'model', $providerConfig)->withPrompt('Hi')->asText())
        ->toThrow(PrismException::class, 'Refused to follow a redirect from https://provider.test to https://other.test.');

    assertOnlyProviderOriginWasContacted();
})->with($textProviders);

it('refuses to send a streamed request on to another origin', function (Provider $provider) use ($providerConfig): void {
    fakeRedirectTo('https://other.test/v1');

    expect(fn (): array => iterator_to_array(
        Prism::text()->using($provider, 'model', $providerConfig)->withPrompt('Hi')->asStream(),
        false,
    ))->toThrow(PrismException::class, 'Refused to follow a redirect');

    assertOnlyProviderOriginWasContacted();
})->with($textProviders);

it('refuses to send embeddings and audio requests on to another origin', function (callable $send) use ($providerConfig): void {
    fakeRedirectTo('https://other.test/v1');

    expect(fn () => $send($providerConfig))->toThrow(PrismException::class, 'Refused to follow a redirect');

    assertOnlyProviderOriginWasContacted();
})->with([
    'voyageai embeddings' => [fn (array $config) => Prism::embeddings()->using(Provider::VoyageAI, 'model', $config)->fromInput('Hi')->asEmbeddings()],
    'elevenlabs speech' => [fn (array $config) => Prism::audio()->using(Provider::ElevenLabs, 'model', $config)->withInput('Hi')->withVoice('voice')->asAudio()],
]);

it('treats a different scheme, host or port as another origin', function (string $location) use ($providerConfig): void {
    fakeRedirectTo($location);

    expect(fn () => Prism::text()->using(Provider::Anthropic, 'model', $providerConfig)->withPrompt('Hi')->asText())
        ->toThrow(PrismException::class, 'Refused to follow a redirect');

    assertOnlyProviderOriginWasContacted();
})->with([
    'scheme' => 'http://provider.test/moved',
    'subdomain' => 'https://api.provider.test/moved',
    'port' => 'https://provider.test:8443/moved',
    'protocol relative' => '//other.test/moved',
    'after a same-origin hop' => 'https://provider.test/hop',
]);

it('refuses another origin when the redirect options are customized', function (array|bool $redirects) use ($providerConfig): void {
    fakeRedirectTo('https://other.test/v1', 302);

    expect(fn () => Prism::text()
        ->using(Provider::Anthropic, 'model', $providerConfig)
        ->withClientOptions(['allow_redirects' => $redirects])
        ->withPrompt('Hi')
        ->asText()
    )->toThrow(PrismException::class, 'Refused to follow a redirect');

    assertOnlyProviderOriginWasContacted();
})->with([
    'enabled' => true,
    'strict' => [['strict' => true]],
]);

it('does not put the redirect path, query or credentials in the exception', function () use ($providerConfig): void {
    fakeRedirectTo('https://user:pass@other.test/path?token=abc');

    expect(fn () => Prism::text()->using(Provider::Anthropic, 'model', $providerConfig)->withPrompt('Hi')->asText())
        ->toThrow(PrismException::class, 'to https://other.test. If');
});

it('still follows a redirect on the same origin', function (string $location) use ($providerConfig): void {
    fakeRedirectTo($location);

    expect(fn () => Prism::text()->using(Provider::Anthropic, 'model', $providerConfig)->withPrompt('Hi')->asText())
        ->toThrow(PrismException::class, 'Anthropic Error [400]');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://provider.test/moved'
        && $request->hasHeader('x-api-key', 'secret-key'));
})->with([
    'relative' => '/moved',
    'absolute' => 'https://provider.test/moved',
    'default port spelled out' => 'https://provider.test:443/moved',
]);
