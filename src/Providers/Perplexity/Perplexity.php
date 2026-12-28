<?php

namespace Prism\Prism\Providers\Perplexity;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismPerplexityRequestException;
use Prism\Prism\Providers\Perplexity\Handlers\Stream;
use Prism\Prism\Providers\Perplexity\Handlers\Structured;
use Prism\Prism\Providers\Perplexity\Handlers\Text;
use Prism\Prism\Providers\Perplexity\Maps\PresetMap;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Support\ProviderKey;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use SensitiveParameter;

/**
 * @link https://docs.perplexity.ai/docs/agent-api/quickstart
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
        $this->markRequestFormat($request);

        $textHandler = new Text($this->requestClient($request, stream: false));

        return $textHandler->handle($request);
    }

    #[\Override]
    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->markRequestFormat($request);

        $textHandler = new Structured($this->requestClient($request, stream: false));

        return $textHandler->handle($request);
    }

    #[\Override]
    public function stream(TextRequest $request): Generator
    {
        $this->markRequestFormat($request);

        $handler = new Stream($this->requestClient($request, stream: true));

        return $handler->handle($request);
    }

    #[\Override]
    public function handleRequestException(string $model, RequestException $e): never
    {
        if (in_array($e->response->status(), [413, 429, 529], true)) {
            parent::handleRequestException($model, $e);
        }

        throw new PrismPerplexityRequestException($e->response->status(), $e->response->body(), $e->response->header('X-Request-ID') ?: null);
    }

    protected function requestClient(TextRequest|StructuredRequest $request, bool $stream = false): PendingRequest
    {
        $effort = $request->providerOptions('effort') ?? $request->providerOptions('preset') ?? PresetMap::presetFor($request->model());
        $deep = $request->model() === 'sonar-deep-research' || (is_string($effort) && in_array(explode('@', $effort, 2)[0], ['medium', 'high', 'xhigh', 'wide-research'], true));
        $timeout = config('prism.providers.perplexity.deep_research_timeout', 600);
        if ($deep && (! is_int($timeout) || $timeout < 1)) {
            throw new PrismException('Perplexity deep_research_timeout must be a positive integer in seconds.');
        }
        $defaults = $deep ? ['timeout' => $timeout] : [];

        // A deep-research stream may take as long as its timeout allows, so
        // its stream deadline is at least that (the caller's timeout when they
        // set one), unless the caller set a deadline or the config turns it off.
        // Only a streamed request reads the stream deadline config.
        $configured = $deep && $stream ? StreamDeadline::secondsFrom([]) : null;
        if ($configured !== null) {
            $callerTimeout = $request->clientOptions()['timeout'] ?? null;
            $callerTimeout = is_numeric($callerTimeout) && is_finite((float) $callerTimeout) && (float) $callerTimeout > 0 ? (float) $callerTimeout : 0.0;
            $defaults[StreamDeadline::OPTION] = min((float) StreamDeadline::MAXIMUM_SECONDS, max($configured, (float) $timeout, $callerTimeout));
        }

        return $this->client($request->clientOptions() + $defaults, $request->clientRetry());
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<int, mixed>  $retry
     */
    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        $url = $baseUrl ?? $this->url;

        return $this->baseClient()
            ->when((bool) $this->apiKey, fn ($client) => $client->withToken(ProviderKey::clean($this->apiKey)))
            ->when(
                $this->shouldSendIntegrationHeader($url, $options),
                fn ($client) => $client->withHeaders(['X-Pplx-Integration' => 'prism'])
            )
            ->withOptions($options)
            ->when($retry !== [], fn ($client) => $client->retry(...StreamDeadline::retryArguments($retry)))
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
