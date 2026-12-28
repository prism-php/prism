<?php

namespace Prism\Prism\Providers\Perplexity;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Perplexity\Handlers\Stream;
use Prism\Prism\Providers\Perplexity\Handlers\Structured;
use Prism\Prism\Providers\Perplexity\Handlers\Text;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use SensitiveParameter;

/**
 * @link https://docs.perplexity.ai/api-reference/chat-completions-post
 * @link https://docs.perplexity.ai/guides/image-attachments
 * @link https://docs.perplexity.ai/guides/file-attachments
 */
class Perplexity extends Provider
{
    use InitializesClient;

    public function __construct(
        #[SensitiveParameter]
        protected string $apiKey,
        public readonly string $url,
    ) {}

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $textHandler = new Text($this->client($request->clientOptions(), $request->clientRetry()));

        return $textHandler->handle($request);
    }

    #[\Override]
    public function structured(StructuredRequest $request): StructuredResponse
    {
        $textHandler = new Structured($this->client($request->clientOptions(), $request->clientRetry()));

        return $textHandler->handle($request);
    }

    #[\Override]
    public function stream(TextRequest $request): Generator
    {
        $handler = new Stream($this->client($request->clientOptions(), $request->clientRetry()));

        return $handler->handle($request);
    }

    #[\Override]
    public function handleRequestException(string $model, RequestException $e): never
    {
        match ($e->response->getStatusCode()) {
            413, 429, 529 => parent::handleRequestException($model, $e),
            default => $this->handleResponseErrors($e),
        };
    }

    protected function handleResponseErrors(RequestException $e): never
    {
        $data = $e->response->json() ?? [];

        throw PrismException::providerRequestErrorWithDetails(
            provider: 'Perplexity',
            statusCode: $e->response->getStatusCode(),
            errorType: data_get($data, 'error.type'),
            errorMessage: data_get($data, 'error.message'),
            previous: $e
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<int, mixed>  $retry
     */
    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        $url = $baseUrl ?? $this->url;

        return $this->baseClient()
            ->when($this->apiKey, fn ($client) => $client->withToken($this->apiKey))
            ->when(
                $this->shouldSendIntegrationHeader($url, $options),
                fn ($client) => $client->withHeaders(['X-Pplx-Integration' => 'prism'])
            )
            ->withOptions($options)
            ->when($retry !== [], fn ($client) => $client->retry(...$retry))
            ->acceptJson()
            ->baseUrl($url);
    }

    /**
     * Identify Prism to the public Perplexity API, unless the caller already
     * set the header or points the provider at a different host.
     *
     * @param  array<string, mixed>  $options
     */
    protected function shouldSendIntegrationHeader(string $url, array $options): bool
    {
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'api.perplexity.ai') {
            return false;
        }

        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];

        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'X-Pplx-Integration') === 0) {
                return false;
            }
        }

        return true;
    }
}
