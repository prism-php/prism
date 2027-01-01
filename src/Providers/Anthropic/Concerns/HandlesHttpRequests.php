<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Exceptions\PrismException;

trait HandlesHttpRequests
{
    /**
     * @return array<string, mixed>
     */
    abstract public static function buildHttpRequestPayload(PrismRequest $request): array;

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function sendRequest(array $payload): Response
    {
        /** @var Response $response */
        $response = $this->client->post('messages', $payload);

        $this->handleResponseErrors($response);

        return $response;
    }

    protected function handleResponseErrors(Response $response): void
    {
        $data = $response->json();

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
