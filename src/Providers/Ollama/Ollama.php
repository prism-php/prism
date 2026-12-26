<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Ollama;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Embeddings\Request as EmbeddingsRequest;
use Prism\Prism\Embeddings\Response as EmbeddingsResponse;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Models\Listing;
use Prism\Prism\Models\ListModelsRequest;
use Prism\Prism\Models\Model;
use Prism\Prism\Providers\Ollama\Handlers\Embeddings;
use Prism\Prism\Providers\Ollama\Handlers\Stream;
use Prism\Prism\Providers\Ollama\Handlers\Structured;
use Prism\Prism\Providers\Ollama\Handlers\Text;
use Prism\Prism\Providers\Ollama\Maps\MessageMap as OllamaMessageMap;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Support\ProviderKey;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

class Ollama extends Provider
{
    use InitializesClient;

    public function __construct(
        #[\SensitiveParameter] public readonly string $apiKey,
        public readonly string $url,
    ) {}

    /** @return list<Model> */
    #[\Override]
    public function listModels(?ListModelsRequest $request = null): array
    {
        $request ??= new ListModelsRequest;

        return (new Listing($this->client($request->clientOptions(), $request->clientRetry())))->all('ollama', endpoint: 'api/tags');
    }

    /**
     * @internal Tells the request which key its wire format pairs a tool
     * result by.
     */
    #[\Override]
    public function markRequestFormat(TextRequest|StructuredRequest $request): void
    {
        $request->pairsToolResultsBy(ToolCallIds::pairingFor(OllamaMessageMap::class));
    }

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $this->markRequestFormat($request);

        $handler = new Text($this->client(
            $request->clientOptions(),
            $request->clientRetry()
        ));

        return $handler->handle($request);
    }

    #[\Override]
    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->markRequestFormat($request);

        $handler = new Structured($this->client(
            $request->clientOptions(),
            $request->clientRetry()
        ));

        return $handler->handle($request);
    }

    #[\Override]
    public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
    {
        $handler = new Embeddings($this->client(
            $request->clientOptions(),
            $request->clientRetry()
        ));

        return $handler->handle($request);
    }

    #[\Override]
    public function stream(TextRequest $request): Generator
    {
        $this->markRequestFormat($request);

        $handler = new Stream($this->client(
            $request->clientOptions(),
            $request->clientRetry()
        ));

        return $handler->handle($request);
    }

    #[\Override]
    public function handleRequestException(string $model, RequestException $e): never
    {
        match ($e->response->getStatusCode()) {
            429 => throw PrismRateLimitedException::make([]),
            default => $this->handleResponseErrors($e),
        };
    }

    protected function handleResponseErrors(RequestException $e): never
    {
        $data = $e->response->json() ?? [];

        throw PrismException::providerRequestErrorWithDetails(
            provider: 'Ollama',
            statusCode: $e->response->getStatusCode(),
            errorType: null,
            errorMessage: data_get($data, 'error'),
            previous: $e
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     */
    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        return $this->baseClient()
            ->when((bool) $this->apiKey, fn ($client) => $client->withToken(ProviderKey::clean($this->apiKey)))
            ->withOptions($options)
            ->when($retry !== [], fn ($client) => $client->retry(...StreamDeadline::retryArguments($retry)))
            ->baseUrl($baseUrl ?? $this->url);
    }
}
