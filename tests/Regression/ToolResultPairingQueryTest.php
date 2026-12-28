<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A caller can ask which key a request's provider pairs a tool result by: its
// tool name, its tool call id, or (OpenAI Responses) its call_id. The answer
// is checked against what the provider actually sends, not against a table.

function pairingQueryProvider(string $provider): array
{
    foreach (['anthropic', 'openai', 'mistral', 'gemini', 'groq'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');

    return [str_starts_with($provider, 'openai') ? 'openai' : $provider];
}

/** @return string the request that carried the turn, or an empty text when none was sent */
function pairingQuerySent(string $provider, ToolCall $call, ToolResult $result): string
{
    [$name] = pairingQueryProvider($provider);
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    try {
        Prism::text()->using($name, 'm')->withMessages([new UserMessage('go'), new AssistantMessage('', [$call]), new ToolResultMessage([$result]), new UserMessage('next')])->asText();
    } catch (Throwable) {
    }

    return (string) (Http::recorded()->last()[0] ?? null)?->body();
}

$pairingProviders = ['anthropic', 'openai-chat', 'openai-responses', 'mistral', 'groq', 'gemini', 'vertex', 'ollama'];

it('says which key a provider pairs a tool result by, as its sends bear out', function (string $provider): void {
    [$name] = pairingQueryProvider($provider);
    $pairing = Prism::text()->using($name, 'm')->withPrompt('go')->toolResultPairing();
    $structured = Prism::structured()->using($name, 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))->withPrompt('go')->toolResultPairing();

    // The ids of this result are of no call, so it is sent as it is stored.
    $sent = pairingQuerySent($provider, new ToolCall('fc_1', 'lookup', ['q' => 'a'], 'call_1'), new ToolResult('zz', 'lookup', ['q' => 'a'], 'found', 'call_zz'));

    $measured = match (true) {
        ! str_contains($sent, 'found') => 'not sent',
        str_contains($sent, '"call_zz"') => ToolCallIds::BY_CALL_ID,
        str_contains($sent, '"zz"') => ToolCallIds::BY_ID,
        default => ToolCallIds::BY_NAME,
    };

    expect($pairing)->toBe($measured)->and($structured)->toBe($measured);
})->with($pairingProviders);
