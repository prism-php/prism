<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use ReflectionException;
use ReflectionProperty;
use WeakMap;
use WeakReference;

/**
 * The cache key for a derived `cachedContents` resource handle.
 *
 * A handle is a provider resource that belongs to the credential that created
 * it. The application cache it is remembered in is shared by every credential
 * the application uses, so the key must say whose handle it is, not only what
 * content it holds. The same content under a different credential, endpoint or
 * provider is a different resource.
 *
 * The scope is read from the CLIENT the request goes out on, not from the
 * provider's configuration, so a per-call credential or URL scopes the handle
 * exactly as it scopes the request. It FAILS CLOSED: every header and every
 * client option is part of the scope except a short list known to carry no
 * identity (timeouts, error handling, tracing and content negotiation), and
 * when an option cannot be read as plain data (a cookie jar, a custom handler,
 * a closure), when global HTTP middleware is registered (it can add a
 * credential this class never sees), when the client uses the `auth` option
 * (applied by the transport, outside the headers a create is checked
 * against), when a caller's retry callback can change the client between
 * attempts, or when the endpoint is unknown, there is no key at all and the
 * caller derives no resource. A
 * credential this class has never heard of therefore costs a resource write,
 * never another tenant's handle.
 *
 * A provider that MINTS a short-lived token from a long-lived source credential
 * (a Vertex service account or an authorized user) passes that source's stable
 * identity together with the exact header value it minted. The minted header is
 * then scoped by the identity, so a fresh token per request still reuses the
 * handle. Any other value in that header, such as a per-call override, is
 * scoped by its own value as before.
 *
 * ONE-WAY. The credential is hashed together with everything else into a single
 * digest; neither the credential nor a digest of it alone appears in the key,
 * and nothing here logs. A caller-supplied token that rotates stops matching
 * its previous handle, which costs one extra resource write and never hands
 * one credential another's resource.
 */
class CachedContentScope
{
    /**
     * Stored under a key, in place of a resource name, once a create for that
     * key went out otherwise than the client holds it: until it expires, that
     * key derives no resource, so a refused store is not repeated as a new
     * billable resource on every identical request.
     */
    public const REFUSED = '!refused';

    /** Header names, lowercased, that carry no identity: tracing and content negotiation. */
    protected const IGNORED_HEADERS = [
        'accept',
        'accept-encoding',
        'b3',
        'baggage',
        'content-type',
        'request-id',
        'sentry-trace',
        'traceparent',
        'tracestate',
        'uber-trace-id',
        'user-agent',
        'x-amzn-trace-id',
        'x-b3-flags',
        'x-b3-parentspanid',
        'x-b3-sampled',
        'x-b3-spanid',
        'x-b3-traceid',
        'x-cloud-trace-context',
        'x-correlation-id',
        'x-datadog-origin',
        'x-datadog-parent-id',
        'x-datadog-sampling-priority',
        'x-datadog-tags',
        'x-datadog-trace-id',
        'x-request-id',
    ];

    /** Client options that carry no identity: timing, error handling and transfer observers. */
    protected const IGNORED_OPTIONS = [
        'connect_timeout',
        'debug',
        'decode_content',
        'delay',
        'expect',
        'http_errors',
        'on_headers',
        'on_stats',
        'prism_default_timeout',
        'progress',
        'read_timeout',
        'sink',
        'stream',
        'synchronous',
        'timeout',
    ];

    /**
     * Client options that can carry a credential without appearing in the
     * request's headers or URL, compared on every attempt a create sends.
     */
    protected const TRANSPORT_CREDENTIAL_OPTIONS = ['cert', 'cookies', 'curl', 'proxy', 'ssl_key', 'stream_context'];

    /** @var WeakMap<PendingRequest, array{middleware: list<mixed>, beforeSending: list<mixed>, responseHooks: list<mixed>}>|null */
    protected static ?WeakMap $baselines = null;

    /**
     * Held weakly: the client's own middleware keeps its watcher alive, and
     * a watcher holds the guards that refer back to the client, so a strong
     * value here would keep the client alive through its own entry.
     *
     * @var WeakMap<PendingRequest, WeakReference<CachedContentSends>>|null
     */
    protected static ?WeakMap $sends = null;

    /** @var WeakMap<PendingRequest, true>|null clients a caller's retry callback has been handed */
    protected static ?WeakMap $exposed = null;

    /** @var WeakMap<Closure, true>|null retry predicates Prism built that run no caller code */
    protected static ?WeakMap $ownRetryPredicates = null;

    /**
     * Records the state of a client as Prism built it, beyond its options:
     * its middleware and beforeSending callbacks. A client with no record, or
     * whose state no longer matches it, derives no resource.
     *
     * @internal
     */
    public static function baseline(PendingRequest $client, ?CachedContentSends $sends = null): PendingRequest
    {
        // Only a client from Laravel's own factory, with no global middleware,
        // starts from a state this class knows: a factory subclass, or global
        // middleware, can add hooks before this record is taken.
        if (! static::factoryIsPlain()) {
            return $client;
        }

        $hooks = static::fingerprint($client);

        if ($hooks !== null) {
            if (! static::$baselines instanceof WeakMap) {
                /** @var WeakMap<PendingRequest, array{middleware: list<mixed>, beforeSending: list<mixed>, responseHooks: list<mixed>}> $fresh */
                $fresh = new WeakMap;
                static::$baselines = $fresh;
            }

            static::$baselines[$client] = $hooks;

            if ($sends instanceof CachedContentSends) {
                if (! static::$sends instanceof WeakMap) {
                    /** @var WeakMap<PendingRequest, WeakReference<CachedContentSends>> $watch */
                    $watch = new WeakMap;
                    static::$sends = $watch;
                }

                static::$sends[$client] = WeakReference::create($sends);
            }
        }

        return $client;
    }

    /**
     * Records that caller code was handed this client (a retry callback
     * receives it). From then on the caller can change and restore it around
     * any request, so no resource created on it is stored.
     *
     * @internal
     */
    public static function exposed(PendingRequest $client): void
    {
        if (! static::$exposed instanceof WeakMap) {
            /** @var WeakMap<PendingRequest, true> $fresh */
            $fresh = new WeakMap;
            static::$exposed = $fresh;
        }

        static::$exposed[$client] = true;
    }

    /**
     * Records a retry predicate Prism built that runs no caller code and never
     * sees the client. Any other retry predicate on a client means caller code
     * can change the client between attempts, so that client derives no key.
     *
     * @internal
     */
    public static function ownRetryPredicate(Closure $predicate): Closure
    {
        if (! static::$ownRetryPredicates instanceof WeakMap) {
            /** @var WeakMap<Closure, true> $fresh */
            $fresh = new WeakMap;
            static::$ownRetryPredicates = $fresh;
        }

        static::$ownRetryPredicates[$predicate] = true;

        return $predicate;
    }

    /**
     * Creates a resource and says whether it may be stored under $key: only
     * if every attempt the create sent went out with the credential and
     * endpoint $key names, read from the request as it was sent, the client
     * still keys the same afterwards, and no caller code was ever handed the
     * client. Anything else is refused: the resource is still used for this
     * request, but not stored.
     *
     * The third value says whether an attempt the create sent failed that
     * check, in which case the caller stops deriving for $key.
     *
     * @param  Closure(): ?string  $scope  the key for the client as it is now
     * @param  Closure(): string  $create
     * @return array{0: string, 1: bool, 2: bool}
     *
     * @internal
     */
    public static function createFor(PendingRequest $client, Closure $scope, string $key, Closure $create): array
    {
        $sends = static::sendsFor($client);

        if (! $sends instanceof CachedContentSends) {
            return [$create(), false, false];
        }

        $sends->watch(fn (RequestInterface $request, array $options): bool => $scope() === $key && static::sentAsHeld($client, $request, $options));

        try {
            $name = $create();
        } finally {
            $sent = $sends->finish();
        }

        $exposed = static::$exposed instanceof WeakMap && isset(static::$exposed[$client]);

        return [$name, $sent && ! $exposed && $scope() === $key, $sends->failedCheck()];
    }

    /**
     * Binds a derived resource to $key, the key it was looked up or created
     * under: every later attempt this client sends carrying $name is refused,
     * before it is sent, unless the client still keys as $key. False when the
     * client cannot be watched or no longer keys as $key now, in which case
     * $name must not be sent at all.
     *
     * @param  Closure(): ?string  $scope  the key for the client as it is now
     *
     * @internal
     */
    public static function guard(PendingRequest $client, string $name, Closure $scope, string $key): bool
    {
        $sends = static::sendsFor($client);

        if (! $sends instanceof CachedContentSends) {
            return false;
        }

        if ($scope() !== $key) {
            return false;
        }

        $sends->guard($name, fn (): bool => $scope() === $key);

        return true;
    }

    /**
     * The cache key, or null when the client carries an option that cannot be
     * read as plain data, in which case no resource may be derived.
     *
     * @param  string  $provider  e.g. "gemini", "vertex"
     * @param  string  $baseUrl  the base URL the request is sent to
     * @param  string  $content  the model, ttl and mapped prefix, already serialised
     * @param  array{header: string, identity: string}|null  $minted  the authorization value the provider minted, and the stable identity of the credential it minted it from
     */
    public static function key(string $provider, PendingRequest $client, string $baseUrl, string $content, #[\SensitiveParameter] ?array $minted = null): ?string
    {
        // An unknown endpoint cannot scope a handle.
        if (trim($baseUrl) === '') {
            return null;
        }

        // Global HTTP middleware, or a factory that is not Laravel's own, can
        // add a credential after this class reads the client, so what is read
        // here would not be the whole scope.
        if (! static::factoryIsPlain()) {
            return null;
        }

        // So can middleware or a beforeSending callback added to this client
        // after Prism built it, for example by a provider subclass.
        if (static::carriesUnreadHooks($client)) {
            return null;
        }

        // A retry predicate that runs caller code is handed the live client
        // between attempts and can change its credential, so a handle looked
        // up or created now could be sent, on a retry, by another credential.
        if (static::runsCallerRetryCode($client)) {
            return null;
        }

        // Basic and digest auth are applied by the transport, outside the
        // headers this class compares, so a create sent with them could never
        // be confirmed and stored. Such a client derives no resource at all.
        if (array_key_exists('auth', $client->getOptions())) {
            return null;
        }

        // The handle is scoped by the endpoint it is created on; a client that
        // sends somewhere else (a subclass, or a retry callback that moved it)
        // would reference it from there.
        if (! static::sendsTo($client, $baseUrl)) {
            return null;
        }

        $material = static::credentialMaterial($client, $minted);

        if ($material === null) {
            return null;
        }

        // serialize(), not JSON: a credential need not be valid UTF-8, and two
        // different byte strings must never encode alike.
        $scope = serialize([
            'provider' => $provider,
            'base_url' => rtrim($baseUrl, '/'),
            'credential' => $material,
            'content' => $content,
        ]);

        // Keyed with the application key where there is one, so a reader of
        // the cache store's key names cannot test guesses of a weak credential.
        $secret = config('app.key');

        return 'prism:'.$provider.':cached-content:'.(is_string($secret) && $secret !== ''
            ? hash_hmac('sha256', $scope, $secret)
            : hash('sha256', $scope));
    }

    protected static function sendsFor(PendingRequest $client): ?CachedContentSends
    {
        $held = static::$sends instanceof WeakMap ? (static::$sends[$client] ?? null) : null;

        return $held?->get();
    }

    /**
     * Whether a request went out with exactly the headers, query and
     * transport credentials the client holds: what the key was read from is
     * what was sent.
     *
     * @param  array<array-key, mixed>  $options  the options it was sent with
     */
    protected static function sentAsHeld(PendingRequest $client, RequestInterface $request, array $options): bool
    {
        $held = $client->getOptions();

        // Basic auth is turned into a header on the way out, so the two
        // cannot be compared; such a create is not stored.
        if (array_key_exists('auth', $held) || array_key_exists('auth', $options)) {
            return false;
        }

        $expected = [];

        foreach (is_array($held['headers'] ?? null) ? $held['headers'] : [] as $name => $value) {
            $lower = strtolower(trim((string) $name));

            if (in_array($lower, static::IGNORED_HEADERS, true)) {
                continue;
            }

            foreach (is_array($value) ? $value : [$value] as $one) {
                $expected[$lower][] = is_scalar($one) ? (string) $one : $one;
            }
        }

        $sent = [];

        foreach ($request->getHeaders() as $name => $values) {
            $lower = strtolower((string) $name);
            if (in_array($lower, static::IGNORED_HEADERS, true)) {
                continue;
            }
            if (in_array($lower, ['host', 'content-length'], true)) {
                continue;
            }

            $sent[$lower] = $values;
        }

        ksort($expected);
        ksort($sent);

        if ($expected !== $sent) {
            return false;
        }

        // Compared as the raw query string, built from the held value exactly
        // as Guzzle builds it: byte for byte, never as parsed values, which
        // can compare equal while being sent differently.
        $heldQuery = $held['query'] ?? '';

        if (is_array($heldQuery)) {
            $heldQuery = http_build_query($heldQuery, '', '&', PHP_QUERY_RFC3986);
        }

        if (! is_string($heldQuery) || $heldQuery !== $request->getUri()->getQuery()) {
            return false;
        }

        foreach (static::TRANSPORT_CREDENTIAL_OPTIONS as $name) {
            if (array_key_exists($name, $held)) {
                if (! array_key_exists($name, $options) || $held[$name] !== $options[$name]) {
                    return false;
                }

                continue;
            }

            // Not set on the client: the request may carry only the defaults
            // (Laravel's empty cookie jar; Guzzle's proxy from the
            // environment), never a value of its own.
            $sentValue = $options[$name] ?? null;

            // Exactly the proxy a Guzzle client takes from the environment
            // when none is configured, read from Guzzle itself; any other
            // proxy is a value the key never saw.
            if ($name === 'proxy' && $sentValue !== null && $sentValue === static::guzzleDefaultProxy()) {
                continue;
            }

            // Exactly Guzzle's own jar, empty: a subclass can add a cookie as
            // the request goes out whatever it counts.
            if ($name === 'cookies' && $sentValue instanceof CookieJar && $sentValue::class === CookieJar::class && $sentValue->count() === 0) {
                continue;
            }

            if (! in_array($sentValue, [null, false, '', []], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the client carries a retry predicate other than one Prism built
     * that runs no caller code, or one has already been handed the client.
     */
    protected static function runsCallerRetryCode(PendingRequest $client): bool
    {
        if (static::$exposed instanceof WeakMap && isset(static::$exposed[$client])) {
            return true;
        }

        try {
            $predicate = (new ReflectionProperty(PendingRequest::class, 'retryWhenCallback'))->getValue($client);
        } catch (ReflectionException) {
            return true;
        }

        if ($predicate === null) {
            return false;
        }

        return ! ($predicate instanceof Closure && static::$ownRetryPredicates instanceof WeakMap && isset(static::$ownRetryPredicates[$predicate]));
    }

    /**
     * The proxy option a Guzzle client is given by default (from the process
     * environment), or null when there is none or it cannot be read.
     */
    protected static function guzzleDefaultProxy(): mixed
    {
        try {
            $config = (new ReflectionProperty(GuzzleClient::class, 'config'))->getValue(new GuzzleClient);
        } catch (ReflectionException) {
            return null;
        }

        return is_array($config) ? ($config['proxy'] ?? null) : null;
    }

    protected static function sendsTo(PendingRequest $client, string $baseUrl): bool
    {
        try {
            $clientBase = (new ReflectionProperty(PendingRequest::class, 'baseUrl'))->getValue($client);
        } catch (ReflectionException) {
            return false;
        }

        return is_string($clientBase) && rtrim($clientBase, '/') === rtrim($baseUrl, '/');
    }

    protected static function factoryIsPlain(): bool
    {
        $factory = Http::getFacadeRoot();

        return is_object($factory) && $factory::class === Factory::class && Http::getGlobalMiddleware() === [];
    }

    protected static function carriesUnreadHooks(PendingRequest $client): bool
    {
        $baseline = static::$baselines[$client] ?? null;
        $current = static::fingerprint($client);

        if ($baseline === null || $current === null) {
            return true;
        }
        if (! static::sameHooks($baseline['middleware'], $current['middleware'])) {
            return true;
        }
        if (! static::sameHooks($baseline['responseHooks'], $current['responseHooks'])) {
            return true;
        }

        return ! static::sameHooks($baseline['beforeSending'], $current['beforeSending']);
    }

    /**
     * The same hooks, in the same order: each object the very instance it was
     * (a replaced hook is a different instance, even of the same class), each
     * other value identical.
     *
     * @param  list<mixed>  $recorded
     * @param  list<mixed>  $current
     */
    protected static function sameHooks(array $recorded, array $current): bool
    {
        if (count($recorded) !== count($current)) {
            return false;
        }

        foreach ($recorded as $index => $entry) {
            $now = $current[$index];

            if ($entry instanceof WeakReference) {
                if (! $now instanceof WeakReference || $entry->get() === null || $entry->get() !== $now->get()) {
                    return false;
                }

                continue;
            }

            if ($now instanceof WeakReference || $entry !== $now) {
                return false;
            }
        }

        return true;
    }

    /**
     * The client state that options do not show and that can carry a
     * credential or change the endpoint, or null when any of it is in a form
     * this class cannot compare (which then derives nothing):
     *
     * - the class: a subclass can send however it likes;
     * - a Guzzle client or handler set on it, which sends with its own
     *   defaults and transport;
     * - URL template parameters, which change the endpoint after the base URL
     *   is read;
     * - which middleware, beforeSending callbacks and response hooks
     *   (afterResponse, throw and throwIf callbacks) it carries, by identity:
     *   each object held weakly, so it is compared as the same instance and
     *   never kept alive by this record.
     *
     * @return array{middleware: list<mixed>, beforeSending: list<mixed>, responseHooks: list<mixed>}|null
     */
    protected static function fingerprint(PendingRequest $client): ?array
    {
        if ($client::class !== PendingRequest::class) {
            return null;
        }

        try {
            $read = fn (string $name): mixed => (new ReflectionProperty(PendingRequest::class, $name))->getValue($client);

            $middleware = $read('middleware');
            $beforeSending = $read('beforeSendingCallbacks');
            // afterResponse() is not in every supported Laravel release.
            $afterResponse = property_exists(PendingRequest::class, 'afterResponseCallbacks') ? $read('afterResponseCallbacks') : [];
            $throwHooks = [$read('throwCallback'), $read('throwIfCallback')];

            if ($read('client') !== null || $read('handler') !== null || $read('urlParameters') !== []) {
                return null;
            }
        } catch (ReflectionException) {
            return null;
        }

        if (! is_iterable($middleware) || ! is_iterable($beforeSending) || ! is_iterable($afterResponse)) {
            return null;
        }

        $identities = function (iterable $hooks): array {
            $entries = [];

            foreach ($hooks as $hook) {
                $entries[] = is_object($hook) ? WeakReference::create($hook) : $hook;
            }

            return $entries;
        };

        return [
            'middleware' => $identities($middleware),
            'beforeSending' => $identities($beforeSending),
            'responseHooks' => [...$identities($afterResponse), ...$identities($throwHooks)],
        ];
    }

    /**
     * @param  array{header: string, identity: string}|null  $minted
     * @return array<string, mixed>|null
     */
    protected static function credentialMaterial(PendingRequest $client, #[\SensitiveParameter] ?array $minted = null): ?array
    {
        $options = $client->getOptions();
        $material = [];

        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];

        foreach ($headers as $name => $value) {
            $lower = strtolower(trim((string) $name));

            if (in_array($lower, static::IGNORED_HEADERS, true)) {
                continue;
            }

            // Every value under every spelling of the name: two spellings are
            // two headers on the wire, and both decide whose request it is.
            foreach (is_array($value) ? $value : [$value] as $one) {
                $material['header:'.$lower][] = $lower === 'authorization' && $minted !== null && $one === $minted['header']
                    ? ['minted-from' => $minted['identity']]
                    : $one;
            }
        }

        // More than one value under one name (two values, or two spellings):
        // which one the provider reads depends on how the values are joined
        // and ordered on the wire, so such a client derives nothing.
        foreach ($material as $values) {
            if (count($values) > 1) {
                return null;
            }
        }

        foreach ($options as $name => $value) {
            if ($name === 'headers') {
                continue;
            }
            if (in_array($name, static::IGNORED_OPTIONS, true)) {
                continue;
            }
            $material['option:'.$name] = $value;
        }

        if (! static::isPlainData($material)) {
            return null;
        }

        ksort($material);

        return $material;
    }

    /**
     * Scalars, nulls and arrays of them only: anything else (an object, a
     * closure, a resource) cannot be compared by value, so it cannot scope.
     */
    protected static function isPlainData(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! static::isPlainData($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_scalar($value);
    }
}
