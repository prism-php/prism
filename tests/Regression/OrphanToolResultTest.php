<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool as ToolFacade;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A tool result answers a call made before it in the request. A conversation
// with one that names no such call goes out as it is stored, on every provider
// and send path. With an approved call still to run it is refused first, unless
// the result stands before the first turn with calls. An id that appears only in
// a turn's stored content is no call of the request, whichever stored list holds
// it.

function orphanCall(string $provider, string $id): ToolCall
{
    return str_starts_with($provider, 'openai') ? new ToolCall("fc_{$id}", 'probe', ['q' => 'a'], "call_{$id}") : new ToolCall($id, 'probe', ['q' => 'a']);
}

function orphanResult(string $provider, string $id): ToolResult
{
    return str_starts_with($provider, 'openai') ? new ToolResult("fc_{$id}", 'probe', ['q' => 'a'], 'ok', "call_{$id}") : new ToolResult($id, 'probe', ['q' => 'a'], 'ok');
}

/** @return array<int, Message> */
function orphanShape(string $provider, string $shape): array
{
    $o = str_starts_with($provider, 'openai');
    $stored = $o
        ? ['type' => 'function_call', 'id' => 'fc_s9', 'call_id' => 'call_s9', 'name' => 'probe', 'arguments' => '{"q":"a"}', 'status' => 'completed']
        : ['type' => 'tool_use', 'id' => 's9', 'name' => 'probe', 'input' => ['q' => 'a']];

    return match ($shape) {
        'control' => [new UserMessage('go'), new AssistantMessage('', [orphanCall($provider, 'c1')]), new ToolResultMessage([orphanResult($provider, 'c1')])],
        'no call at all' => [new UserMessage('go'), new ToolResultMessage([orphanResult($provider, 'c1')])],
        'names a call made later' => [new UserMessage('go'), new ToolResultMessage([orphanResult($provider, 'c1')]), new AssistantMessage('', [orphanCall($provider, 'c1')]), new ToolResultMessage([orphanResult($provider, 'c1')])],
        'names another id' => [new UserMessage('go'), new AssistantMessage('', [orphanCall($provider, 'c1')]), new ToolResultMessage([orphanResult($provider, 'c1'), orphanResult($provider, 'c2')])],
        'id only in a stored list nothing reads' => [new UserMessage('go'), new AssistantMessage('', [], ['a_list_nothing_reads' => [$stored]]), new ToolResultMessage([orphanResult($provider, 's9')]), new UserMessage('next')],
        'id only in reasoning' => [new UserMessage('go'), new AssistantMessage('', [], ['reasoning' => [$stored]]), new ToolResultMessage([orphanResult($provider, 's9')]), new UserMessage('next')],
    };
}

/**
 * A call under the id the stored result has, asked for and approved.
 *
 * @return array<int, Message>
 */
function orphanApproved(string $provider): array
{
    $call = orphanCall($provider, 'c1');

    return [
        new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

function orphanTool(int &$runs): Tool
{
    return ToolFacade::as('probe')->for('t')->withStringParameter('q', 't')->requiresApproval()->using(function (string $q) use (&$runs): string {
        $runs++;

        return 'ran once';
    });
}

/** @param  array<int, Message>  $messages */
function orphanSend(string $path, string $provider, array $messages, ?Tool $tool = null): ?Throwable
{
    foreach (['anthropic', 'openai', 'mistral', 'groq', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;
    $tools = $tool instanceof Tool ? [$tool] : [];

    try {
        if ($path === 'text') {
            Prism::text()->using($name, 'm')->withMessages($messages)->withTools($tools)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using($name, 'm')
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->withTools($tools)->asStructured();
        } else {
            iterator_count(Prism::text()->using($name, 'm')->withMessages($messages)->withTools($tools)->asStream());
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

$cells = [];
foreach (['anthropic', 'openai-responses', 'openai-chat', 'mistral', 'gemini', 'groq'] as $provider) {
    foreach (['text', 'stream', 'structured'] as $path) {
        if ($path === 'structured' && $provider === 'groq') {
            continue;
        }
        $cells["{$provider}/{$path}"] = [$provider, $path];
    }
}

// Every path that resumes an approved call.
$approvalCells = [];
foreach (['anthropic', 'openai-responses', 'openai-chat', 'mistral', 'gemini', 'vertex', 'groq', 'ollama'] as $provider) {
    foreach (['text', 'stream', 'structured'] as $path) {
        if ($path === 'structured' && in_array($provider, ['openai-chat', 'groq', 'ollama'], true)) {
            continue;
        }
        $approvalCells["{$provider}/{$path}"] = [$provider, $path];
    }
}

/**
 * The calls and the tool results of the request, each at its place.
 *
 * @return list<list<mixed>>
 */
function orphanSent(): array
{
    Http::assertSentCount(1);
    $body = Http::recorded()[0][0]->data();
    $items = [];

    // Gemini and Vertex: contents and parts. Responses: input. The others: messages.
    foreach ($body['contents'] ?? $body['input'] ?? $body['messages'] as $message) {
        $parts = $message['parts'] ?? (is_array($message['content'] ?? null) ? $message['content'] : [$message]);

        foreach ($message['tool_calls'] ?? [] as $call) {
            $items[] = ['call', $call['id'] ?? $call['function']['name']];
        }

        foreach ($parts as $part) {
            $items[] = match (true) {
                isset($part['functionCall']) => ['call', $part['functionCall']['name']],
                isset($part['functionResponse']) => ['result', $part['functionResponse']['name'], json_decode((string) $part['functionResponse']['response']['content'])],
                ($part['type'] ?? null) === 'tool_use' => ['call', $part['id']],
                ($part['type'] ?? null) === 'tool_result' => ['result', $part['tool_use_id'], $part['content']],
                ($part['type'] ?? null) === 'function_call' => ['call', $part['call_id']],
                ($part['type'] ?? null) === 'function_call_output' => ['result', $part['call_id'], $part['output']],
                ($message['role'] ?? null) === 'tool' => ['result', $message['tool_call_id'] ?? $message['tool_name'], $message['content']],
                default => ['text'],
            };
        }
    }

    // Neighbours in one role may share a message or not; only calls and results are compared.
    return array_values(array_filter($items, fn (array $item): bool => $item !== ['text']));
}

/**
 * The same, read from the conversation as it is stored.
 *
 * @param  array<int, Message>  $messages
 * @return list<list<mixed>>
 */
function orphanStored(string $provider, array $messages): array
{
    $byName = in_array($provider, ['gemini', 'vertex', 'ollama'], true);
    $items = [];

    foreach ($messages as $message) {
        foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
            $items[] = ['call', $byName ? $call->name : ($provider === 'openai-responses' ? ($call->resultId ?? $call->id) : $call->id)];
        }

        foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
            $items[] = ['result', $byName ? $result->toolName : ($provider === 'openai-responses' ? ($result->toolCallResultId ?? $result->toolCallId) : $result->toolCallId), $result->result];
        }
    }

    return $items;
}

it('sends a conversation with a tool result that answers no call as it is stored', function (string $provider, string $path, string $shape): void {
    $messages = orphanShape($provider, $shape);
    orphanSend($path, $provider, $messages);

    expect(orphanSent())->toBe(orphanStored($provider, $messages));
})->with($cells)->with(['no call at all', 'names a call made later', 'names another id', 'id only in a stored list nothing reads', 'id only in reasoning']);

it('refuses such a conversation before an approved call runs, sending nothing', function (string $provider, string $path): void {
    $runs = 0;
    $error = orphanSend($path, $provider, [...orphanShape($provider, 'names another id'), new UserMessage('next'), ...orphanApproved($provider)], orphanTool($runs));

    Http::assertNothingSent();
    expect($runs)->toBe(0)
        ->and($error)->toBeInstanceOf(PrismException::class)
        ->and($error instanceof Throwable && method_exists($error, 'code') ? $error->code() : null)->toBe(in_array($provider, ['gemini', 'vertex', 'ollama'], true) ? 'duplicate_tool_call_id' : 'unresolved_tool_result');
})->with($approvalCells);

it('runs an approved call once after a result that stands before the first turn with calls', function (string $provider, string $path): void {
    $runs = 0;
    $messages = [...orphanShape($provider, 'no call at all'), new UserMessage('next'), ...orphanApproved($provider)];
    orphanSend($path, $provider, $messages, orphanTool($runs));

    // The old result as it is stored, then the call, then the call's own result.
    [$old, $call] = orphanStored($provider, $messages);

    expect($runs)->toBe(1)
        ->and(orphanSent())->toBe([$old, $call, ['result', $call[1], 'ran once']]);
})->with($approvalCells);

it('sends a result that answers a call made before it', function (string $provider, string $path): void {
    orphanSend($path, $provider, orphanShape($provider, 'control'));

    Http::assertSentCount(1);
})->with($cells);
