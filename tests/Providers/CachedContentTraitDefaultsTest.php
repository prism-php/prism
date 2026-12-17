<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Providers\Gemini\Concerns\CachesStablePrefix as GeminiCachesStablePrefix;
use Prism\Prism\Providers\Vertex\Concerns\CachesStablePrefix as VertexCachesStablePrefix;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
| A class outside Prism that uses a caching trait and implements only what
| the trait asked for before: it still loads, and derives no resource.
*/

/** Uses the Gemini trait and implements nothing beyond it. */
class ThirdPartyGeminiCaching
{
    use GeminiCachesStablePrefix;
    use InitializesClient;

    public PendingRequest $client;

    public function __construct()
    {
        $this->client = $this->baseClient()
            ->withHeaders(['x-goog-api-key' => 'key-a'])
            ->baseUrl('https://generativelanguage.googleapis.com/v1beta/models');
    }

    public function resolve(array $messages): array
    {
        return $this->resolveStablePrefix($messages, ['cacheStablePrefix' => true], 'gemini-2.0-flash');
    }
}

/** Uses the Vertex trait and implements only the base URL it already required. */
class ThirdPartyVertexCaching
{
    use InitializesClient;
    use VertexCachesStablePrefix;

    public PendingRequest $client;

    public function __construct()
    {
        $this->client = $this->baseClient()
            ->withToken('token-a')
            ->baseUrl($this->cacheBaseUrl());
    }

    public function resolve(array $messages): array
    {
        return $this->resolveStablePrefix($messages, ['cacheStablePrefix' => true], 'gemini-2.0-flash');
    }

    protected function cacheBaseUrl(): string
    {
        return 'https://us-central1-aiplatform.googleapis.com/v1/projects/p/locations/us-central1/publishers/google/models';
    }
}

it('loads a third-party class using a caching trait, and derives no resource for it', function (string $class): void {
    Http::fake();
    $messages = [
        (new UserMessage('Stable'))->withCacheHint(CacheStability::Stable),
        (new AssistantMessage('Ok.'))->withCacheHint(CacheStability::Stable),
        (new UserMessage('Question'))->withCacheHint(CacheStability::Volatile),
    ];

    [$sent, $name] = (new $class)->resolve($messages);

    expect($name)->toBeNull()
        ->and($sent)->toBe($messages);
    Http::assertNothingSent();
})->with([ThirdPartyGeminiCaching::class, ThirdPartyVertexCaching::class]);
