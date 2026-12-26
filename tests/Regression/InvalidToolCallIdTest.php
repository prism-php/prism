<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// An id made of nothing but invisible characters (whitespace, separators,
// zero-width and format characters, listed one by one below) is empty: it
// names nothing, and a request carrying one where an id is sent is refused as
// invalid_tool_call_id before anything is said about pairing. Any id with
// another character in it is an id, sent and compared exactly as written.
// Every check reads the wire.

const INVALID_ID_INVISIBLE = [
    0x0000, 0x0009, 0x000A, 0x000B, 0x000C, 0x000D, 0x0020, 0x0085, 0x00A0, 0x1680,
    0x2000, 0x2001, 0x2002, 0x2003, 0x2004, 0x2005, 0x2006, 0x2007, 0x2008, 0x2009,
    0x200A, 0x200B, 0x200C, 0x200D, 0x2028, 0x2029, 0x202F, 0x205F, 0x3000, 0xFEFF,
];

/** @return array{0: int, 1: ?string, 2: list<string>} requests sent, the refusal code, the result ids on the wire */
function invalidIdSend(string $provider, string $path, array $messages, array $options = [], array $tools = []): array
{
    foreach (['anthropic', 'openai', 'mistral'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->data();

        return Http::response(['error' => ['message' => 'stop']], 400);
    });
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;
    $code = null;

    try {
        $pending = $path === 'structured'
            ? Prism::structured()->using($name, 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
            : Prism::text()->using($name, 'm');
        $pending = $pending->withMessages($messages)->withProviderOptions($options)->withTools($tools);
        match ($path) {
            'text' => $pending->asText(),
            'structured' => $pending->asStructured(),
            default => iterator_count($pending->asStream()),
        };
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    $ids = [];

    foreach ($bodies[0]['messages'] ?? [] as $message) {
        if (($message['role'] ?? null) === 'tool') {
            $ids[] = $message['tool_call_id'];
        }

        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'tool_result') {
                $ids[] = $part['tool_use_id'];
            }
        }
    }

    foreach ($bodies[0]['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $ids[] = $item['call_id'];
        }
    }

    return [count($bodies), $code, $ids];
}

function invalidIdTurn(string $provider, string $callId, string $resultId): array
{
    $responses = $provider === 'openai-responses';

    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($responses ? 'fc_1' : $callId, 'lookup', ['q' => 'a'], $responses ? $callId : null)]),
        new ToolResultMessage([new ToolResult($responses ? 'fc_1' : $resultId, 'lookup', ['q' => 'a'], 'found', $responses ? $resultId : null)]),
        new UserMessage('next'),
    ];
}

$providers = ['anthropic', 'openai-chat', 'mistral', 'openai-responses'];
$cells = [];
foreach ($providers as $provider) {
    foreach (['text', 'stream', 'structured'] as $path) {
        $cells["{$provider}/{$path}"] = [$provider, $path];
    }
}

$invisible = [];
foreach (INVALID_ID_INVISIBLE as $codepoint) {
    $invisible[sprintf('U+%04X', $codepoint)] = [mb_chr($codepoint, 'UTF-8')];
}

it('refuses an empty id as invalid, on every path', function (string $provider, string $path): void {
    expect(array_slice(invalidIdSend($provider, $path, invalidIdTurn($provider, '', '')), 0, 2))->toBe([0, 'invalid_tool_call_id']);
})->with($cells);

it('refuses an id made only of one invisible character as invalid', function (string $provider, string $id): void {
    expect(array_slice(invalidIdSend($provider, 'text', invalidIdTurn($provider, $id, $id)), 0, 2))->toBe([0, 'invalid_tool_call_id']);
    expect(array_slice(invalidIdSend($provider, 'text', invalidIdTurn($provider, $id.$id, 'c1')), 0, 2))->toBe([0, 'invalid_tool_call_id']);
})->with($providers)->with($invisible);

it('sends an id with visible content exactly as written', function (string $provider): void {
    [$sent, , $ids] = invalidIdSend($provider, 'text', invalidIdTurn($provider, ' id ', ' id '));

    expect([$sent, $ids])->toBe([1, [' id ']]);

    // Nothing runs, so a result under another id goes out as it is stored.
    [$sent, , $ids] = invalidIdSend($provider, 'text', invalidIdTurn($provider, ' id ', 'id'));

    expect([$sent, $ids])->toBe([1, ['id']]);
})->with($providers);

it('treats a character outside the invisible list as content', function (string $provider): void {
    $id = "\u{180E}";

    [$sent, , $ids] = invalidIdSend($provider, 'text', invalidIdTurn($provider, $id, $id));

    expect([$sent, $ids])->toBe([1, [$id]]);
})->with($providers);

it('says an id is invalid before it says two calls share one', function (string $provider): void {
    $responses = $provider === 'openai-responses';
    $call = fn (string $id, string $q): ToolCall => new ToolCall($responses ? "fc_{$q}" : $id, 'lookup', ['q' => $q], $responses ? $id : null);

    expect(array_slice(invalidIdSend($provider, 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [$call('c1', 'a'), $call('c1', 'b'), $call('', 'c')]),
        new UserMessage('next'),
    ]), 0, 2))->toBe([0, 'invalid_tool_call_id']);
})->with($providers);

it('continues no stored response for a previous_response_id made only of invisible characters', function (string $previous): void {
    // The approved call would run in this send, so every result has to pair.
    $tool = Tool::as('lookup')->for('t')->withStringParameter('q', 't')->using(fn (string $q): string => 'ran')->requiresApproval();

    expect(array_slice(invalidIdSend('openai-responses', 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'lookup', ['q' => 'a'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1')]),
        new ToolResultMessage([new ToolResult('fc_held', 'lookup', ['q' => 'a'], 'found', 'call_held')], [new ToolApprovalResponse('apr_1', true)]),
    ], ['previous_response_id' => $previous], [$tool]), 0, 2))->toBe([0, 'unresolved_tool_result']);
})->with(['U+3000' => ["\u{3000}"], 'U+FEFF' => ["\u{FEFF}"], 'U+0020' => [' ']]);

it('refuses a stored server tool block with an empty id as invalid', function (string $block): void {
    $content = $block === 'server_tool_use'
        ? [['type' => 'server_tool_use', 'id' => '', 'name' => 'web_search', 'input' => ['query' => 'w']], ['type' => 'text', 'text' => 'Found.']]
        : [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'w']], ['type' => 'web_search_tool_result', 'tool_use_id' => "\u{200B}", 'content' => []], ['type' => 'text', 'text' => 'Found.']];

    expect(array_slice(invalidIdSend('anthropic', 'text', [
        new UserMessage('go'),
        new AssistantMessage('Found.', [], ['content_blocks' => $content]),
        new UserMessage('next'),
    ]), 0, 2))->toBe([0, 'invalid_tool_call_id']);
})->with(['server_tool_use', 'web_search_tool_result']);
