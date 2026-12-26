<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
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

/*
 * Gemini, Vertex and Ollama pair a result with its call by the tool's name.
 * A stored conversation whose results do not all pair is sent in the order it
 * is stored where no tool runs, and is refused before an approved tool runs.
 */

/** @return array{code: ?string, ran: list<string>, orders: list<list<string>>} */
function pairedByNameSend(string $provider, string $path, array $messages): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $bodies = $ran = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $provider, $path) {
        $bodies[] = json_decode((string) $request->body(), true);
        $reply = $provider === 'ollama'
            ? ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => '{"v":"OK"}'], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"v":"OK"}']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];
        $line = (string) json_encode($reply);

        return Http::response($path !== 'stream' ? $line : ($provider === 'ollama' ? "{$line}\n" : "data: {$line}\n\n"), 200, ['Content-Type' => $path === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = function (string $name) use (&$ran) {
        return Tool::as($name)->for('t')->withStringParameter('to', 't')->using(function (string $to) use ($name, &$ran): string {
            $ran[] = "{$name} {$to}";

            return "NOW_{$to}";
        });
    };
    $tools = [$tool('look'), $tool('pay')->requiresApproval()];

    try {
        if ($path === 'structured') {
            Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('v', 'v')], ['v']))->withTools($tools)->withMaxSteps(3)->withMessages($messages)->asStructured();
        } else {
            $pending = Prism::text()->using($provider, 'm')->withTools($tools)->withMaxSteps(3)->withMessages($messages);
            $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
        }
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'ran' => $ran, 'orders' => array_map(pairedByNameOrder(...), $bodies)];
}

/** What a request holds, in its order: calls, results and texts. */
function pairedByNameOrder(array $body): array
{
    $order = [];

    foreach ($body['contents'] ?? $body['messages'] as $message) {
        if (($message['role'] ?? null) === 'tool') {
            $order[] = "result {$message['tool_name']} {$message['content']}";

            continue;
        }

        foreach ($message['tool_calls'] ?? [] as $call) {
            $order[] = "call {$call['function']['name']} {$call['function']['arguments']['to']}";
        }

        foreach ($message['parts'] ?? [['text' => $message['content'] ?? '']] as $part) {
            $line = match (true) {
                isset($part['functionCall']) => "call {$part['functionCall']['name']} {$part['functionCall']['args']['to']}",
                isset($part['functionResponse']) => "result {$part['functionResponse']['name']} ".json_decode((string) $part['functionResponse']['response']['content']),
                default => $part['text'] ?? '',
            };

            if ($line !== '') {
                $order[] = $line;
            }
        }
    }

    return $order;
}

function pairedByNameCall(string $tool, string $to): ToolCall
{
    return new ToolCall("call_{$to}", $tool, ['to' => $to]);
}

function pairedByNameResult(string $tool, string $to, string $text): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult("call_{$to}", $tool, ['to' => $to], $text)]);
}

/** A question about a payment, and what was decided. */
function pairedByNameAsks(string $to, bool ...$decided): array
{
    return [
        new AssistantMessage('', [pairedByNameCall('pay', $to)], [], [new ToolApprovalRequest("apr_{$to}", "call_{$to}", ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        ...array_map(fn (bool $yes): ToolResultMessage => new ToolResultMessage([], [new ToolApprovalResponse("apr_{$to}", $yes)]), array_values($decided)),
    ];
}

dataset('paired by name', function (): iterable {
    foreach (['gemini', 'vertex', 'ollama'] as $provider) {
        foreach (['text', 'stream', 'structured'] as $path) {
            yield "{$provider} {$path}" => [$provider, $path];
        }
    }
});

// The structured handler of Ollama calls no tools and reads no decisions.
dataset('paired by name, resumes', function (): iterable {
    foreach (['gemini', 'vertex', 'ollama'] as $provider) {
        foreach ($provider === 'ollama' ? ['text', 'stream'] : ['text', 'stream', 'structured'] as $path) {
            yield "{$provider} {$path}" => [$provider, $path];
        }
    }
});

const PAIRED_BY_NAME_MAY = 'Tool call has no stored result, it may have run';

dataset('stored without a pair', [
    'a result under another name' => [
        fn (): array => [new AssistantMessage('', [pairedByNameCall('look', 'Ann')]), pairedByNameResult('other', 'Ann', 'SEEN'), new UserMessage('NEXT')],
        ['call look Ann', 'result other SEEN', 'NEXT'],
    ],
    'two results for one call' => [
        fn (): array => [new AssistantMessage('', [pairedByNameCall('look', 'Ann')]), pairedByNameResult('look', 'Ann', 'ONE'), pairedByNameResult('look', 'Ann', 'TWO'), new UserMessage('NEXT')],
        ['call look Ann', 'result look ONE', 'result look TWO', 'NEXT'],
    ],
    'a no, then one result' => [
        fn (): array => [...pairedByNameAsks('Ann', false), pairedByNameResult('pay', 'Ann', PAIRED_BY_NAME_MAY), new AssistantMessage('FINE'), new UserMessage('WAIT'), pairedByNameResult('pay', 'Ann', 'PAID'), new UserMessage('NEXT')],
        ['call pay Ann', 'result pay '.PAIRED_BY_NAME_MAY, 'FINE', 'WAIT', 'result pay PAID', 'NEXT'],
    ],
    'a yes, then two different results' => [
        fn (): array => [...pairedByNameAsks('Ann', true), pairedByNameResult('pay', 'Ann', PAIRED_BY_NAME_MAY), new AssistantMessage('FINE'), new UserMessage('WAIT'), pairedByNameResult('pay', 'Ann', 'PAID'), pairedByNameResult('pay', 'Ann', 'OTHER'), new UserMessage('NEXT')],
        ['call pay Ann', 'result pay '.PAIRED_BY_NAME_MAY, 'FINE', 'WAIT', 'result pay PAID', 'result pay OTHER', 'NEXT'],
    ],
]);

it('sends a stored conversation without a pair for each result in its order', function (string $provider, string $path, Closure $chat, array $order): void {
    $sent = pairedByNameSend($provider, $path, [new UserMessage('GO'), ...$chat()]);

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, [], [['GO', ...$order]]]);
})->with('paired by name')->with('stored without a pair');

it('refuses it before an approved tool runs', function (string $provider, string $path, Closure $chat): void {
    $sent = pairedByNameSend($provider, $path, [new UserMessage('GO'), ...$chat(), ...pairedByNameAsks('Bob', true)]);

    expect([$sent['ran'], $sent['orders']])->toBe([[], []])
        ->and($sent['code'])->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result']);
})->with('paired by name, resumes')->with('stored without a pair');

it('runs the approved tool once where every result has its call', function (string $provider, string $path): void {
    $sent = pairedByNameSend($provider, $path, [
        new UserMessage('GO'), new AssistantMessage('', [pairedByNameCall('look', 'Ann')]), pairedByNameResult('look', 'Ann', 'SEEN'), new UserMessage('NEXT'), ...pairedByNameAsks('Bob', true),
    ]);

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, ['pay Bob'], [['GO', 'call look Ann', 'result look SEEN', 'NEXT', 'call pay Bob', 'result pay NOW_Bob']]]);
})->with('paired by name, resumes');
