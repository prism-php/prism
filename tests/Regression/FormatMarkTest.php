<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMessageMap;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A request is checked in the format of the provider sending it, whichever
// provider was sent it before. One request object first sent through a
// provider that pairs otherwise is checked by id when an id-paired provider
// sends it next. Every check counts what reached the second provider's host.

/** @return array{0: int, 1: ?string} requests that reached the second provider, and the refusal code */
function formatMarkReuse(string $first, string $second, string $path, array $messages, array $options = [], bool $everyResultPairs = false): array
{
    foreach (['anthropic', 'openai', 'mistral', 'groq', 'gemini', 'deepseek', 'xai', 'openrouter', 'ollama'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    $hosts = [];
    Http::fake(function (Request $request) use (&$hosts) {
        $hosts[] = parse_url($request->url(), PHP_URL_HOST);

        return Http::response(['error' => ['message' => 'stop']], 400);
    });

    $pending = $path === 'structured'
        ? Prism::structured()->using($second, 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
        : Prism::text()->using($second, 'm');
    $request = $pending->withMessages($messages)->withProviderOptions($options)->toRequest();

    // As before an approved call runs; without it a result of no call is sent.
    if ($everyResultPairs) {
        $request->requireEveryResultToPair();
    }

    $manager = app(PrismManager::class);
    $send = function (string $provider) use ($manager, $path, $request): ?string {
        try {
            $resolved = $manager->resolve($provider);
            match ($path) {
                'text' => $resolved->text($request),
                'structured' => $resolved->structured($request),
                default => iterator_count($resolved->stream($request)),
            };
        } catch (Throwable $e) {
            return method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
        }

        return null;
    };

    $send($first);
    $before = count($hosts);
    $code = $send($second);

    return [count($hosts) - $before, $code];
}

function formatMarkCells(): array
{
    $cells = [];

    foreach (['anthropic', 'mistral', 'groq', 'deepseek', 'xai', 'openrouter'] as $provider) {
        foreach (['text', 'stream', 'structured'] as $path) {
            if ($path === 'structured' && ! in_array($provider, ['anthropic', 'mistral'], true)) {
                continue;
            }
            $cells["{$provider}/{$path}"] = [$provider, $path];
        }
    }

    return $cells;
}

it('checks a result by id on an id-paired provider after a Responses send that continued a stored response', function (string $provider, string $path): void {
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('call_1', 'lookup', ['q' => 'a'], 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'lookup', ['q' => 'a'], 'found', 'call_1'), new ToolResult('call_9', 'lookup', ['q' => 'a'], 'found', 'call_9')]),
        new UserMessage('next'),
    ];

    [$sent, $code] = formatMarkReuse('openai', $provider, $path, $messages, ['previous_response_id' => 'resp_1'], everyResultPairs: true);

    expect($code)->toBe('unresolved_tool_result');
    expect($sent)->toBe(0);
})->with(formatMarkCells());

it('refuses an empty id on an id-paired provider after a name-paired send', function (string $provider, string $path): void {
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'lookup', ['q' => 'a'])]),
        new ToolResultMessage([new ToolResult('', 'lookup', ['q' => 'a'], 'found')]),
        new UserMessage('next'),
    ];

    [$sent, $code] = formatMarkReuse('gemini', $provider, $path, $messages);

    expect($code)->toBe('invalid_tool_call_id');
    expect($sent)->toBe(0);
})->with(formatMarkCells());

it('refuses to write an empty tool_use id from stored Anthropic content', function (bool $answered): void {
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'lookup', ['q' => 'a'])], ['content_blocks' => [
            ['type' => 'tool_use', 'id' => '', 'name' => 'lookup', 'input' => ['q' => 'a']],
        ]]),
        ...($answered ? [new ToolResultMessage([new ToolResult('', 'lookup', ['q' => 'a'], 'found')])] : []),
        new UserMessage('next'),
    ];
    $code = null;

    try {
        AnthropicMessageMap::map($messages);
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    expect($code)->toBe('invalid_tool_call_id');
})->with(['with a result' => [true], 'with no result' => [false]]);

it('still sends a paired turn on an id-paired provider after a Responses send', function (string $provider, string $path): void {
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('call_1', 'lookup', ['q' => 'a'], 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'lookup', ['q' => 'a'], 'found', 'call_1')]),
        new UserMessage('next'),
    ];

    [$sent] = formatMarkReuse('openai', $provider, $path, $messages, ['previous_response_id' => 'resp_1']);

    expect($sent)->toBe(1);
})->with(formatMarkCells());
