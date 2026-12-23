<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Providers\GMI\GMI;

beforeEach(function (): void {
    $this->provider = new GMI(
        apiKey: 'test-key',
        url: 'https://api.gmi-serving.com/v1'
    );
});

function createGMIMockResponse(int $statusCode, array $json = []): Response
{
    $mockResponse = Mockery::mock(Response::class);
    $mockResponse->shouldReceive('getStatusCode')->andReturn($statusCode);
    $mockResponse->shouldReceive('status')->andReturn($statusCode);
    $mockResponse->shouldReceive('json')->andReturn($json);
    $mockResponse->shouldReceive('toPsrResponse')->andReturn(new PsrResponse($statusCode));

    return $mockResponse;
}

it('throws a rate limited exception for 429 responses', function (): void {
    $exception = new RequestException(createGMIMockResponse(429, [
        'error' => ['message' => 'Rate limit exceeded'],
    ]));

    expect(fn () => $this->provider->handleRequestException('deepseek-ai/DeepSeek-V4-Flash', $exception))
        ->toThrow(PrismRateLimitedException::class);
});

it('handles errors with detailed error information', function (): void {
    $exception = new RequestException(createGMIMockResponse(400, [
        'error' => [
            'type' => 'invalid_request_error',
            'message' => 'Invalid request parameters',
        ],
    ]));

    expect(fn () => $this->provider->handleRequestException('deepseek-ai/DeepSeek-V4-Flash', $exception))
        ->toThrow(PrismException::class, 'GMI Error [400]: invalid_request_error - Invalid request parameters');
});

it('handles errors without error type', function (): void {
    $exception = new RequestException(createGMIMockResponse(401, [
        'error' => ['message' => 'Invalid API key'],
    ]));

    expect(fn () => $this->provider->handleRequestException('deepseek-ai/DeepSeek-V4-Flash', $exception))
        ->toThrow(PrismException::class, 'GMI Error [401]: Invalid API key');
});

it('handles errors without any error details', function (): void {
    $exception = new RequestException(createGMIMockResponse(500, []));

    expect(fn () => $this->provider->handleRequestException('deepseek-ai/DeepSeek-V4-Flash', $exception))
        ->toThrow(PrismException::class, 'GMI Error [500]: Unknown error');
});
