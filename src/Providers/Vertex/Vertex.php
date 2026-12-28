<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Vertex;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Embeddings\Request as EmbeddingRequest;
use Prism\Prism\Embeddings\Response as EmbeddingResponse;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Providers\Gemini\Maps\MessageMap as GeminiMessageMap;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Vertex\Handlers\Embeddings;
use Prism\Prism\Providers\Vertex\Handlers\Stream;
use Prism\Prism\Providers\Vertex\Handlers\Structured;
use Prism\Prism\Providers\Vertex\Handlers\Text;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Support\ProviderKey;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

class Vertex extends Provider
{
    use InitializesClient;

    /**
     * The one-way identity of the credential the last token was minted from,
     * or null when the caller supplied the token. Derived at the mint from the
     * same parsed credential, so the key material itself is never kept.
     */
    protected ?string $mintedIdentity = null;

    /**
     * A digest of the token minted beside $mintedIdentity. The identity scopes
     * a request only when the token it sends is this one: a subclass that
     * returns another token is scoped by that token instead.
     */
    protected ?string $mintedTokenDigest = null;

    /**
     * The authorization header client() set from a token this provider
     * minted, and that credential's identity, for the client it built last.
     * Read back at once by the caller; null otherwise.
     *
     * @var array{header: string, identity: string}|null
     */
    protected ?array $clientMintedCredential = null;

    public function __construct(
        public readonly string $projectId,
        public readonly string $region,
        #[\SensitiveParameter] public readonly ?string $accessToken = null,
        public readonly ?string $credentialsPath = null,
    ) {
        // The region is interpolated into the endpoint host, so it decides
        // where the access token is sent. Only a region-shaped value is valid.
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $this->region) !== 1) {
            throw new InvalidArgumentException('Vertex region must contain only lowercase letters, digits and hyphens.');
        }
    }

    /**
     * @internal Tells the request which key its wire format pairs a tool
     * result by.
     */
    #[\Override]
    public function markRequestFormat(TextRequest|StructuredRequest $request): void
    {
        $request->pairsToolResultsBy(ToolCallIds::pairingFor(GeminiMessageMap::class));
    }

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $this->markRequestFormat($request);

        [$client, $minted] = $this->clientAndMintedCredential($request->clientOptions(), $request->clientRetry());

        $handler = new Text(
            $client,
            $request->model(),
            $this->buildBaseUrl(),
            $minted,
        );

        return $handler->handle($request);
    }

    #[\Override]
    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->markRequestFormat($request);

        [$client, $minted] = $this->clientAndMintedCredential($request->clientOptions(), $request->clientRetry());

        $handler = new Structured(
            $client,
            $request->model(),
            $this->buildBaseUrl(),
            $minted,
        );

        return $handler->handle($request);
    }

    #[\Override]
    public function embeddings(EmbeddingRequest $request): EmbeddingResponse
    {
        $handler = new Embeddings(
            $this->client($request->clientOptions(), $request->clientRetry()),
            $request->model()
        );

        return $handler->handle($request);
    }

    #[\Override]
    public function stream(TextRequest $request): Generator
    {
        $this->markRequestFormat($request);

        [$client, $minted] = $this->clientAndMintedCredential($request->clientOptions(), $request->clientRetry());

        $handler = new Stream(
            $client,
            $request->model(),
            $this->buildBaseUrl(),
            $minted,
        );

        return $handler->handle($request);
    }

    public function handleRequestException(string $model, RequestException $e): never
    {
        match ($e->response->getStatusCode()) {
            429 => throw PrismRateLimitedException::make([]),
            503 => throw PrismProviderOverloadedException::make(class_basename($this)),
            default => $this->handleResponseErrors($e),
        };
    }

    protected function handleResponseErrors(RequestException $e): never
    {
        $data = $e->response->json() ?? [];

        throw PrismException::providerRequestErrorWithDetails(
            provider: 'Vertex',
            statusCode: $e->response->getStatusCode(),
            errorType: data_get($data, 'error.status'),
            errorMessage: data_get($data, 'error.message'),
            previous: $e
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     */
    protected function client(array $options = [], array $retry = []): PendingRequest
    {
        [$client, $this->clientMintedCredential] = $this->clientWithMintedCredential($options, $retry);

        return $client;
    }

    /**
     * The client from client(), so a subclass's client is the one every
     * request goes out on, and the minted credential client() recorded for
     * it. A client built without it (a subclass that does not call
     * parent::client()) has none, and is scoped by the header it sends.
     *
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     * @return array{0: PendingRequest, 1: array{header: string, identity: string}|null}
     */
    protected function clientAndMintedCredential(array $options = [], array $retry = []): array
    {
        $this->clientMintedCredential = null;

        try {
            $client = $this->client($options, $retry);

            return [$client, $this->clientMintedCredential];
        } finally {
            $this->clientMintedCredential = null;
        }
    }

    /**
     * The client, and -- when this provider minted the token from a long-lived
     * credential -- the header it set and that credential's stable identity,
     * so a cached-content handle is scoped by the credential rather than by a
     * token that changes on every request.
     *
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     * @return array{0: PendingRequest, 1: array{header: string, identity: string}|null}
     */
    protected function clientWithMintedCredential(array $options = [], array $retry = []): array
    {
        $accessToken = $this->resolveAccessToken();
        // The identity stands for the credential only when the token sent is
        // the one minted from it; any other token is scoped by its own value.
        $identity = $this->mintedTokenDigest !== null && hash_equals($this->mintedTokenDigest, hash('sha256', $accessToken))
            ? $this->mintedIdentity
            : null;
        // Kept no longer than this one derivation needs them. A failed mint
        // never sets them (see the mint sites).
        $this->mintedIdentity = null;
        $this->mintedTokenDigest = null;

        $minted = $this->baseClient()->withToken($accessToken);
        // The header exactly as the client set it, before per-call options.
        $header = $minted->getOptions()['headers']['Authorization'] ?? null;

        $client = $minted
            ->withOptions($options)
            ->when($retry !== [], fn ($client) => $client->retry(...StreamDeadline::retryArguments($retry)))
            ->baseUrl($this->buildBaseUrl());

        return [$client, $identity === null || ! is_string($header) ? null : ['header' => $header, 'identity' => $identity]];
    }

    /**
     * A stable, one-way identity for the long-lived credential a token was
     * minted from: the service account (email, key id and a digest of the key)
     * or the authorized user (client id and a digest of the refresh token).
     * Null when the caller supplied the access token, which is then its own
     * identity. Only ever hashed into a cache key; never logged or sent.
     *
     * @param  array<string, mixed>|null  $credentials
     */
    protected function mintedCredentialIdentity(?array $credentials): ?string
    {
        if ($credentials === null) {
            return null;
        }

        if (is_string($credentials['client_email'] ?? null) && is_string($credentials['private_key'] ?? null)) {
            $keyId = is_string($credentials['private_key_id'] ?? null) ? $credentials['private_key_id'] : '';

            return 'service_account:'.$credentials['client_email'].'|'.$keyId.'|'.hash('sha256', $credentials['private_key']);
        }

        if (is_string($credentials['client_id'] ?? null) && is_string($credentials['refresh_token'] ?? null)) {
            return 'authorized_user:'.$credentials['client_id'].'|'.hash('sha256', $credentials['refresh_token']);
        }

        return null;
    }

    protected function buildBaseUrl(): string
    {
        if ($this->region === 'global') {
            return sprintf(
                'https://aiplatform.googleapis.com/v1/projects/%s/locations/global/publishers/google/models',
                $this->projectId
            );
        }

        // Multi-region endpoints
        if ($this->region === 'eu' || $this->region === 'us') {
            return sprintf(
                'https://aiplatform.%s.rep.googleapis.com/v1/projects/%s/locations/%s/publishers/google/models',
                $this->region,
                $this->projectId,
                $this->region
            );
        }

        return sprintf(
            'https://%s-aiplatform.googleapis.com/v1/projects/%s/locations/%s/publishers/google/models',
            $this->region,
            $this->projectId,
            $this->region
        );
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function recordMint(array $credentials, #[\SensitiveParameter] string $token): void
    {
        $this->mintedIdentity = $this->mintedCredentialIdentity($credentials);
        $this->mintedTokenDigest = hash('sha256', $token);
    }

    protected function resolveAccessToken(): string
    {
        $this->mintedIdentity = null;
        $this->mintedTokenDigest = null;

        if ($this->accessToken !== null && $this->accessToken !== '') {
            return ProviderKey::clean($this->accessToken, 'access_token');
        }

        if ($this->credentialsPath !== null && $this->credentialsPath !== '') {
            return $this->getAccessTokenFromServiceAccount();
        }

        return $this->getAccessTokenFromApplicationDefaultCredentials();
    }

    protected function getAccessTokenFromServiceAccount(?string $path = null): string
    {
        $path ??= $this->credentialsPath;

        if ($path === null || ! file_exists($path)) {
            throw new PrismException('Vertex AI credentials file not found: '.($path ?? '(none)'));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new PrismException("Vertex AI credentials file could not be read: {$path}");
        }

        $credentials = json_decode($contents, true);

        if (! isset($credentials['client_email'], $credentials['private_key'])) {
            throw new PrismException('Invalid Vertex AI service account credentials file');
        }

        $token = $this->generateJwtToken($credentials);
        // Recorded only once a token exists: a failed mint leaves nothing behind.
        $this->recordMint($credentials, $token);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function generateJwtToken(array $credentials): string
    {
        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
        ];

        $now = time();
        $payload = [
            'iss' => $credentials['client_email'],
            'sub' => $credentials['client_email'],
            'aud' => 'https://aiplatform.googleapis.com/',
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $headerEncoded = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));

        $signatureInput = $headerEncoded.'.'.$payloadEncoded;

        $privateKey = openssl_pkey_get_private($credentials['private_key']);
        if ($privateKey === false) {
            throw new PrismException('Failed to parse Vertex AI private key');
        }

        $signature = '';
        if (! openssl_sign($signatureInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new PrismException('Failed to sign Vertex AI JWT token');
        }

        return $headerEncoded.'.'.$payloadEncoded.'.'.$this->base64UrlEncode($signature);
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    protected function getAccessTokenFromApplicationDefaultCredentials(): string
    {
        $adcPath = getenv('GOOGLE_APPLICATION_CREDENTIALS');

        if ($adcPath !== false && $adcPath !== '' && file_exists($adcPath)) {
            return $this->getAccessTokenFromServiceAccount($adcPath);
        }

        $defaultPath = $this->getDefaultAdcPath();
        if (file_exists($defaultPath)) {
            $contents = file_get_contents($defaultPath);
            $credentials = $contents === false ? null : json_decode($contents, true);

            if (isset($credentials['type']) && $credentials['type'] === 'authorized_user') {
                $token = $this->refreshAccessToken($credentials);
                $this->recordMint($credentials, $token);

                return $token;
            }
        }

        throw new PrismException(
            'Vertex AI requires authentication. Provide an access_token, credentials_path, '.
            'or set up Application Default Credentials (run: gcloud auth application-default login)'
        );
    }

    protected function getDefaultAdcPath(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return getenv('APPDATA').'/gcloud/application_default_credentials.json';
        }

        return getenv('HOME').'/.config/gcloud/application_default_credentials.json';
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function refreshAccessToken(array $credentials): string
    {
        $response = $this->baseClient()
            ->asForm()
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'refresh_token' => $credentials['refresh_token'],
                'grant_type' => 'refresh_token',
            ]);

        if (! $response->successful()) {
            throw new PrismException('Failed to refresh Vertex AI access token: '.$response->body());
        }

        return $response->json('access_token');
    }
}
