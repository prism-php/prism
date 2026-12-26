<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// The citations an assistant message carries are a list of message parts
// with citations; an empty list is no citations. Anything else stored under
// that key is refused with a code before anything is sent.

function citationsSend(string $provider, mixed $citations): ?Throwable
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    try {
        Prism::text()->using($provider, 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('Cited.', [], ['citations' => $citations]),
            new UserMessage('next'),
        ])->asText();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

it('refuses citations that are not message parts, sending nothing', function (string $provider, mixed $citations): void {
    $error = citationsSend($provider, $citations);

    Http::assertNothingSent();
    expect($error)->toBeInstanceOf(PrismStoredContentRefused::class);
})->with(['anthropic', 'openai'])->with([
    'a stored tool call' => [[['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'other', 'input' => []]]],
    'a plain array' => [[['outputText' => 'x']]],
    'a string' => ['x'],
    'a string in the list' => [['x']],
    'a keyed array of parts' => [['first' => new MessagePartWithCitations('Cited.')]],
    'a part after another value' => [[new MessagePartWithCitations('Cited.'), 'x']],
]);

it('sends citations that are message parts', function (string $provider): void {
    citationsSend($provider, [new MessagePartWithCitations('Cited.', [new Citation(CitationSourceType::Url, 'https://example.com', 'quote')])]);

    Http::assertSentCount(1);
})->with(['anthropic', 'openai']);

it('sends a message whose citations list is empty as its text', function (string $provider): void {
    citationsSend($provider, []);

    Http::assertSentCount(1);
    expect(substr_count((string) Http::recorded()[0][0]->body(), '"Cited."'))->toBe(1);
})->with(['anthropic', 'openai']);
