<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

it('refuses a request no fake answers', function (): void {
    Http::get('https://api.anthropic.com/v1/models');
})->throws(StrayRequestException::class);

it('sends a request that bypasses the HTTP client to a closed local port', function (string $url): void {
    (new Client(['timeout' => 5]))->get($url);
})->with(['http://example.com', 'https://api.openai.com/v1/models'])->throws(ConnectException::class, '127.0.0.1');
