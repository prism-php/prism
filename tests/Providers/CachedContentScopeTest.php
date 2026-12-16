<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
|--------------------------------------------------------------------------
| A derived cachedContents handle belongs to the credential that created it
|--------------------------------------------------------------------------
|
| Gemini and Vertex remember the resource name of a derived stable-prefix
| cache in the application cache, which every credential the application uses
| shares. These tests enter through a real Prism request against a faked HTTP
| layer and judge only what goes over the wire: which credential created which
| resource, and which resource each generation then references.
|
| The fake hands out a fresh resource name per create, so a generation that
| references a name it did not create with its own credential is visible.
|
*/

/**
 * @return array<int, UserMessage|AssistantMessage>
 */
function scopeHintedMessages(): array
{
    return [
        (new UserMessage('The shared manual, identical for every tenant'))->withCacheHint(CacheStability::Stable, ttl: '1h'),
        (new AssistantMessage('Understood.'))->withCacheHint(CacheStability::Stable),
        (new UserMessage('A question'))->withCacheHint(CacheStability::Volatile),
    ];
}

function scopeGenerationResponse(): array
{
    return [
        'candidates' => [[
            'content' => ['parts' => [['text' => '{"answer":"yes"}']], 'role' => 'model'],
            'finishReason' => 'STOP',
        ]],
        'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 3],
    ];
}

/** Fakes the provider; every create returns a NEW resource name. */
function fakeScopedProvider(): void
{
    $created = 0;

    Http::fake(function (ClientRequest $request) use (&$created) {
        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/resource-'.$created]);
        }

        if (str_contains($request->url(), 'streamGenerateContent')) {
            return Http::response('data: '.json_encode(scopeGenerationResponse())."\n\n");
        }

        return Http::response(scopeGenerationResponse());
    });
}

/**
 * The credential each request went out with, read from the wire.
 */
function wireCredential(ClientRequest $request): string
{
    return $request->header('x-goog-api-key')[0] ?? $request->header('Authorization')[0] ?? '';
}

/**
 * Pairs every generation with the create that produced the resource it
 * references, by reading only recorded requests and their fake responses.
 *
 * @return array{creates: list<array{credential: string, url: string, name: string}>, generations: list<array{credential: string, url: string, references: string|null}>}
 */
function scopeWire(): array
{
    $creates = [];
    $generations = [];

    foreach (Http::recorded() as [$request, $response]) {
        if (str_contains((string) $request->url(), 'cachedContents')) {
            $creates[] = [
                'credential' => wireCredential($request),
                'url' => $request->url(),
                'name' => (string) data_get($response->json(), 'name'),
            ];

            continue;
        }

        $reference = data_get($request->data(), 'cachedContent');

        $generations[] = [
            'credential' => wireCredential($request),
            'url' => $request->url(),
            'references' => is_string($reference) ? $reference : null,
        ];
    }

    return ['creates' => $creates, 'generations' => $generations];
}

/**
 * Every generation that references a resource references one created with
 * the credential the generation itself was sent with.
 */
function expectEveryReferenceIsOwn(array $wire): void
{
    $owner = [];

    foreach ($wire['creates'] as $create) {
        $owner[$create['name']] = $create['credential'];
    }

    foreach ($wire['generations'] as $generation) {
        expect($generation['references'])->not->toBeNull();
        expect($owner)->toHaveKey($generation['references']);
        expect($owner[$generation['references']])->toBe($generation['credential']);
    }
}

describe('Gemini', function (): void {
    beforeEach(function (): void {
        config()->set('prism.providers.gemini.api_key', 'tenant-a-key');
    });

    it('gives two API keys with the same prefix different handles', function (): void {
        fakeScopedProvider();

        foreach (['tenant-a-key', 'tenant-b-key'] as $key) {
            Prism::text()
                ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => $key])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(2);
        expect(array_column($wire['creates'], 'credential'))->toBe(['tenant-a-key', 'tenant-b-key']);
        expect(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-2']);
        expectEveryReferenceIsOwn($wire);
    });

    it('does not hand a text handle to a different key on another entry point', function (): void {
        fakeScopedProvider();

        Prism::text()
            ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-a-key'])
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();

        Prism::structured()
            ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-b-key'])
            ->withSchema(new ObjectSchema('result', 'The result', [new StringSchema('answer', 'The answer')], ['answer']))
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asStructured();

        foreach (Prism::text()
            ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-c-key'])
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asStream() as $ignored) {
            // Drain: the request is sent as the generator is consumed.
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(3);
        expect($wire['generations'])->toHaveCount(3);
        expectEveryReferenceIsOwn($wire);
    });

    it('still reuses one handle for one key', function (): void {
        fakeScopedProvider();

        foreach ([1, 2, 3] as $ignored) {
            Prism::text()
                ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-a-key'])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(1);
        expect(array_column($wire['generations'], 'references'))->toBe(array_fill(0, 3, 'cachedContents/resource-1'));
        expectEveryReferenceIsOwn($wire);
    });

    it('scopes the handle by endpoint and creates it on the endpoint the generation uses', function (): void {
        fakeScopedProvider();

        foreach (['https://generativelanguage.googleapis.com/v1beta/models', 'https://gateway.example/v1beta/models'] as $url) {
            Prism::text()
                ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-a-key', 'url' => $url])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect(array_column($wire['creates'], 'url'))->toBe([
            'https://generativelanguage.googleapis.com/v1beta/cachedContents',
            'https://gateway.example/v1beta/cachedContents',
        ]);
        expect(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-2']);
    });

    it('never writes the credential, or a bare digest of it, into a cache key', function (): void {
        fakeScopedProvider();

        $keys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$keys): void {
            $keys[] = $event->key;
        });

        Prism::text()
            ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-a-key'])
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();

        expect($keys)->toHaveCount(1);
        expect($keys[0])->not->toContain('tenant-a-key');
        expect($keys[0])->not->toContain(hash('sha256', 'tenant-a-key'));
        expect($keys[0])->toStartWith('prism:gemini:cached-content:');
    });
});

describe('Vertex', function (): void {
    beforeEach(function (): void {
        config()->set('prism.providers.vertex.project_id', 'project-one');
        config()->set('prism.providers.vertex.region', 'us-central1');
        config()->set('prism.providers.vertex.access_token', 'account-a-token');
    });

    it('gives two accounts on the same project different handles', function (): void {
        fakeScopedProvider();

        foreach (['account-a-token', 'account-b-token'] as $token) {
            Prism::text()
                ->using(Provider::Vertex, 'gemini-2.0-flash', ['access_token' => $token])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(2);
        expect(array_column($wire['creates'], 'credential'))->toBe(['Bearer account-a-token', 'Bearer account-b-token']);
        expectEveryReferenceIsOwn($wire);
    });

    it('gives the same account on two projects different handles, each under its own project', function (): void {
        fakeScopedProvider();

        foreach (['project-one', 'project-two'] as $project) {
            Prism::text()
                ->using(Provider::Vertex, 'gemini-2.0-flash', ['project_id' => $project])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect(array_column($wire['creates'], 'url'))->toBe([
            'https://us-central1-aiplatform.googleapis.com/v1/projects/project-one/locations/us-central1/cachedContents',
            'https://us-central1-aiplatform.googleapis.com/v1/projects/project-two/locations/us-central1/cachedContents',
        ]);
        expect(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-2']);
    });

    it('gives the same account in two locations different handles', function (): void {
        fakeScopedProvider();

        foreach (['us-central1', 'europe-west4'] as $region) {
            Prism::text()
                ->using(Provider::Vertex, 'gemini-2.0-flash', ['region' => $region])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        expect(scopeWire()['creates'])->toHaveCount(2);
    });

    it('still reuses one handle for one account', function (): void {
        fakeScopedProvider();

        foreach ([1, 2] as $ignored) {
            Prism::text()
                ->using(Provider::Vertex, 'gemini-2.0-flash', ['access_token' => 'account-a-token'])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(1);
        expectEveryReferenceIsOwn($wire);
    });
});
