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
 * Guzzle `auth` option or `key` query parameter, and the base URL, which on
 * Vertex carries the project and location.
 *
 * ONE-WAY. The credential is hashed together with everything else into a single
 * digest; neither the credential nor a digest of it alone appears in the key,
 * and nothing here logs. A credential that rotates (a short-lived Vertex access
 * token) therefore stops matching its previous handle, which costs one extra
 * resource write and never hands one credential another's resource.
 */
class CachedContentScope
{
    /** Header names, lowercased, that carry a credential or select an account. */
    protected const CREDENTIAL_HEADERS = [
        'authorization',
        'x-goog-api-key',
        'x-goog-user-project',
    ];

    /**
     * @param  string  $provider  e.g. "gemini", "vertex"
     * @param  string  $baseUrl  the base URL the request is sent to
     * @param  string  $content  the model, ttl and mapped prefix, already serialised
     */
    public static function key(string $provider, PendingRequest $client, string $baseUrl, string $content): string
    {
        return 'prism:'.$provider.':cached-content:'.hash('sha256', json_encode([
            'provider' => $provider,
            'base_url' => rtrim($baseUrl, '/'),
            'credential' => static::credentialMaterial($client),
            'content' => $content,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function credentialMaterial(PendingRequest $client): array
    {
        $options = $client->getOptions();
        $material = [];

        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];

        foreach ($headers as $name => $value) {
            $lower = strtolower(trim((string) $name));

            if (in_array($lower, static::CREDENTIAL_HEADERS, true)) {
                $material['header:'.$lower] = $value;
            }
        }

        if (isset($options['auth'])) {
            $material['auth'] = $options['auth'];
        }

        $query = $options['query'] ?? null;

        if (is_array($query) && isset($query['key'])) {
            $material['query:key'] = $query['key'];
        }

        ksort($material);

        return $material;
    }
}
