<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Support\ToolCallIds;

trait HandlesHttpRequests
{
    protected Response $httpResponse;

    /** @var array<string, mixed> */
    protected array $received = [];

    /**
     * @return array<string, mixed>
     */
    abstract public static function buildHttpRequestPayload(PrismRequest $request): array;

    protected function sendRequest(): void
    {
        /** @var Response $response */
        $response = $this->client->post(
            'messages',
            static::buildHttpRequestPayload($this->request)
        );

        $this->httpResponse = $response;

        $this->handleResponseErrors();
    }

    /** The reply is read once, after sendRequest(), so that the calls and what is stored of them have the same ids. */
    protected function readResponse(): void
    {
        ContentBlocks::refuseUnreadable($this->httpResponse->json());

        $this->received = $this->withToolCallIds($this->httpResponse->json());
    }

    /**
     * The reply with an id on each tool call: one that came without is given one.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>
     */
    protected function withToolCallIds(?array $data): array
    {
        $data ??= [];

        if (is_array($data['content'] ?? null)) {
            $data['content'] = array_map(fn (mixed $block): mixed => is_array($block)
                && ($block['type'] ?? null) === 'tool_use'
                && ToolCallIds::isEmpty($block['id'] ?? null) ? [...$block, 'id' => EventID::generate()] : $block, $data['content']);
        }

        return $data;
    }

    protected function handleResponseErrors(): void
    {
        $data = $this->httpResponse->json();

        if (data_get($data, 'type') === 'error') {
            throw PrismException::providerResponseError(vsprintf(
                'Anthropic Error: [%s] %s',
                [
                    data_get($data, 'error.type', 'unknown'),
                    data_get($data, 'error.message'),
                ]
            ));
        }
    }
}
