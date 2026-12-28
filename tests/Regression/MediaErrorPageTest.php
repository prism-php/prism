<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Media\Image;

// The body of an error response is a page about the error, not the media.

it('refuses the page of an error as media and sends nothing to the provider', function (string $method, int $status): void {
    config()->set('prism.providers.openai.api_key', 'k');
    Http::fake([
        'https://93.184.216.34/*' => Http::response('<html><body>an error page</body></html>', $status, ['Content-Type' => 'text/html']),
        'https://api.openai.com/*' => Http::response(['id' => 'r', 'status' => 'completed', 'model' => 'm', 'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
    ]);
    $error = null;

    try {
        Prism::text()->using('openai', 'm')->withPrompt('what is it', [Image::fromUrl('https://93.184.216.34/secret-path/a.png?sig=secret')->{$method}()])->asText();
    } catch (PrismException $thrown) {
        $error = $thrown;
    }

    $seen = ['error' => $error?->getMessage(), 'requests' => Http::recorded()->count()];

    expect($seen)->toBe(['error' => "Could not fetch the media payload: the server responded {$status}.", 'requests' => 1], (string) json_encode($seen));
})->with(['fetchUrlContent', 'fetchPublicUrlContent'])->with([400, 403, 404, 500, 503]);

it('still takes the media of a complete response', function (string $method): void {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    Http::fake(['*' => Http::response($png)]);

    expect(Image::fromUrl('https://93.184.216.34/a.png')->{$method}()->rawContent())->toBe($png);
})->with(['fetchUrlContent', 'fetchPublicUrlContent']);
