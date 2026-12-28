<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A tool result answers a call of its own step: the assistant message that
// made calls most recently before it, with no user turn in between (a reply
// in text leaves the step open). A result naming a call of an earlier step
// only answers nothing, and a call of the step is answered once: that is
// required before an approved call runs. Where nothing runs, as in every row
// here, the conversation goes out as it is stored. Every check reads the wire.

/** @return array{0: int, 1: ?string} requests sent, the refusal code */
function ownStepSend(string $provider, string $path, array $messages): array
{
    foreach (['anthropic', 'openai', 'mistral', 'groq'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    $sent = 0;
    Http::fake(function (Request $request) use (&$sent) {
        $sent++;

        return Http::response(['error' => ['message' => 'stop']], 400);
    });
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;
    $code = null;

    try {
        $pending = $path === 'structured'
            ? Prism::structured()->using($name, 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
            : Prism::text()->using($name, 'm');
        $pending = $pending->withMessages($messages);
        match ($path) {
            'text' => $pending->asText(),
            'structured' => $pending->asStructured(),
            default => iterator_count($pending->asStream()),
        };
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : null;
    }

    return [$sent, $code];
}

/** @return list<object> the turn, each token a message: A:<id> a call, R:<id> a result, T a text reply, U a user turn */
function ownStepTurn(string $provider, string $shape): array
{
    $responses = $provider === 'openai-responses';
    $n = 0;

    return array_map(function (string $token) use ($responses, &$n): object {
        [$kind, $id] = [...explode(':', $token), null];
        $n++;

        return match ($kind) {
            'A' => new AssistantMessage('', [new ToolCall($responses ? "fc_{$id}_{$n}" : $id, 'lookup', ['q' => 'a'], $responses ? $id : null)]),
            'R' => new ToolResultMessage([new ToolResult($responses ? "fc_{$id}" : $id, 'lookup', ['q' => 'a'], 'found', $responses ? $id : null)]),
            'T' => new AssistantMessage('Done with that.'),
            default => new UserMessage('more'),
        };
    }, explode(' ', "U {$shape} U"));
}

$ownStepCells = [];
foreach (['anthropic', 'openai-chat', 'mistral', 'groq', 'openai-responses'] as $provider) {
    foreach (['text', 'stream', 'structured'] as $path) {
        if ($path === 'structured' && $provider === 'groq') {
            continue;
        }
        $ownStepCells["{$provider}/{$path}"] = [$provider, $path];
    }
}

// What each shape gets, by format (Chat formats, Anthropic, Responses): a
// refusal code, or 'sent'.
$ownStepShapes = [
    'a result naming a call of the step before' => ['A:c1 R:c1 A:c2 R:c1', 'sent', 'sent', 'sent'],
    'a result naming a call of a step a user turn closed' => ['A:c1 R:c1 U A:c2 R:c1', 'sent', 'sent', 'sent'],
    'a result after a user turn that follows its call' => ['A:c1 U R:c1', 'sent', 'sent', 'sent'],
    'a call answered again across a text reply' => ['A:c1 R:c1 T R:c1', 'sent', 'sent', 'sent'],
    'an id that repeats in a later step' => ['A:c1 R:c1 A:c1 R:c1', 'sent', 'sent', 'sent'],
    'an id that repeats while its first call has no result' => ['A:c1 A:c1 R:c1', 'sent', 'sent', 'sent'],
    'an id that repeats after its first call has two results' => ['A:c1 R:c1 R:c1 A:c1 R:c1', 'sent', 'sent', 'sent'],
    'an id that repeats, its second call with two results' => ['A:c1 R:c1 A:c1 R:c1 R:c1', 'sent', 'sent', 'sent'],
    'a result across a text reply' => ['A:c1 T R:c1', 'sent', 'sent', 'sent'],
    'one step after another' => ['A:c1 R:c1 A:c2 R:c2', 'sent', 'sent', 'sent'],
];

it('sends results as they are stored, whichever step they answer, when nothing runs', function (string $provider, string $path, string $shape, string $chat, string $anthropic, string $responses): void {
    $expected = match ($provider) {
        'anthropic' => $anthropic,
        'openai-responses' => $responses,
        default => $chat,
    };

    expect(ownStepSend($provider, $path, ownStepTurn($provider, $shape)))->toBe($expected === 'sent' ? [1, null] : [0, $expected]);
})->with($ownStepCells)->with($ownStepShapes);
