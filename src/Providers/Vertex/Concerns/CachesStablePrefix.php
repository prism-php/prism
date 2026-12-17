<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Vertex\Concerns;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Prism\Prism\Contracts\DeclaresCacheStability;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Support\CachedContentScope;
use Prism\Prism\Support\CacheHints;

/**
 * Vertex's half of create-and-reference caching.
 *
 * The rules that are ABOUT THE DECLARATION -- where the stable prefix ends,
 * what a ttl string means -- live in {@see CacheHints} and are shared with
 * every provider, so two providers cannot end up disagreeing about what
 * "stable" meant. What is genuinely Vertex's own is here: a `cachedContents`
 * resource hangs off the PROJECT and LOCATION rather than a global path, and
 * the model is named by its full publisher path.
 *
 * Opt-in for the same reason as Gemini's: creating the resource is a billable
 * request, and a hint is a statement about content, never permission to spend.
 */
trait CachesStablePrefix
{
    /**
     * @param  array<int, Message>  $messages
     * @param  array<string, mixed>  $providerOptions
     * @return array{0: array<int, Message>, 1: string|null}
     */
    protected function resolveStablePrefix(array $messages, array $providerOptions, string $model): array
    {
        $name = $providerOptions['cachedContentName'] ?? null;

        if (is_string($name) && $name !== '') {
            return [$messages, $name];
        }

        if (($providerOptions['cacheStablePrefix'] ?? false) === false) {
            return [$messages, null];
        }

        [$prefix, $rest] = CacheHints::split($messages);

        if ($prefix === [] || $rest === []) {
            return [$messages, null];
        }

        $ttl = $this->cachedPrefixTtl($prefix, $providerOptions);
        // Scoped by the credential and the project/location endpoint the
        // request goes out on: a handle belongs to whoever created it, and the
        // application cache is shared by every credential the app uses.
        $minted = $this->cacheMintedCredential();

        // A class that does not say how its token was obtained derives nothing.
        if ($minted === false) {
            return [$messages, null];
        }

        $content = $model.'|'.$ttl.'|'.json_encode((new MessageMap($prefix, []))(), JSON_THROW_ON_ERROR);
        $scope = fn (): ?string => CachedContentScope::key('vertex', $this->client, $this->cacheBaseUrl(), $content, $minted);
        $key = $scope();

        // A client the scope cannot read, or whose retry callback could send
        // this request again under another credential, gets no derived
        // resource at all: none is looked up, none is created.
        if ($key === null) {
            return [$messages, null];
        }

        $name = Cache::get($key);

        // A create for this key went out otherwise than the client holds it:
        // deriving again would only create another resource that is not stored.
        if ($name === CachedContentScope::REFUSED) {
            return [$messages, null];
        }

        // Sent only while the client still keys as it does now: an attempt
        // after a hook or retry changed its credential is refused, not sent.
        if (is_string($name) && $name !== '') {
            return CachedContentScope::guard($this->client, $name, $scope, $key) ? [$rest, $name] : [$messages, null];
        }

        // Stored only if the create went out, on every attempt, with the
        // credential and endpoint the key names, read from the request as it
        // was sent: code holding the client can change it during the create
        // and put it back afterwards.
        [$name, $storable, $refused] = CachedContentScope::createFor($this->client, $scope, $key, fn (): string => $this->createCachedContent($prefix, $model, $ttl));

        if ($name !== '' && $storable) {
            Cache::put($key, $name, max(1, $ttl - 60));
        } elseif ($refused) {
            Cache::put($key, CachedContentScope::REFUSED, max(1, $ttl - 60));
        }

        // Used for this request only when the create went out as the client
        // holds it and the client still keys as it did: otherwise the
        // resource may not be the credential's that would send it.
        if ($name === '' || $refused || ! CachedContentScope::guard($this->client, $name, $scope, $key)) {
            return [$messages, null];
        }

        return [$rest, $name];
    }

    /**
     * @param  array<int, Message>  $prefix
     * @param  array<string, mixed>  $providerOptions
     */
    protected function cachedPrefixTtl(array $prefix, array $providerOptions): int
    {
        if (is_int($providerOptions['cacheStablePrefix'] ?? null)) {
            return max(60, $providerOptions['cacheStablePrefix']);
        }

        foreach ($prefix as $message) {
            if ($message instanceof DeclaresCacheStability && is_string($message->cacheTtl()) && $message->cacheTtl() !== '') {
                return CacheHints::ttlToSeconds($message->cacheTtl());
            }
        }

        return 3600;
    }

    /**
     * @param  array<int, Message>  $prefix
     */
    protected function createCachedContent(array $prefix, string $model, int $ttl): string
    {
        // ABSOLUTE. This client's base URL ends in
        // `.../locations/{region}/publishers/google/models`, because every
        // generation path does. `cachedContents` hangs off the LOCATION, two
        // segments higher, so a relative post would land somewhere that does
        // not exist -- and a test fake matching "*cachedContents*" would accept
        // that URL without complaint. The test pins the exact one.
        $base = rtrim($this->cacheBaseUrl(), '/');
        $location = (string) preg_replace('#/publishers/google/models$#', '', $base);

        /** @var Response $response */
        $response = $this->client->post($location.'/cachedContents', Arr::whereNotNull([
            'model' => $base.'/'.$model,
            ...(new MessageMap($prefix, []))(),
            'ttl' => $ttl.'s',
        ]));

        $name = data_get($response->json(), 'name');

        return is_string($name) ? $name : '';
    }

    /** The provider's base URL, which knows the project and region. */
    abstract protected function cacheBaseUrl(): string;

    /**
     * The authorization value the provider minted for this request, and the
     * stable identity of the credential it was minted from; null when the
     * caller supplied the token. False, the default, when the class does not
     * say, in which case no resource is derived.
     *
     * @return array{header: string, identity: string}|false|null
     */
    protected function cacheMintedCredential(): array|false|null
    {
        return false;
    }
}
