<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Gemini\Gemini;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// The rule a request's tool results are paired by comes from a closed list of
// the formats that pair otherwise than by id. Anything not on it, a custom
// provider's own mapping included, pairs by id, so an empty id is refused
// before the provider can send it. Every check reads the wire.

final class PairingRuleCustomProvider extends Provider
{
    #[Override]
    public function text(TextRequest $request): TextResponse
    {
        Http::post('https://custom.test/v1/send', ['messages' => count($request->messages())]);

        throw new RuntimeException('stop');
    }
}

final class PairingRuleGeminiSubclass extends Gemini {}

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
});

/** @return list<object> */
function pairingRuleEmptyIdTurn(): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'lookup', ['q' => 'a']), new ToolCall('', 'other', ['q' => 'b'])]),
        new ToolResultMessage([new ToolResult('', 'lookup', ['q' => 'a'], 'found'), new ToolResult('', 'other', ['q' => 'b'], 'more')]),
        new UserMessage('next'),
    ];
}

it('refuses empty tool ids for a provider whose format is not on the list of name-paired formats', function (): void {
    app(PrismManager::class)->extend('pairing-custom', fn (): Provider => new PairingRuleCustomProvider);

    $code = null;

    try {
        Prism::text()->using('pairing-custom', 'm')->withMessages(pairingRuleEmptyIdTurn())->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') ? $e->code() : null;
    }

    Http::assertNothingSent();
    expect($code)->toBe('invalid_tool_call_id');
});

it('pairs by name for a provider that sends in a name-paired format, a subclass included', function (): void {
    config()->set('prism.providers.gemini.api_key', 'k');
    app(PrismManager::class)->extend('pairing-gemini', fn (): Provider => new PairingRuleGeminiSubclass('k', 'https://generativelanguage.googleapis.com/v1beta/models'));

    try {
        Prism::text()->using('pairing-gemini', 'm')->withMessages(pairingRuleEmptyIdTurn())->asText();
    } catch (Throwable) {
        // The fake answers with an error; only what was sent is under test.
    }

    Http::assertSentCount(1);
});
