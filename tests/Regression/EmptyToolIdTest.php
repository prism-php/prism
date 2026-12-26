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

// A wire format that pairs a tool result by id cannot send an empty one: a
// tool call or result with an empty id is refused there. A format that pairs
// by tool name (Gemini, Ollama's native API) keys a call with no id by its
// name, within the assistant message just before the results. Before an
// approved call runs, a result must name a call of that message, and a call
// answered twice cannot be paired; where nothing runs, the conversation goes
// out as it is stored. Every check reads the wire.

/** @return array{0: int, 1: ?string} requests sent, and the refusal code */
function emptyIdSend(string $path, string $provider, array $messages): array
{
    foreach (['anthropic', 'openai', 'mistral', 'groq', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $sent = 0;
    Http::fake(function (Request $request) use (&$sent) {
        $sent++;

        return Http::response(['error' => ['message' => 'stop']], 400);
    });
    $code = null;

    try {
        if ($path === 'text') {
            Prism::text()->using($provider, 'm')->withMessages($messages)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using($provider, 'm')
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->asStructured();
        } else {
            iterator_count(Prism::text()->using($provider, 'm')->withMessages($messages)->asStream());
        }
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return [$sent, $code];
}

function emptyIdCells(array $providers): array
{
    $cells = [];

    foreach ($providers as $provider) {
        foreach (['text', 'stream', 'structured'] as $path) {
            if ($path === 'structured' && $provider === 'groq') {
                continue;
            }
            $cells["{$provider}/{$path}"] = [$provider, $path];
        }
    }

    return $cells;
}

$idPaired = emptyIdCells(['anthropic', 'openai', 'mistral', 'groq']);
$namePaired = emptyIdCells(['gemini', 'ollama']);

$call = fn (string $id, string $name = 'lookup'): ToolCall => new ToolCall($id, $name, ['q' => 'a']);
$result = fn (string $id, string $name = 'lookup'): ToolResult => new ToolResult($id, $name, ['q' => 'a'], 'found');

it('refuses an empty tool call or result id on a format that pairs by id', function (string $provider, string $path, string $shape) use ($call, $result): void {
    $messages = match ($shape) {
        'an empty call id and an empty result id' => [new UserMessage('go'), new AssistantMessage('', [$call('')]), new ToolResultMessage([$result('')]), new UserMessage('next')],
        'an empty call id with no result' => [new UserMessage('go'), new AssistantMessage('', [$call('')]), new UserMessage('next')],
    };

    expect(emptyIdSend($path, $provider, $messages))->toBe([0, 'invalid_tool_call_id']);
})->with($idPaired)->with(['an empty call id and an empty result id', 'an empty call id with no result']);

it('sends a name-paired result for the first of two empty-id calls of its message that share its name', function (string $provider, string $path) use ($call, $result): void {
    [$sent, $code] = emptyIdSend($path, $provider, [
        new UserMessage('go'),
        new AssistantMessage('', [$call(''), $call('')]),
        new ToolResultMessage([$result('')]),
        new UserMessage('next'),
    ]);

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result', 'invalid_tool_call_id']);
})->with($namePaired);

it('sends two name-paired results for one empty-id call, when nothing runs', function (string $provider, string $path) use ($call, $result): void {
    [$sent, $code] = emptyIdSend($path, $provider, [
        new UserMessage('go'),
        new AssistantMessage('', [$call('')]),
        new ToolResultMessage([$result(''), $result('')]),
        new UserMessage('next'),
    ]);

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result', 'invalid_tool_call_id']);
})->with($namePaired);

it('sends a name-paired result naming a call of an earlier message only, when nothing runs', function (string $provider, string $path) use ($call, $result): void {
    [$sent, $code] = emptyIdSend($path, $provider, [
        new UserMessage('go'),
        new AssistantMessage('', [$call('')]),
        new ToolResultMessage([$result('')]),
        new UserMessage('next'),
        new AssistantMessage('', [$call('', 'other')]),
        new ToolResultMessage([$result('', 'other'), $result('')]),
        new UserMessage('again'),
    ]);

    expect($sent)->toBe(1)->and($code)->not->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result', 'invalid_tool_call_id']);
})->with($namePaired);

it('sends a name-paired turn of empty-id calls with distinct names', function (string $provider, string $path) use ($call, $result): void {
    [$sent] = emptyIdSend($path, $provider, [
        new UserMessage('go'),
        new AssistantMessage('', [$call(''), $call('', 'other')]),
        new ToolResultMessage([$result(''), $result('', 'other')]),
        new UserMessage('next'),
    ]);

    expect($sent)->toBeGreaterThan(0);
})->with($namePaired);
