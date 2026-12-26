<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\XAI;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Images\Request as ImagesRequest;
use Prism\Prism\Images\Response as ImagesResponse;
use Prism\Prism\Models\Listing;
use Prism\Prism\Models\ListModelsRequest;
use Prism\Prism\Models\Model;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\XAI\Handlers\Images;
use Prism\Prism\Providers\XAI\Handlers\Stream;
use Prism\Prism\Providers\XAI\Handlers\Structured;
use Prism\Prism\Providers\XAI\Handlers\Text;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Support\ProviderKey;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

class XAI extends Provider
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

        return (new Listing($this->client($request->clientOptions(), $request->clientRetry())))->all();
    }

    /**
     * @internal xAI pairs a tool result by its call's id, and numbers the
     * calls of each response afresh, so an id names a call of its own step.
     */
    #[\Override]
    public function markRequestFormat(TextRequest|StructuredRequest $request): void
    {
        $request->pairsToolResultsBy(ToolCallIds::BY_ID, callIdsPerResponse: true);
    }

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $this->markRequestFormat($request);

        $handler = new Text($this->client($request->clientOptions(), $request->clientRetry()));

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
    public function images(ImagesRequest $request): ImagesResponse
    {
        $handler = new Images($this->client(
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
            provider: 'XAI',
            statusCode: $e->response->getStatusCode(),
            errorType: data_get($data, 'error.type'),
            errorMessage: data_get($data, 'error.message'),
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
