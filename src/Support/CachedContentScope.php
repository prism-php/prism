<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Illuminate\Http\Client\PendingRequest;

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
 * exactly as it scopes the request. It covers the authentication headers, any
 * credential-bearing Guzzle and cURL options, and the base URL, which on
 * Vertex carries the project and location.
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
    /** Header names, lowercased, that carry a credential or select an account. */
    protected const CREDENTIAL_HEADERS = [
        'authorization',
        'cookie',
        'proxy-authorization',
        'x-api-key',
        'x-goog-api-key',
        'x-goog-user-project',
    ];

    /** Guzzle options that carry a credential. */
    protected const CREDENTIAL_OPTIONS = ['auth', 'cert', 'cookies', 'proxy', 'query', 'ssl_key'];

    /** cURL options that carry a credential. Only these are read: the rest may hold closures. */
    protected const CREDENTIAL_CURL_OPTIONS = [
        'CURLOPT_HTTPHEADER',
        'CURLOPT_USERPWD',
        'CURLOPT_USERNAME',
        'CURLOPT_PASSWORD',
        'CURLOPT_PROXYUSERPWD',
        'CURLOPT_XOAUTH2_BEARER',
        'CURLOPT_SSLCERT',
        'CURLOPT_SSLKEY',
        'CURLOPT_COOKIE',
    ];

    /**
     * @param  string  $provider  e.g. "gemini", "vertex"
     * @param  string  $baseUrl  the base URL the request is sent to
     * @param  string  $content  the model, ttl and mapped prefix, already serialised
     * @param  array{header: string, identity: string}|null  $minted  the authorization value the provider minted, and the stable identity of the credential it minted it from
     */
    public static function key(string $provider, PendingRequest $client, string $baseUrl, string $content, #[\SensitiveParameter] ?array $minted = null): string
    {
        // serialize(), not JSON: a credential need not be valid UTF-8, and two
        // different byte strings must never encode alike.
        return 'prism:'.$provider.':cached-content:'.hash('sha256', serialize([
            'provider' => $provider,
            'base_url' => rtrim($baseUrl, '/'),
            'credential' => static::credentialMaterial($client, $minted),
            'content' => $content,
        ]));
    }

    /**
     * @param  array{header: string, identity: string}|null  $minted
     * @return array<string, mixed>
     */
    protected static function credentialMaterial(PendingRequest $client, #[\SensitiveParameter] ?array $minted = null): array
    {
        $options = $client->getOptions();
        $material = [];

        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];

        foreach ($headers as $name => $value) {
            $lower = strtolower(trim((string) $name));

            if (! in_array($lower, static::CREDENTIAL_HEADERS, true)) {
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

        foreach ($material as &$values) {
            sort($values);
        }

        unset($values);

        // The whole option in whatever form it takes: a query string carries a
        // key as surely as a query array does.
        foreach (static::CREDENTIAL_OPTIONS as $name) {
            if (isset($options[$name])) {
                // A cookie jar is an object: scope the cookies it holds.
                $value = $options[$name];

                // A cookie jar is an object: scope the cookies it holds. Any other
                // object scopes to itself, so it is never shared, only not reused.
                $material['option:'.$name] = match (true) {
                    is_object($value) && method_exists($value, 'toArray') => $value->toArray(),
                    is_object($value) => spl_object_hash($value),
                    default => $value,
                };
            }
        }

        $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];

        foreach (static::CREDENTIAL_CURL_OPTIONS as $name) {
            if (defined($name) && array_key_exists(constant($name), $curl)) {
                $material['curl:'.$name] = $curl[constant($name)];
            }
        }

        ksort($material);

        return $material;
    }
}
