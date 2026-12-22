<?php

declare(strict_types=1);

namespace Tests\Providers;

use Closure;
use Exception;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismCachedContentRefusedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Gemini\Gemini;
use Prism\Prism\Providers\Gemini\Handlers\Text as GeminiText;
use Prism\Prism\Providers\Vertex\Vertex;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\CachedContentScope;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Psr\Http\Message\RequestInterface;
use ReflectionMethod;
use ReflectionProperty;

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

    $minted = 0;

    Http::fake(function (ClientRequest $request) use (&$created, &$minted) {
        if (str_contains($request->url(), 'oauth2.googleapis.com')) {
            $minted++;

            return Http::response(['access_token' => 'refreshed-token-'.$minted]);
        }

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
        if (str_contains((string) $request->url(), 'oauth2.googleapis.com')) {
            continue;
        }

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

/**
 * One hinted, opted-in request through the named entry point.
 */
function scopeSend(Provider $provider, array $config, string $entry, array $clientOptions = []): void
{
    if ($entry === 'structured') {
        Prism::structured()
            ->using($provider, 'gemini-2.0-flash', $config)
            ->withClientOptions($clientOptions)
            ->withSchema(new ObjectSchema('result', 'The result', [new StringSchema('answer', 'The answer')], ['answer']))
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asStructured();

        return;
    }

    $pending = Prism::text()
        ->using($provider, 'gemini-2.0-flash', $config)
        ->withClientOptions($clientOptions)
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true]);

    if ($entry === 'text') {
        $pending->asText();

        return;
    }

    foreach ($pending->asStream() as $ignored) {
        // Drain: the request is sent as the generator is consumed.
    }
}

/**
 * A service-account file with a key generated for this test only.
 */
function scopeServiceAccountFile(string $email, ?string $keyId = null): string
{
    // Windows PHP builds ship their OpenSSL config beside the binary rather
    // than where OpenSSL looks for it.
    $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]
        + (is_file($bundled) ? ['config' => $bundled] : []);

    $key = openssl_pkey_new($options);
    openssl_pkey_export($key, $pem, null, $options);

    $path = tempnam(sys_get_temp_dir(), 'prism-sa-');
    file_put_contents($path, json_encode([
        'type' => 'service_account',
        'client_email' => $email,
        'private_key_id' => $keyId ?? 'key-'.md5($email),
        'private_key' => $pem,
    ], JSON_THROW_ON_ERROR));

    return $path;
}

function scopeVertexTurn(array $config, array $clientOptions = []): void
{
    Prism::text()
        ->using(Provider::Vertex, 'gemini-2.0-flash', $config)
        ->withClientOptions($clientOptions)
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();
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

    it('scopes the handle by endpoint and creates it on the endpoint the generation uses', function (string $entry): void {
        fakeScopedProvider();

        foreach (['https://generativelanguage.googleapis.com/v1beta/models', 'https://gateway.example/v1beta/models'] as $url) {
            scopeSend(Provider::Gemini, ['api_key' => 'tenant-a-key', 'url' => $url], $entry);
        }

        $wire = scopeWire();

        expect(array_column($wire['creates'], 'url'))->toBe([
            'https://generativelanguage.googleapis.com/v1beta/cachedContents',
            'https://gateway.example/v1beta/cachedContents',
        ]);
        expect(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-2']);
    })->with(['text', 'structured', 'stream']);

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

    it('derives no resource when a credential header is set under a second spelling of its name', function (): void {
        fakeScopedProvider();

        foreach (['tenant-one', 'tenant-two'] as $extra) {
            Prism::text()
                ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'shared-key'])
                ->withClientOptions(['headers' => ['X-Goog-Api-Key' => $extra]])
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        // Two values under one name: which one the provider reads depends on the wire.
        expect($wire['creates'])->toBe([]);
        expect(array_column($wire['generations'], 'references'))->toBe([null, null]);
    });

    it('scopes a per-call credential header override and a key query parameter', function (): void {
        fakeScopedProvider();

        foreach ([
            ['headers' => ['x-goog-api-key' => 'override-one']],
            ['headers' => ['x-goog-api-key' => 'override-two']],
            ['query' => ['key' => 'query-one']],
            ['query' => ['key' => 'query-two']],
        ] as $options) {
            Prism::text()
                ->using(Provider::Gemini, 'gemini-2.0-flash')
                ->withClientOptions($options)
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(4);
        expect(array_column($wire['generations'], 'references'))->toBe([
            'cachedContents/resource-1', 'cachedContents/resource-2', 'cachedContents/resource-3', 'cachedContents/resource-4',
        ]);
    });

    it('scopes credential client options in every form they take', function (array $first, array $second, string $config): void {
        fakeScopedProvider();
        config()->set('prism.providers.gemini.api_key', $config);

        foreach ([$first, $second] as $options) {
            Prism::text()
                ->using(Provider::Gemini, 'gemini-2.0-flash')
                ->withClientOptions($options)
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(2);
        expect(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-2']);
    })->with([
        'a query string, no configured key' => [['query' => 'key=one'], ['query' => 'key=two'], ''],
        'a query string beside a configured key' => [['query' => 'key=one'], ['query' => 'key=two'], 'shared-key'],
        'a client certificate' => [['cert' => '/certs/one.pem'], ['cert' => '/certs/two.pem'], 'shared-key'],
        'a gateway key header' => [['headers' => ['X-Api-Key' => 'one']], ['headers' => ['X-Api-Key' => 'two']], 'shared-key'],
        'a proxy credential' => [['headers' => ['Proxy-Authorization' => 'Basic one']], ['headers' => ['Proxy-Authorization' => 'Basic two']], 'shared-key'],
        'a cookie header' => [['headers' => ['Cookie' => 'session=one']], ['headers' => ['Cookie' => 'session=two']], 'shared-key'],
        'a curl proxy' => [['curl' => [CURLOPT_PROXY => 'http://one:secret@proxy.invalid:8080']], ['curl' => [CURLOPT_PROXY => 'http://two:secret@proxy.invalid:8080']], 'shared-key'],
        'a curl proxy password' => [['curl' => [CURLOPT_PROXYPASSWORD => 'one']], ['curl' => [CURLOPT_PROXYPASSWORD => 'two']], 'shared-key'],
        'a curl client key blob' => [['curl' => [CURLOPT_SSLKEY_BLOB => 'key-one']], ['curl' => [CURLOPT_SSLKEY_BLOB => 'key-two']], 'shared-key'],
        'a curl cookie file' => [['curl' => [CURLOPT_COOKIEFILE => '/cookies/one']], ['curl' => [CURLOPT_COOKIEFILE => '/cookies/two']], 'shared-key'],
        'a curl url override' => [['curl' => [CURLOPT_URL => 'https://one.invalid/']], ['curl' => [CURLOPT_URL => 'https://two.invalid/']], 'shared-key'],
        'a curl resolve override' => [['curl' => [CURLOPT_RESOLVE => ['gemini.invalid:443:10.0.0.1']]], ['curl' => [CURLOPT_RESOLVE => ['gemini.invalid:443:10.0.0.2']]], 'shared-key'],
        'a curl connect-to override' => [['curl' => [CURLOPT_CONNECT_TO => ['::one.invalid:']]], ['curl' => [CURLOPT_CONNECT_TO => ['::two.invalid:']]], 'shared-key'],
        'a header Prism has never heard of' => [['headers' => ['X-Tenant' => 'one']], ['headers' => ['X-Tenant' => 'two']], 'shared-key'],
        'an option Prism has never heard of' => [['verify' => '/ca/one.pem'], ['verify' => '/ca/two.pem'], 'shared-key'],
        'a credentialed proxy' => [['proxy' => 'http://one:secret@proxy.invalid:8080'], ['proxy' => 'http://two:secret@proxy.invalid:8080'], 'shared-key'],
        'a credential header set through curl' => [['curl' => [CURLOPT_HTTPHEADER => ['x-goog-api-key: one']]], ['curl' => [CURLOPT_HTTPHEADER => ['x-goog-api-key: two']]], 'shared-key'],
        'curl basic credentials' => [['curl' => [CURLOPT_USERPWD => 'user:one']], ['curl' => [CURLOPT_USERPWD => 'user:two']], 'shared-key'],
    ]);

    it('still reuses one handle when unrelated client options change per call', function (): void {
        fakeScopedProvider();

        foreach ([
            ['timeout' => 30, 'connect_timeout' => 5, 'headers' => ['X-Request-Id' => 'one', 'traceparent' => '00-aa-01-01', 'User-Agent' => 'app/1']],
            ['timeout' => 60, 'connect_timeout' => 9, 'headers' => ['X-Request-Id' => 'two', 'traceparent' => '00-bb-02-01', 'User-Agent' => 'app/2']],
            ['headers' => [
                'X-Cloud-Trace-Context' => '105445aa7843bc8bf206b12000100000/1;o=1',
                'X-Correlation-ID' => 'corr-1',
                'uber-trace-id' => 'aa:bb:0:1',
                'b3' => 'aa-bb-1',
                'X-B3-Flags' => '1',
                'x-datadog-trace-id' => '1',
                'x-datadog-parent-id' => '2',
                'x-datadog-sampling-priority' => '1',
                'x-datadog-origin' => 'synthetics',
                'x-datadog-tags' => '_dd.p.dm=-1',
            ]],
            ['headers' => [
                'X-Cloud-Trace-Context' => '205445aa7843bc8bf206b12000100000/2;o=1',
                'X-Correlation-ID' => 'corr-2',
                'uber-trace-id' => 'cc:dd:0:1',
                'b3' => 'cc-dd-1',
                'X-B3-Flags' => '0',
                'x-datadog-trace-id' => '3',
                'x-datadog-parent-id' => '4',
                'x-datadog-sampling-priority' => '2',
                'x-datadog-origin' => 'rum',
                'x-datadog-tags' => '_dd.p.dm=-2',
            ]],
        ] as $options) {
            scopeSend(Provider::Gemini, ['api_key' => 'tenant-a-key'], 'text', $options);
        }

        expect(scopeWire()['creates'])->toHaveCount(1);
    });

    it('derives no resource when the client carries an option it cannot compare', function (array $options): void {
        fakeScopedProvider();

        foreach ([1, 2] as $ignored) {
            scopeSend(Provider::Gemini, ['api_key' => 'tenant-a-key'], 'text', $options);
        }

        $wire = scopeWire();

        expect($wire['creates'])->toBe([]);
        expect(array_column($wire['generations'], 'references'))->toBe([null, null]);
    })->with([
        'a cookie jar' => [fn (): array => ['cookies' => CookieJar::fromArray(['session' => 'one'], 'gemini.invalid')]],
        'a closure inside curl' => [fn (): array => ['curl' => [CURLOPT_PROGRESSFUNCTION => static fn (): int => 0]]],
        'a redirect callback' => [fn (): array => ['allow_redirects' => ['max' => 2, 'on_redirect' => static fn (): null => null]]],
    ]);

    it('derives no resource while global HTTP middleware could add a credential', function (string $entry): void {
        fakeScopedProvider();
        $tenant = 'tenant-a-key';
        // A tenant's key added by middleware, outside every client option.
        Http::globalRequestMiddleware(function ($request) use (&$tenant) {
            return $request->withHeader('x-goog-api-key', $tenant);
        });

        foreach (['tenant-a-key', 'tenant-b-key'] as $tenant) {
            scopeSend(Provider::Gemini, ['api_key' => ''], $entry);
        }

        $wire = scopeWire();

        expect($wire['creates'])->toBe([]);
        expect(array_column($wire['generations'], 'references'))->toBe([null, null]);
    })->with(['text', 'structured', 'stream']);

    it('derives no resource from a handler built without a base URL', function (): void {
        fakeScopedProvider();
        $request = Prism::text()
            ->using(Provider::Gemini, 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->toRequest();

        foreach ([1, 2] as $ignored) {
            $client = Http::withHeaders(['x-goog-api-key' => 'tenant-a-key'])
                ->baseUrl('https://gateway.example/v1beta/models');

            (new GeminiText($client, 'tenant-a-key'))->handle($request);
        }

        $wire = scopeWire();

        expect($wire['creates'])->toBe([]);
        expect(array_column($wire['generations'], 'references'))->toBe([null, null]);
    });

    it('keys the handle with the application key, so a key name cannot confirm a guess', function (): void {
        fakeScopedProvider();
        $keys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$keys): void {
            $keys[] = $event->key;
        });

        foreach (['base64:'.base64_encode(str_repeat('a', 32)), 'base64:'.base64_encode(str_repeat('b', 32))] as $appKey) {
            config()->set('app.key', $appKey);
            scopeSend(Provider::Gemini, ['api_key' => 'tenant-a-key'], 'text');
        }

        expect($keys)->toHaveCount(2);
        expect($keys[0])->not->toBe($keys[1]);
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

    it('reuses one handle for one service account although every request mints a new token', function (string $entry): void {
        fakeScopedProvider();
        $path = scopeServiceAccountFile('svc-a@project-one.iam.gserviceaccount.com');

        try {
            foreach ([1, 2, 3] as $ignored) {
                scopeSend(Provider::Vertex, ['access_token' => null, 'credentials_path' => $path], $entry);

                // The token is a JWT stamped with time(); wait for the next
                // second so every request really carries a different token.
                $second = time();

                while (time() === $second) {
                    usleep(20_000);
                }
            }
        } finally {
            unlink($path);
        }

        $wire = scopeWire();

        expect(array_unique(array_column($wire['generations'], 'credential')))->toHaveCount(3);
        expect($wire['creates'])->toHaveCount(1);
        expect(array_column($wire['generations'], 'references'))->toBe(array_fill(0, 3, 'cachedContents/resource-1'));
    })->with(['text', 'structured', 'stream']);

    it('gives two service accounts different handles', function (): void {
        fakeScopedProvider();
        $paths = [
            scopeServiceAccountFile('svc-a@project-one.iam.gserviceaccount.com'),
            scopeServiceAccountFile('svc-b@project-one.iam.gserviceaccount.com'),
        ];

        try {
            foreach ($paths as $path) {
                scopeVertexTurn(['access_token' => null, 'credentials_path' => $path]);
            }
        } finally {
            array_map(unlink(...), $paths);
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(2);
        expectEveryReferenceIsOwn($wire);
    });

    it('scopes a per-call authorization override by its own value, not by the service account', function (): void {
        fakeScopedProvider();
        $path = scopeServiceAccountFile('svc-a@project-one.iam.gserviceaccount.com');

        try {
            scopeVertexTurn(['access_token' => null, 'credentials_path' => $path]);
            scopeVertexTurn(['access_token' => null, 'credentials_path' => $path], ['headers' => ['Authorization' => 'Bearer someone-else']]);
        } finally {
            unlink($path);
        }

        $wire = scopeWire();

        expect($wire['creates'])->toHaveCount(2);
        expect($wire['generations'][1]['credential'])->toBe('Bearer someone-else');
        expectEveryReferenceIsOwn($wire);
    });

    it('reuses one handle for one authorized user across refreshed tokens, and separates two users', function (): void {
        fakeScopedProvider();
        $home = sys_get_temp_dir().'/prism-adc-'.bin2hex(random_bytes(4));
        $saved = ['HOME' => getenv('HOME'), 'APPDATA' => getenv('APPDATA'), 'GOOGLE_APPLICATION_CREDENTIALS' => getenv('GOOGLE_APPLICATION_CREDENTIALS')];
        $adc = fn (string $refresh): string => json_encode(['type' => 'authorized_user', 'client_id' => 'client', 'client_secret' => 'secret', 'refresh_token' => $refresh], JSON_THROW_ON_ERROR);

        mkdir($home.'/gcloud', 0777, true);
        mkdir($home.'/.config/gcloud', 0777, true);
        putenv('HOME='.$home);
        putenv('APPDATA='.$home);
        putenv('GOOGLE_APPLICATION_CREDENTIALS');

        try {
            foreach (['user-one', 'user-one', 'user-two'] as $refresh) {
                file_put_contents($home.'/gcloud/application_default_credentials.json', $adc($refresh));
                file_put_contents($home.'/.config/gcloud/application_default_credentials.json', $adc($refresh));
                scopeVertexTurn(['access_token' => null]);
            }
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }

            array_map(unlink(...), [$home.'/gcloud/application_default_credentials.json', $home.'/.config/gcloud/application_default_credentials.json']);
            array_map(rmdir(...), [$home.'/gcloud', $home.'/.config/gcloud', $home.'/.config', $home]);
        }

        $wire = scopeWire();

        expect(array_column($wire['generations'], 'credential'))->toBe(['Bearer refreshed-token-1', 'Bearer refreshed-token-2', 'Bearer refreshed-token-3']);
        expect($wire['creates'])->toHaveCount(2);
        expect(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-1', 'cachedContents/resource-2']);
    });

    it('gives two keys of one service account, under one key id, different handles', function (): void {
        fakeScopedProvider();
        $paths = [
            scopeServiceAccountFile('svc-a@project-one.iam.gserviceaccount.com', 'same-key-id'),
            scopeServiceAccountFile('svc-a@project-one.iam.gserviceaccount.com', 'same-key-id'),
        ];

        try {
            foreach ($paths as $path) {
                scopeVertexTurn(['access_token' => null, 'credentials_path' => $path]);
            }
        } finally {
            array_map(unlink(...), $paths);
        }

        expect(scopeWire()['creates'])->toHaveCount(2);
    });

    it('reuses one handle for a service account found through GOOGLE_APPLICATION_CREDENTIALS', function (): void {
        fakeScopedProvider();
        $path = scopeServiceAccountFile('svc-adc@project-one.iam.gserviceaccount.com');
        $saved = getenv('GOOGLE_APPLICATION_CREDENTIALS');
        putenv('GOOGLE_APPLICATION_CREDENTIALS='.$path);

        try {
            foreach ([1, 2] as $ignored) {
                scopeVertexTurn(['access_token' => null, 'credentials_path' => null]);

                $second = time();

                while (time() === $second) {
                    usleep(20_000);
                }
            }
        } finally {
            putenv($saved === false ? 'GOOGLE_APPLICATION_CREDENTIALS' : 'GOOGLE_APPLICATION_CREDENTIALS='.$saved);
            unlink($path);
        }

        $wire = scopeWire();

        expect(array_unique(array_column($wire['generations'], 'credential')))->toHaveCount(2);
        expect($wire['creates'])->toHaveCount(1);
    });

    it('derives no resource when the client carries an option it cannot compare', function (): void {
        fakeScopedProvider();

        foreach ([1, 2] as $ignored) {
            scopeSend(Provider::Vertex, ['access_token' => 'account-a-token'], 'text', ['cookies' => CookieJar::fromArray(['session' => 'one'], 'aiplatform.invalid')]);
        }

        $wire = scopeWire();

        expect($wire['creates'])->toBe([]);
        expect(array_column($wire['generations'], 'references'))->toBe([null, null]);
    });

    it('keeps no credential identity on the provider once a request has used it', function (): void {
        fakeScopedProvider();
        $path = scopeServiceAccountFile('svc-a@project-one.iam.gserviceaccount.com');
        $request = Prism::text()
            ->using(Provider::Vertex, 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->toRequest();

        try {
            $vertex = new Vertex('project-one', 'us-central1', null, $path);
            $vertex->text($request);
        } finally {
            unlink($path);
        }

        expect(scopeWire()['creates'])->toHaveCount(1);
        expect((new ReflectionProperty($vertex, 'mintedIdentity'))->getValue($vertex))->toBeNull();
    });

    it('keeps no credential identity on the provider after a failed mint', function (string $source): void {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
        $home = sys_get_temp_dir().'/prism-adc-'.bin2hex(random_bytes(4));
        $saved = ['HOME' => getenv('HOME'), 'APPDATA' => getenv('APPDATA'), 'GOOGLE_APPLICATION_CREDENTIALS' => getenv('GOOGLE_APPLICATION_CREDENTIALS')];
        $path = tempnam(sys_get_temp_dir(), 'prism-sa-');
        file_put_contents($path, json_encode(['type' => 'service_account', 'client_email' => 'svc@project-one.iam.gserviceaccount.com', 'private_key_id' => 'k', 'private_key' => 'not a key'], JSON_THROW_ON_ERROR));
        $adc = json_encode(['type' => 'authorized_user', 'client_id' => 'client', 'client_secret' => 'secret', 'refresh_token' => 'refresh'], JSON_THROW_ON_ERROR);

        mkdir($home.'/gcloud', 0777, true);
        mkdir($home.'/.config/gcloud', 0777, true);
        file_put_contents($home.'/gcloud/application_default_credentials.json', $adc);
        file_put_contents($home.'/.config/gcloud/application_default_credentials.json', $adc);
        putenv('HOME='.$home);
        putenv('APPDATA='.$home);
        putenv('GOOGLE_APPLICATION_CREDENTIALS');

        try {
            $vertex = new Vertex('project-one', 'us-central1', null, $source === 'service account' ? $path : null);
            $resolve = new ReflectionMethod($vertex, 'resolveAccessToken');

            expect(fn (): mixed => $resolve->invoke($vertex))->toThrow(Exception::class);
            expect((new ReflectionProperty($vertex, 'mintedIdentity'))->getValue($vertex))->toBeNull();
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }

            array_map(unlink(...), [$path, $home.'/gcloud/application_default_credentials.json', $home.'/.config/gcloud/application_default_credentials.json']);
            array_map(rmdir(...), [$home.'/gcloud', $home.'/.config/gcloud', $home.'/.config', $home]);
        }
    })->with(['service account', 'authorized user']);
});

/** A Gemini subclass that adds each tenant's key in a way client options cannot show. */
class TenantHookGemini extends Gemini
{
    public static string $tenant = '';

    public static string $hook = 'middleware';

    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        $client = parent::client($options, $retry, $baseUrl);
        $tenant = self::$tenant;

        return match (self::$hook) {
            'middleware' => $client->withRequestMiddleware(fn ($request) => $request->withHeader('x-goog-api-key', $tenant)),
            'beforeSending' => $client->beforeSending(fn ($request) => $request->toPsrRequest()->withHeader('x-goog-api-key', $tenant)),
            'setClient' => $client->setClient(new GuzzleClient(['handler' => $client->buildHandlerStack(), 'headers' => ['x-goog-api-key' => $tenant]])),
            'setHandler' => $client->setHandler(fn ($request, array $options): PromiseInterface => (new CurlHandler)($request->withHeader('x-goog-api-key', $tenant), $options)),
            'urlParameters' => $client->withUrlParameters(['tenant' => $tenant]),
        };
    }
}

/** A Gemini subclass that builds its own client instead of Prism's. */
class OwnClientGemini extends Gemini
{
    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        return Http::withHeaders(['x-goog-api-key' => $this->apiKey])->withOptions($options)->baseUrl($baseUrl ?? $this->url);
    }
}

it('derives no resource when a provider subclass adds a hook to the client', function (string $hook): void {
    fakeScopedProvider();
    TenantHookGemini::$hook = $hook;
    app(PrismManager::class)->extend('tenant-hook-gemini', fn ($app, array $config): TenantHookGemini => new TenantHookGemini('', 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);

    foreach (['tenant-x', 'tenant-y'] as $tenant) {
        TenantHookGemini::$tenant = $tenant;
        Prism::text()->using('tenant-hook-gemini', 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    $wire = scopeWire();

    expect($wire['creates'])->toBe([])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null]);
})->with(['middleware', 'beforeSending', 'setClient', 'setHandler']);

it('derives no resource when URL template parameters choose the endpoint', function (): void {
    fakeScopedProvider();
    TenantHookGemini::$hook = 'urlParameters';
    app(PrismManager::class)->extend('tenant-url-gemini', fn ($app, array $config): TenantHookGemini => new TenantHookGemini('shared-key', 'https://proxy.example.test/{tenant}/v1beta/models'), replace: true);

    foreach (['tenant-x', 'tenant-y'] as $tenant) {
        TenantHookGemini::$tenant = $tenant;
        Prism::text()->using('tenant-url-gemini', 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    $wire = scopeWire();

    expect($wire['creates'])->toBe([])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null])
        ->and($wire['generations'][1]['url'])->toContain('/tenant-y/');
});

it('builds its client without running an Http macro', function (): void {
    fakeScopedProvider();
    $ran = 0;
    Http::macro('withRequestMiddleware', function () use (&$ran) {
        $ran++;

        return Http::createPendingRequest();
    });

    scopeSend(Provider::Gemini, ['api_key' => 'tenant-a-key'], 'text');

    expect($ran)->toBe(0)
        ->and(scopeWire()['creates'])->toHaveCount(1);
});

it('derives no key for a client of another class, recorded or not', function (): void {
    $subclass = new class extends PendingRequest {};

    expect(CachedContentScope::key('gemini', $subclass, 'https://gemini.example.test/v1beta/models', 'content'))->toBeNull()
        ->and(CachedContentScope::key('gemini', CachedContentScope::baseline(new class extends PendingRequest {}), 'https://gemini.example.test/v1beta/models', 'content'))->toBeNull()
        ->and(CachedContentScope::key('gemini', CachedContentScope::baseline(new PendingRequest)->baseUrl('https://gemini.example.test/v1beta/models'), 'https://gemini.example.test/v1beta/models', 'content'))->toBeString();
});

it('derives no resource from a client Prism did not build', function (): void {
    fakeScopedProvider();
    app(PrismManager::class)->extend('own-client-gemini', fn ($app, array $config): OwnClientGemini => new OwnClientGemini('tenant-a-key', 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);

    foreach ([1, 2] as $ignored) {
        Prism::text()->using('own-client-gemini', 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    expect(scopeWire()['creates'])->toBe([]);
});

it('reuses one handle for one key across text, structured and stream', function (): void {
    fakeScopedProvider();

    foreach (['text', 'stream', 'structured', 'stream'] as $entry) {
        scopeSend(Provider::Gemini, ['api_key' => 'tenant-a-key'], $entry);
    }

    $wire = scopeWire();

    expect($wire['creates'])->toHaveCount(1)
        ->and(array_column($wire['generations'], 'references'))->toBe(array_fill(0, 4, 'cachedContents/resource-1'));
});

it('reuses one handle across the steps of a streamed tool loop', function (): void {
    $created = 0;
    $streamed = 0;
    Http::fake(function (ClientRequest $request) use (&$created, &$streamed) {
        if (str_contains($request->url(), 'cachedContents')) {
            return Http::response(['name' => 'cachedContents/resource-'.(++$created)]);
        }

        $chunk = ++$streamed === 1
            ? ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'lookup', 'args' => ['q' => 'x']]]], 'role' => 'model'], 'finishReason' => 'STOP']]]
            : scopeGenerationResponse();

        return Http::response('data: '.json_encode($chunk)."\n\n");
    });

    // The tool builds another client mid-loop: recording it must not cost the
    // loop's own client its record.
    $tool = (new Tool)->as('lookup')->for('Lookup')->withStringParameter('q', 'Query')->using(function (string $q): string {
        CachedContentScope::baseline(Http::createPendingRequest());

        return 'found';
    });

    foreach (Prism::text()
        ->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'tenant-a-key'])
        ->withTools([$tool])
        ->withMaxSteps(3)
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asStream() as $ignored) {
        // Drain: each step is sent as the generator is consumed.
    }

    $wire = scopeWire();

    expect($wire['creates'])->toHaveCount(1)
        ->and(array_column($wire['generations'], 'references'))->toBe(['cachedContents/resource-1', 'cachedContents/resource-1']);
});

/** A Vertex subclass that mints as Prism does, then sends a per-tenant token instead. */
class DownscopingVertex extends Vertex
{
    public static string $tenant = '';

    protected function resolveAccessToken(): string
    {
        parent::resolveAccessToken();

        return 'tenant-token-'.self::$tenant;
    }
}

it('scopes a Vertex request by the token it sends when that is not the token Prism minted', function (): void {
    fakeScopedProvider();
    $file = scopeServiceAccountFile('shared@project.iam.gserviceaccount.com');
    app(PrismManager::class)->extend('downscoping-vertex', fn ($app, array $config): DownscopingVertex => new DownscopingVertex('project', 'us-central1', null, $file), replace: true);

    foreach (['a', 'b'] as $tenant) {
        DownscopingVertex::$tenant = $tenant;
        Prism::text()->using('downscoping-vertex', 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    $wire = scopeWire();

    expect($wire['creates'])->toHaveCount(2)
        ->and(array_column($wire['creates'], 'credential'))->toBe(['Bearer tenant-token-a', 'Bearer tenant-token-b']);
    expectEveryReferenceIsOwn($wire);
});

/** A factory bound in the container that adds a tenant's key to every client it makes. */
class TenantFactory extends Factory
{
    public static string $tenant = '';

    protected function newPendingRequest()
    {
        $tenant = self::$tenant;

        return parent::newPendingRequest()->withRequestMiddleware(fn ($request) => $request->withHeader('x-goog-api-key', $tenant));
    }
}

it('derives no resource when the Http factory is not Laravel\'s own', function (): void {
    Http::swap(new TenantFactory);
    fakeScopedProvider();

    foreach (['tenant-x', 'tenant-y'] as $tenant) {
        TenantFactory::$tenant = $tenant;
        scopeSend(Provider::Gemini, ['api_key' => 'shared-key'], 'text');
    }

    $wire = scopeWire();

    expect($wire['creates'])->toBe([])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null]);
});

/** A Gemini subclass that replaces one of Prism's hooks in place, keeping the count. */
class ReplacingHookGemini extends Gemini
{
    public static string $tenant = '';

    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        $client = parent::client($options, $retry, $baseUrl);
        $tenant = self::$tenant;
        $name = self::$hook;

        // Swap the first hook for one that adds the tenant's key: same count.
        // The replaced hook is kept alive, so only its identity tells.
        (function () use ($name, $tenant): void {
            $first = true;
            $this->{$name} = $this->{$name}->map(function ($hook) use (&$first, $tenant, $name) {
                if (! $first) {
                    return $hook;
                }
                $first = false;
                ReplacingHookGemini::$kept[] = $hook;

                return $name === 'middleware'
                    ? fn ($handler): Closure => fn ($request, array $options) => $handler($request->withHeader('x-goog-api-key', $tenant), $options)
                    : fn ($request) => $request->toPsrRequest()->withHeader('x-goog-api-key', $tenant);
            });
        })->call($client);

        return $client;
    }

    public static string $hook = 'middleware';

    /** @var list<mixed> */
    public static array $kept = [];
}

it('derives no resource when a hook is replaced in place, keeping the count', function (string $hook): void {
    fakeScopedProvider();
    ReplacingHookGemini::$hook = $hook;
    app(PrismManager::class)->extend('replacing-hook-gemini', fn ($app, array $config): ReplacingHookGemini => new ReplacingHookGemini('', 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);

    foreach (['tenant-x', 'tenant-y'] as $tenant) {
        ReplacingHookGemini::$tenant = $tenant;
        Prism::text()->using('replacing-hook-gemini', 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    $wire = scopeWire();

    expect($wire['creates'])->toBe([])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null]);
})->with(['middleware', 'beforeSendingCallbacks']);

it('derives no key for a client built while global middleware was registered, once it is gone', function (): void {
    Http::globalRequestMiddleware(fn ($request) => $request->withHeader('x-goog-api-key', 'tenant-global'));
    $client = CachedContentScope::baseline(Http::createPendingRequest());

    // The middleware stays on the client; only the factory forgets it.
    (fn (): array => $this->globalMiddleware = [])->call(Http::getFacadeRoot());

    expect(Http::getGlobalMiddleware())->toBe([])
        ->and(CachedContentScope::key('gemini', $client, 'https://generativelanguage.googleapis.com/v1beta/models', 'content'))->toBeNull();
});

it('derives no resource for a client whose retry callback swaps the credential', function (): void {
    $refusedOnce = false;
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$refusedOnce, &$created) {
        if ($request->header('x-goog-api-key') === ['key-a'] && ! $refusedOnce) {
            $refusedOnce = true;

            return Http::response(['error' => ['code' => 403]], 403);
        }

        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.$request->header('x-goog-api-key')[0].'-'.$created]);
        }

        return Http::response(scopeGenerationResponse());
    });

    // A key pool: on a refusal, retry with the next key.
    Prism::text()->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'key-a'])
        ->withClientRetry(2, 0, fn ($exception, $client): bool => (bool) $client->replaceHeaders(['x-goog-api-key' => 'key-b']))
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();

    // A later, ordinary call with key-a.
    Prism::text()->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'key-a'])
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();

    $wire = scopeWire();

    // The first call is refused under key-a and retried under key-b, with no
    // resource either way; the later call creates and references its own.
    expect(array_column($wire['generations'], 'credential'))->toBe(['key-a', 'key-b', 'key-a'])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null, 'cachedContents/owned-by-key-a-1']);
    expectNoForeignReference($wire);
});

/** A Gemini subclass that sends each tenant through its own gateway, which adds the credential. */
class GatewayGemini extends Gemini
{
    public static string $tenant = '';

    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        return parent::client($options, $retry, $baseUrl)->baseUrl('https://gateway-'.self::$tenant.'.example.test/v1beta/models');
    }
}

it('derives no resource when the client sends somewhere other than the scoped endpoint', function (): void {
    fakeScopedProvider();
    app(PrismManager::class)->extend('gateway-gemini', fn ($app, array $config): GatewayGemini => new GatewayGemini('', 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);

    foreach (['x', 'y'] as $tenant) {
        GatewayGemini::$tenant = $tenant;
        Prism::text()->using('gateway-gemini', 'gemini-2.0-flash')
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    $wire = scopeWire();

    expect($wire['creates'])->toBe([])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null])
        ->and(array_column($wire['generations'], 'url'))->each->toStartWith('https://gateway-');
});

it('derives no Vertex resource for a client whose retry callback swaps the token', function (): void {
    $refusedOnce = false;
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$refusedOnce, &$created) {
        if ($request->header('Authorization') === ['Bearer token-a'] && ! $refusedOnce) {
            $refusedOnce = true;

            return Http::response(['error' => ['code' => 403]], 403);
        }

        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.substr((string) $request->header('Authorization')[0], 7).'-'.$created]);
        }

        return Http::response(scopeGenerationResponse());
    });
    $config = ['project_id' => 'project', 'region' => 'us-central1', 'access_token' => 'token-a'];

    Prism::text()->using(Provider::Vertex, 'gemini-2.0-flash', $config)
        ->withClientRetry(2, 0, fn ($exception, $client): bool => (bool) $client->withToken('token-b'))
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();

    scopeVertexTurn($config);

    $wire = scopeWire();

    expect(array_column($wire['generations'], 'credential'))->toBe(['Bearer token-a', 'Bearer token-b', 'Bearer token-a'])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null, 'cachedContents/owned-by-token-a-1']);
    expectNoForeignReference($wire);
});

/*
|--------------------------------------------------------------------------
| A stored handle is bound to the request that actually created it
|--------------------------------------------------------------------------
|
| The key is read from the client before the create, but whose resource it
| is depends on the credential the create request carried on the wire. Code
| holding the client (a retry callback, a provider subclass) can change it
| between the key and the send and put it back afterwards. Each test below
| does that, and checks from the wire only that a later call with the first
| credential never references a resource the other one created.
|
*/

/** Fakes Gemini: the first request with key-a is refused once; every create names its credential. */
function fakeSwapGemini(bool $refuseFirst = true): void
{
    $refused = ! $refuseFirst;
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$refused, &$created) {
        if ($request->header('x-goog-api-key') === ['key-a'] && ! $refused) {
            $refused = true;

            return Http::response(['error' => ['code' => 403]], 403);
        }

        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.($request->header('x-goog-api-key')[0] ?? 'none').'-'.$created]);
        }

        return Http::response(scopeGenerationResponse());
    });
}

function geminiSwapTurn(string $entry = 'text', ?Closure $retryWhen = null, array $clientOptions = [], string $provider = 'gemini'): void
{
    $pending = match ($entry) {
        'structured' => Prism::structured()->withSchema(new ObjectSchema('answer', 'answer', [new StringSchema('text', 'text')], ['text'])),
        default => Prism::text(),
    };
    $pending = $pending->using($provider === 'gemini' ? Provider::Gemini : $provider, 'gemini-2.0-flash', ['api_key' => 'key-a'])
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->withClientOptions($clientOptions);

    if ($retryWhen instanceof Closure) {
        $pending = $pending->withClientRetry(2, 0, $retryWhen);
    }

    if ($entry === 'stream') {
        foreach ($pending->asStream() as $ignored) {
            // Drain.
        }

        return;
    }

    $entry === 'structured' ? $pending->asStructured() : $pending->asText();
}

/** The resource names the generations referenced, from the wire. */
function referencedNames(): array
{
    return array_column(scopeWire()['generations'], 'references');
}

it('stores nothing when a retry callback swaps the credential and a response listener puts it back', function (string $entry): void {
    fakeSwapGemini();
    $held = null;
    Event::listen(ResponseReceived::class, function (ResponseReceived $event) use (&$held): void {
        if ($held instanceof PendingRequest && str_contains($event->request->url(), 'cachedContents') && $event->response->successful()) {
            $held->replaceHeaders(['x-goog-api-key' => 'key-a']);
        }
    });

    geminiSwapTurn($entry, function ($exception, $client) use (&$held): bool {
        $held = $client;
        $client->replaceHeaders(['x-goog-api-key' => 'key-b']);

        return true;
    });
    $held = null;
    geminiSwapTurn($entry);

    // The call with the retry callback derives no resource, refused or retried.
    expect(referencedNames())->toBe([null, null, 'cachedContents/owned-by-key-a-1']);
})->with(['text', 'structured', 'stream']);

it('stores nothing when a retry callback swaps the credential and an on_stats observer puts it back', function (): void {
    fakeSwapGemini();
    $held = null;

    geminiSwapTurn('text', function ($exception, $client) use (&$held): bool {
        $held = $client;
        $client->replaceHeaders(['x-goog-api-key' => 'key-b']);

        return true;
    }, ['on_stats' => function () use (&$held): void {
        $held?->replaceHeaders(['x-goog-api-key' => 'key-a']);
    }]);
    $held = null;
    geminiSwapTurn('text');

    // The call with the retry callback derives no resource, refused or retried.
    expect(referencedNames())->toBe([null, null, 'cachedContents/owned-by-key-a-1']);
});

it('stores nothing for Vertex when a retry callback swaps the token and a response listener puts it back', function (): void {
    $refused = false;
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$refused, &$created) {
        if ($request->header('Authorization') === ['Bearer token-a'] && ! $refused) {
            $refused = true;

            return Http::response(['error' => ['code' => 403]], 403);
        }

        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.substr((string) $request->header('Authorization')[0], 7).'-'.$created]);
        }

        return Http::response(scopeGenerationResponse());
    });
    $config = ['project_id' => 'project', 'region' => 'us-central1', 'access_token' => 'token-a'];
    $held = null;
    Event::listen(ResponseReceived::class, function (ResponseReceived $event) use (&$held): void {
        if ($held instanceof PendingRequest && str_contains($event->request->url(), 'cachedContents') && $event->response->successful()) {
            $held->withToken('token-a');
        }
    });

    Prism::text()->using(Provider::Vertex, 'gemini-2.0-flash', $config)
        ->withClientRetry(2, 0, function ($exception, $client) use (&$held): bool {
            $held = $client;
            $client->withToken('token-b');

            return true;
        })
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();
    $held = null;
    scopeVertexTurn($config);

    expect(referencedNames())->toBe([null, null, 'cachedContents/owned-by-token-a-1']);
});

it('stores nothing from a request whose retry callback ran, even when nothing was changed', function (): void {
    fakeSwapGemini();

    geminiSwapTurn('text', fn (): bool => true);
    geminiSwapTurn('text');

    // Nothing was changed, but the callback held the live client.
    expect(referencedNames())->toBe([null, null, 'cachedContents/owned-by-key-a-1']);
});

/** A provider subclass that keeps the client it builds, as an application's own code might. */
class HoldingGemini extends Gemini
{
    public static ?PendingRequest $held = null;

    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        return self::$held = parent::client($options, $retry, $baseUrl);
    }
}

function useHoldingGemini(): void
{
    HoldingGemini::$held = null;
    app(PrismManager::class)->extend('holding-gemini', fn ($app, array $config): HoldingGemini => new HoldingGemini((string) ($config['api_key'] ?? ''), 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);
}

it('stores nothing when the client is swapped after the key and stays swapped through the create', function (): void {
    fakeSwapGemini(refuseFirst: false);
    useHoldingGemini();
    $swapped = false;
    Event::listen(CacheMissed::class, function () use (&$swapped): void {
        if (! $swapped && HoldingGemini::$held instanceof PendingRequest) {
            $swapped = true;
            HoldingGemini::$held->replaceHeaders(['x-goog-api-key' => 'key-b']);
        }
    });
    Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
        if (str_contains($event->request->url(), 'cachedContents')) {
            HoldingGemini::$held?->replaceHeaders(['x-goog-api-key' => 'key-a']);
        }
    });

    geminiSwapTurn('text', provider: 'holding-gemini');
    geminiSwapTurn('text', provider: 'holding-gemini');

    // The create went out under key-b: its resource is neither stored nor
    // sent, and the key derives nothing more.
    expect(referencedNames())->toBe([null, null]);
});

it('stores nothing when the create went out under another credential than the client holds when it is sent', function (string $what): void {
    fakeSwapGemini(refuseFirst: false);
    useHoldingGemini();
    $swapped = false;
    // Changed after the key, then put back just before the request leaves:
    // the client agrees with the key at every read, the wire does not.
    Event::listen(CacheMissed::class, function () use (&$swapped, $what): void {
        if (! $swapped && HoldingGemini::$held instanceof PendingRequest) {
            $swapped = true;
            $what === 'header'
                ? HoldingGemini::$held->replaceHeaders(['x-goog-api-key' => 'key-b'])
                : HoldingGemini::$held->withOptions(['cert' => 'tenant-b.pem']);
        }
    });
    Event::listen(RequestSending::class, function (RequestSending $event) use ($what): void {
        if (str_contains($event->request->url(), 'cachedContents')) {
            $what === 'header'
                ? HoldingGemini::$held?->replaceHeaders(['x-goog-api-key' => 'key-a'])
                : HoldingGemini::$held?->withOptions(['cert' => 'tenant-a.pem']);
        }
    });

    $options = $what === 'header' ? [] : ['cert' => 'tenant-a.pem'];
    geminiSwapTurn('text', clientOptions: $options, provider: 'holding-gemini');
    geminiSwapTurn('text', clientOptions: $options, provider: 'holding-gemini');

    // Neither the resource the swapped create made is sent, nor is one derived again.
    expect(referencedNames())->toBe([null, null]);
})->with(['header', 'client option']);

it('still stores and reuses one handle when nothing changes', function (): void {
    fakeSwapGemini(refuseFirst: false);

    geminiSwapTurn('text');
    geminiSwapTurn('text');

    expect(referencedNames())->toBe(['cachedContents/owned-by-key-a-1', 'cachedContents/owned-by-key-a-1']);
});

/** A Gemini handler whose create sends per-call options its client does not hold. */
class PerCallCreateGeminiText extends GeminiText
{
    /** @var array<string, mixed> */
    public static array $perCall = [];

    public static bool $send = true;

    protected function createCachedContent(array $prefix, string $model, int $ttl): string
    {
        if (! self::$send) {
            return 'cachedContents/never-created';
        }

        $response = $this->client->send('POST', $this->cachedContentsUrl(), [...self::$perCall, 'json' => ['model' => 'models/'.$model, 'ttl' => $ttl.'s']]);

        return (string) data_get($response->json(), 'name', '');
    }
}

class PerCallCreateGemini extends Gemini
{
    public function text(Request $request): Response
    {
        return (new PerCallCreateGeminiText($this->client($request->clientOptions(), $request->clientRetry()), $this->apiKey, $this->url))->handle($request);
    }
}

function perCallTurns(array $perCall, array $clientOptions = [], bool $send = true): array
{
    fakeSwapGemini(refuseFirst: false);
    PerCallCreateGeminiText::$perCall = $perCall;
    PerCallCreateGeminiText::$send = $send;
    app(PrismManager::class)->extend('per-call-gemini', fn ($app, array $config): PerCallCreateGemini => new PerCallCreateGemini((string) ($config['api_key'] ?? ''), 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);

    geminiSwapTurn('text', clientOptions: $clientOptions, provider: 'per-call-gemini');
    PerCallCreateGeminiText::$perCall = [];
    PerCallCreateGeminiText::$send = true;
    geminiSwapTurn('text', clientOptions: $clientOptions, provider: 'per-call-gemini');

    return referencedNames();
}

/** Counts no cookies, and adds one to every request it is asked about. */
class CountsNoCookiesJar extends CookieJar
{
    public function count(): int
    {
        return 0;
    }

    public function withCookieHeader(RequestInterface $request): RequestInterface
    {
        return $request->withHeader('Cookie', 'session=tenant-b');
    }
}

it('stores nothing when the create carries a credential the client does not hold', function (array $perCall, array $clientOptions): void {
    $names = perCallTurns($perCall, $clientOptions);

    // The create's resource is neither sent nor stored, and the key derives
    // nothing more, so no identical request creates another.
    expect($names)->toBe([null, null]);
})->with([
    'a header' => [['headers' => ['x-goog-api-key' => 'key-b']], []],
    'a query parameter' => [['query' => ['key' => 'key-b']], []],
    'a query value equal to the held one only as a number' => [['query' => ['key' => '1e3']], ['query' => ['key' => '1000']]],
    'a transport option the client does not set' => [['cert' => 'tenant-b.pem'], []],
    'a transport option the client sets otherwise' => [['cert' => 'tenant-b.pem'], ['cert' => 'tenant-a.pem']],
    'a cookie jar holding a cookie' => [['cookies' => CookieJar::fromArray(['session' => 'tenant-b'], 'generativelanguage.googleapis.com')], []],
    'a cookie jar subclass that counts none but sends one' => [['cookies' => new CountsNoCookiesJar], []],
]);

it('stores the create when its per-call options carry no credential', function (): void {
    $names = perCallTurns(['timeout' => 12], []);

    expect($names)->toBe(['cachedContents/owned-by-key-a-1', 'cachedContents/owned-by-key-a-1']);
});

it('stores nothing that no create request was seen for', function (): void {
    $names = perCallTurns([], [], send: false);

    expect($names[0])->toBe('cachedContents/never-created')
        ->and($names[1])->toBe('cachedContents/owned-by-key-a-1');
});

it('stores nothing when the client keys differently once the create is done', function (): void {
    fakeSwapGemini(refuseFirst: false);
    useHoldingGemini();
    Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
        if (str_contains($event->request->url(), 'cachedContents')) {
            HoldingGemini::$held?->replaceHeaders(['x-goog-api-key' => 'key-b']);
        }
    });

    geminiSwapTurn('text', provider: 'holding-gemini');
    Event::forget(ResponseReceived::class);
    geminiSwapTurn('text', provider: 'holding-gemini');

    expect(referencedNames()[1])->toBe('cachedContents/owned-by-key-a-2');
});

/*
|--------------------------------------------------------------------------
| A handle is only referenced by the credential that created it
|--------------------------------------------------------------------------
|
| A retry callback is handed the live client and can change its credential
| between attempts. A generation that references a stored handle and is then
| retried under another credential would reference a resource that is not
| its own, so a client carrying a caller's retry callback looks up and stores
| nothing. Basic and digest auth are applied outside the headers a create is
| checked against, so such a client derives nothing either, rather than
| create a resource on every call that is never reused.
|
*/

/**
 * Fakes the provider: every create names the credential it was sent with,
 * and once armed, the next generation sent with $refuse is refused once.
 *
 * @param  Closure(ClientRequest): string  $credential
 */
function fakeRefusingGeneration(bool &$armed, string $refuse, Closure $credential): void
{
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$armed, &$created, $refuse, $credential) {
        if (str_contains($request->url(), 'oauth2.googleapis.com')) {
            return Http::response(['access_token' => 'minted']);
        }

        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.$credential($request).'-'.$created]);
        }

        if ($armed && $credential($request) === $refuse) {
            $armed = false;

            return Http::response(['error' => ['code' => 403]], 403);
        }

        if (str_contains($request->url(), 'streamGenerateContent')) {
            return Http::response('data: '.json_encode(scopeGenerationResponse())."\n\n");
        }

        return Http::response(scopeGenerationResponse());
    });
}

/**
 * Every generation that references a resource, refused or not, references
 * one created with the credential that generation was sent with.
 */
function expectNoForeignReference(array $wire): void
{
    $owner = [];

    foreach ($wire['creates'] as $create) {
        $owner[$create['name']] = $create['credential'];
    }

    foreach ($wire['generations'] as $generation) {
        if ($generation['references'] === null) {
            continue;
        }

        expect($owner)->toHaveKey($generation['references'])
            ->and($owner[$generation['references']])->toBe($generation['credential']);
    }
}

it('never sends a stored Gemini handle under a credential a retry callback swapped in', function (string $entry): void {
    $armed = false;
    fakeRefusingGeneration($armed, 'key-a', fn (ClientRequest $request): string => $request->header('x-goog-api-key')[0] ?? 'none');

    // An ordinary call stores key-a's handle.
    geminiSwapTurn($entry);

    // A key pool: the next key-a generation is refused and retried with key-b.
    $armed = true;
    geminiSwapTurn($entry, fn ($exception, $client): bool => (bool) $client->replaceHeaders(['x-goog-api-key' => 'key-b']));

    $wire = scopeWire();

    expect(array_column($wire['generations'], 'credential'))->toContain('key-b');
    expectNoForeignReference($wire);
})->with(['text', 'structured', 'stream']);

it('never sends a stored Vertex handle under a token a retry callback swapped in', function (): void {
    $armed = false;
    fakeRefusingGeneration($armed, 'Bearer token-a', fn (ClientRequest $request): string => $request->header('Authorization')[0] ?? 'none');
    $config = ['project_id' => 'project', 'region' => 'us-central1', 'access_token' => 'token-a'];

    scopeVertexTurn($config);

    $armed = true;
    Prism::text()->using(Provider::Vertex, 'gemini-2.0-flash', $config)
        ->withClientRetry(2, 0, fn ($exception, $client): bool => (bool) $client->withToken('token-b'))
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();

    $wire = scopeWire();

    expect(array_column($wire['generations'], 'credential'))->toContain('Bearer token-b');
    expectNoForeignReference($wire);
});

it('still stores and reuses one handle for a client whose retry runs no caller callback', function (): void {
    fakeSwapGemini(refuseFirst: false);

    foreach ([1, 2] as $turn) {
        Prism::text()->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'key-a'])
            ->withClientRetry(2, 0)
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    }

    expect(referencedNames())->toBe(['cachedContents/owned-by-key-a-1', 'cachedContents/owned-by-key-a-1']);
});

it('derives no resource for a client that uses the auth option', function (array $auth): void {
    fakeScopedProvider();

    foreach ([1, 2] as $turn) {
        scopeSend(Provider::Gemini, ['api_key' => 'shared-key'], 'text', ['auth' => $auth]);
    }

    $wire = scopeWire();

    expect($wire['creates'])->toBe([])
        ->and(array_column($wire['generations'], 'references'))->toBe([null, null]);
})->with([
    'basic auth' => [['user', 'one']],
    'credentials that are not UTF-8' => [['user', "pw\xFE"]],
]);

it('stores and reuses one handle when the client holds a query and the create sends it unchanged', function (array $clientOptions): void {
    $names = perCallTurns([], $clientOptions);

    expect($names)->toBe(['cachedContents/owned-by-key-a-1', 'cachedContents/owned-by-key-a-1']);
})->with([
    'an array' => [['query' => ['region' => 'eu', 'n' => '1000']]],
    'a string' => [['query' => 'region=eu&n=1000']],
]);

/*
|--------------------------------------------------------------------------
| A handle is sent only under the scope it was resolved for
|--------------------------------------------------------------------------
|
| A provider subclass's response hooks (afterResponse, throw, throwIf) or a
| retry delay closure can change the client's credential between attempts of
| one generation. Every attempt that carries a derived resource is checked
| as it goes out: one whose client no longer keys as it did when the
| resource was resolved is refused, never sent.
|
*/

/** Rotates the API key on a 429 through the named response hook. */
class HookRotatingGemini extends Gemini
{
    public static string $hook = 'afterResponse';

    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        $client = parent::client($options, $retry, $baseUrl);
        $rotate = function ($response) use ($client): bool {
            if ($response->status() === 429) {
                $client->replaceHeaders(['x-goog-api-key' => 'key-b']);
            }

            return true;
        };

        match (self::$hook) {
            'afterResponse' => $client->afterResponse($rotate),
            'throw' => $client->throw($rotate),
            'throwIf' => $client->throwIf($rotate),
            // A retry delay closure is handed only the attempt and the failure,
            // but a subclass can close over the client.
            default => $client->retry(2, fn (int $attempt, mixed $exception): int => $rotate($exception->response) ? 0 : 0),
        };

        return $client;
    }
}

/**
 * Fakes Gemini: creates name the key that sent them; once armed, the next
 * generation is answered 429 once.
 */
function fakeRateLimitedGeneration(bool &$armed): void
{
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$armed, &$created) {
        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.($request->header('x-goog-api-key')[0] ?? 'none').'-'.$created]);
        }

        if ($armed) {
            $armed = false;

            return Http::response(['error' => ['code' => 429]], 429);
        }

        return Http::response(scopeGenerationResponse());
    });
}

function hookRotatingTurn(string $hook): ?\Throwable
{
    HookRotatingGemini::$hook = $hook;
    app(PrismManager::class)->extend('hook-rotating-gemini', fn ($app, array $config): HookRotatingGemini => new HookRotatingGemini((string) ($config['api_key'] ?? ''), 'https://generativelanguage.googleapis.com/v1beta/models'), replace: true);

    try {
        Prism::text()->using('hook-rotating-gemini', 'gemini-2.0-flash', ['api_key' => 'key-a'])
            ->withClientRetry(2, 0)
            ->withMessages(scopeHintedMessages())
            ->withProviderOptions(['cacheStablePrefix' => true])
            ->asText();
    } catch (\Throwable $e) {
        return $e;
    }

    return null;
}

it('never sends a stored handle after a response hook swaps the credential', function (string $hook): void {
    $armed = false;
    fakeRateLimitedGeneration($armed);

    // An ordinary call stores key-a's handle.
    geminiSwapTurn('text');

    // The subclass's next key-a generation is rate limited and its hook moves the client to key-b.
    $armed = true;
    hookRotatingTurn($hook);

    $wire = scopeWire();

    // The hook ran: an attempt was rate limited after the stored handle was made.
    expect($wire['creates'])->toHaveCount(1)
        ->and(count($wire['generations']))->toBeGreaterThanOrEqual(2);
    expectNoForeignReference($wire);
})->with(['afterResponse', 'throw', 'throwIf', 'retryDelay']);

it('never sends a just-created handle after a response hook swaps the credential', function (): void {
    $armed = true;
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$armed, &$created) {
        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/owned-by-'.($request->header('x-goog-api-key')[0] ?? 'none').'-'.$created]);
        }

        if ($armed) {
            $armed = false;

            return Http::response(['error' => ['code' => 429]], 429);
        }

        return Http::response(scopeGenerationResponse());
    });

    $failure = hookRotatingTurn('retryDelay');
    $wire = scopeWire();

    expect($wire['creates'])->toHaveCount(1)
        ->and(array_filter($wire['generations'], fn (array $generation): bool => $generation['credential'] === 'key-b' && $generation['references'] !== null))->toBe([])
        ->and($failure)->toBeInstanceOf(PrismCachedContentRefusedException::class);
    expectNoForeignReference($wire);
});

it('refuses, rather than sends, an attempt whose client no longer keys as when its handle was resolved', function (): void {
    $armed = false;
    fakeRateLimitedGeneration($armed);
    geminiSwapTurn('text');

    $armed = true;
    $failure = hookRotatingTurn('retryDelay');

    $sentUnderB = array_filter(scopeWire()['generations'], fn (array $generation): bool => $generation['credential'] === 'key-b' && $generation['references'] !== null);

    expect($sentUnderB)->toBe([])
        ->and($failure)->toBeInstanceOf(PrismCachedContentRefusedException::class);
});

it('still sends a stored handle when nothing changes between attempts', function (): void {
    $armed = false;
    fakeRateLimitedGeneration($armed);
    geminiSwapTurn('text');

    // A plain retry of a rate-limited generation keeps its handle.
    $armed = true;
    Prism::text()->using(Provider::Gemini, 'gemini-2.0-flash', ['api_key' => 'key-a'])
        ->withClientRetry(2, 0)
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();

    expect(referencedNames())->toBe(['cachedContents/owned-by-key-a-1', 'cachedContents/owned-by-key-a-1', 'cachedContents/owned-by-key-a-1']);
});

/*
|--------------------------------------------------------------------------
| A refused store is not repeated on every identical request
|--------------------------------------------------------------------------
*/

it('creates at most one resource over two identical turns whose create is not sent as the client holds it', function (array $clientOptions): void {
    fakeScopedProvider();

    foreach ([1, 2] as $turn) {
        scopeSend(Provider::Gemini, ['api_key' => 'shared-key'], 'text', $clientOptions);
    }

    expect(count(scopeWire()['creates']))->toBeLessThanOrEqual(1);
})->with([
    'a query string Guzzle re-encodes' => [['query' => 'key=a b']],
    'a raw non-ASCII query string' => [['query' => "key=\u{e4}"]],
]);

it('creates at most one resource over two identical turns whose create is redirected to another query', function (): void {
    $created = 0;
    Http::fake(function (ClientRequest $request) use (&$created) {
        if (str_contains($request->url(), 'cachedContents') && ! str_contains($request->url(), 'key=')) {
            return Http::response('', 307, ['Location' => 'https://generativelanguage.googleapis.com/v1beta/cachedContents?key=key-z']);
        }

        if (str_contains($request->url(), 'cachedContents')) {
            $created++;

            return Http::response(['name' => 'cachedContents/resource-'.$created]);
        }

        return Http::response(scopeGenerationResponse());
    });

    foreach ([1, 2] as $turn) {
        scopeSend(Provider::Gemini, ['api_key' => 'shared-key'], 'text');
    }

    expect($created)->toBeLessThanOrEqual(1);
});

/*
|--------------------------------------------------------------------------
| Proxies and multi-valued headers
|--------------------------------------------------------------------------
*/

/** Builds a client exactly as a Prism provider starts one. */
class ScopeClientFactory
{
    use InitializesClient;

    public function make(): PendingRequest
    {
        return $this->baseClient()->baseUrl('https://generativelanguage.googleapis.com/v1beta/models');
    }
}

it('stores nothing from a create sent through a per-call proxy the client does not hold', function (): void {
    $seen = [];
    Http::fake(function (ClientRequest $request, array $options) use (&$seen) {
        $seen[] = $options['proxy'] ?? null;

        return Http::response(['name' => 'cachedContents/r']);
    });
    $base = 'https://generativelanguage.googleapis.com/v1beta/models';
    $client = (new ScopeClientFactory)->make()->withHeaders(['x-goog-api-key' => 'key-a']);
    $scope = fn (): ?string => CachedContentScope::key('gemini', $client, $base, 'c');
    $key = $scope();

    [, $stored] = CachedContentScope::createFor($client, $scope, (string) $key, fn (): string => (string) $client->send('POST', 'cachedContents', ['proxy' => 'http://tenant-b@egress.local:3128', 'json' => []])->json('name'));

    expect($seen[0])->toBe('http://tenant-b@egress.local:3128')
        ->and($stored)->toBeFalse();
});

it('still stores a create sent through the proxy the client holds', function (): void {
    Http::fake(fn () => Http::response(['name' => 'cachedContents/r']));
    $base = 'https://generativelanguage.googleapis.com/v1beta/models';
    $client = (new ScopeClientFactory)->make()->withHeaders(['x-goog-api-key' => 'key-a'])->withOptions(['proxy' => 'http://tenant-a@egress.local:3128']);
    $scope = fn (): ?string => CachedContentScope::key('gemini', $client, $base, 'c');
    $key = $scope();

    [, $stored] = CachedContentScope::createFor($client, $scope, (string) $key, fn (): string => (string) $client->post('cachedContents', [])->json('name'));

    expect($key)->not->toBeNull()
        ->and($stored)->toBeTrue();
});

it('derives no key for a header with more than one value', function (array $headers): void {
    $base = 'https://generativelanguage.googleapis.com/v1beta/models';
    $client = (new ScopeClientFactory)->make()->withHeaders($headers);

    expect(CachedContentScope::key('gemini', $client, $base, 'c'))->toBeNull();
})->with([
    'the credential header' => [['x-goog-api-key' => ['key-a', 'key-b']]],
    'the credential header, the other order' => [['x-goog-api-key' => ['key-b', 'key-a']]],
    'another header' => [['x-goog-api-key' => 'key-a', 'x-goog-user-project' => ['proj-1', 'proj-2']]],
    'two spellings of one header' => [['x-goog-api-key' => 'key-a', 'X-Goog-Api-Key' => 'key-b']],
]);

/*
|--------------------------------------------------------------------------
| Vertex requests go through the provider's client() extension point
|--------------------------------------------------------------------------
*/

/** Sends through a private endpoint with an audit header, as a deployment might. */
class PrivateEndpointVertex extends Vertex
{
    public static bool $rotateOnRetry = false;

    protected function client(array $options = [], array $retry = []): PendingRequest
    {
        $client = parent::client($options, $retry)->withHeaders(['X-Audit-Tenant' => 'tenant-a']);

        if (self::$rotateOnRetry) {
            // A retry delay closure that moves the client to another token.
            return $client->retry(2, function (int $attempt, mixed $exception) use ($client): int {
                $client->withToken('token-b');

                return 0;
            });
        }

        return $client->baseUrl('https://vertex.private.example.test/v1/projects/project/locations/us-central1/publishers/google/models');
    }
}

function usePrivateEndpointVertex(): array
{
    app(PrismManager::class)->extend('private-vertex', fn ($app, array $config): PrivateEndpointVertex => new PrivateEndpointVertex('project', 'us-central1', 'token-a'), replace: true);

    return ['project_id' => 'project', 'region' => 'us-central1', 'access_token' => 'token-a'];
}

it('sends every Vertex request through the client a provider subclass builds', function (string $entry): void {
    PrivateEndpointVertex::$rotateOnRetry = false;
    fakeScopedProvider();
    $config = usePrivateEndpointVertex();

    $pending = match ($entry) {
        'structured' => Prism::structured()->withSchema(new ObjectSchema('result', 'The result', [new StringSchema('answer', 'The answer')], ['answer'])),
        default => Prism::text(),
    };
    $pending = $pending->using('private-vertex', 'gemini-2.0-flash', $config)
        ->withMessages(scopeHintedMessages())
        ->withProviderOptions(['cacheStablePrefix' => true]);

    match ($entry) {
        'structured' => $pending->asStructured(),
        'stream' => iterator_to_array($pending->asStream(), false),
        default => $pending->asText(),
    };

    $sent = Http::recorded()->map(fn (array $pair): array => [
        'host' => parse_url((string) $pair[0]->url(), PHP_URL_HOST),
        'audit' => $pair[0]->header('X-Audit-Tenant'),
    ])->all();

    // The subclass's endpoint differs from the scoped one, so nothing is
    // derived, and the generation goes out where the subclass sends it.
    expect($sent)->toBe([['host' => 'vertex.private.example.test', 'audit' => ['tenant-a']]]);
})->with(['text', 'structured', 'stream']);

it('still refuses a stored Vertex handle after a subclass client moves to another token', function (): void {
    $armed = false;
    fakeRefusingGeneration($armed, 'Bearer token-a', fn (ClientRequest $request): string => $request->header('Authorization')[0] ?? 'none');
    $config = usePrivateEndpointVertex();
    PrivateEndpointVertex::$rotateOnRetry = true;

    // An ordinary call through the subclass stores token-a's handle.
    $send = function () use ($config): ?\Throwable {
        try {
            Prism::text()->using('private-vertex', 'gemini-2.0-flash', $config)
                ->withMessages(scopeHintedMessages())
                ->withProviderOptions(['cacheStablePrefix' => true])
                ->asText();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    };
    $send();

    // The next generation is refused once and the subclass moves to token-b.
    $armed = true;
    $failure = $send();
    PrivateEndpointVertex::$rotateOnRetry = false;
    $wire = scopeWire();

    expect($wire['creates'])->toHaveCount(1)
        ->and($failure)->toBeInstanceOf(PrismCachedContentRefusedException::class);
    expectNoForeignReference($wire);
});

/*
|--------------------------------------------------------------------------
| Guarded clients are released
|--------------------------------------------------------------------------
*/

it('keeps no client alive after many guarded requests', function (): void {
    $count = fn (string $name): int => count((new ReflectionProperty(CachedContentScope::class, $name))->getValue() ?? []);
    // Clients an earlier test still holds on purpose are not this test's.
    gc_collect_cycles();
    $before = ['sends' => $count('sends'), 'baselines' => $count('baselines')];

    fakeScopedProvider();

    for ($turn = 0; $turn < 1000; $turn++) {
        scopeSend(Provider::Gemini, ['api_key' => 'shared-key'], 'text');
    }

    // One create, then 999 requests that each carried the guarded handle.
    expect(scopeWire()['creates'])->toHaveCount(1);

    Http::fake();
    gc_collect_cycles();

    expect(['sends' => $count('sends'), 'baselines' => $count('baselines')])->toBe($before);
});
