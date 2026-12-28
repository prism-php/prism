<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// On the Chat Completions format a result answers its call by the call's id.
// A call the provider sends with no id, an empty one, or one made only of
// invisible characters is given one when it arrives: "call_" and 32 lower-case
// hex digits (on Mistral, whose wire takes no other form, nine letters and
// digits), distinct from every other id in the response and in the request's
// history. The call runs and its result answers it under that id. Any other id
// is kept as it came. Every check reads the next request Prism sends, and what
// ran.

const CHAT_ID_ABSENT = "\0absent";

/**
 * @param  list<array{0: mixed, 1: string}>  $calls  id (or CHAT_ID_ABSENT), q
 * @return array{0: string, 1: string}
 */
function chatIdBodies(string $provider, bool $stream, array $calls): array
{
    $wire = array_map(fn (array $c, int $i): array => [
        ...($stream ? ['index' => $i] : []),
        ...($c[0] === CHAT_ID_ABSENT ? [] : ['id' => $c[0]]),
        'type' => 'function',
        'function' => ['name' => 'lookup', 'arguments' => json_encode(['q' => $c[1]])],
    ], $calls, array_keys($calls));
    $wrap = fn (array $data): array => $provider === 'qwen'
        ? ['output' => ['choices' => $data['choices']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r']
        : ['id' => 'c', 'object' => $stream ? 'chat.completion.chunk' : 'chat.completion', 'model' => 'm', ...$data, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];

    if (! $stream) {
        return [
            json_encode($wrap(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => $wire], 'finish_reason' => 'tool_calls']]])),
            json_encode($wrap(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']]])),
        ];
    }

    $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode($wrap(['choices' => [['index' => 0, $provider === 'qwen' ? 'message' : 'delta' => $delta, 'finish_reason' => $finish]]]))."\n\n";
    $done = $provider === 'qwen' ? '' : "data: [DONE]\n\n";

    return [
        $chunk(['role' => 'assistant', 'content' => null, 'tool_calls' => $wire], null).$chunk([], 'tool_calls').$done,
        $chunk(['role' => 'assistant', 'content' => 'done'], null).$chunk([], 'stop').$done,
    ];
}

/** @return array{ran: list<string>, calls: list<string>, answers: list<array{0: string, 1: string}>, sent: int, code: ?string} */
function chatIdRun(string $provider, string $path, array $calls, array $history = []): array
{
    foreach (['openai', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure'] as $key) {
        config()->set("prism.providers.{$key}.api_key", 'k');
    }
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.openai.api_format', 'chat_completions');

    [$first, $final] = chatIdBodies($provider, $path === 'stream', $calls);
    $type = $path === 'stream' ? 'text/event-stream' : 'application/json';
    Http::fake(['*' => Http::sequence()->push($first, 200, ['Content-Type' => $type])->whenEmpty(Http::response($final, 200, ['Content-Type' => $type]))]);

    $ran = [];
    $tool = Tool::as('lookup')->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return "found {$q}";
    });
    $code = null;

    try {
        $pending = Prism::text()->using($provider === 'openai-chat' ? 'openai' : $provider, 'm')->withTools([$tool])->withMaxSteps(3);
        $pending = $history === [] ? $pending->withPrompt('go') : $pending->withMessages($history);
        $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    $next = Http::recorded()->count() > 1 ? json_decode((string) Http::recorded()[1][0]->body(), true) : [];

    return ['ran' => $ran, ...chatIdOnWire($next), 'sent' => Http::recorded()->count(), 'code' => $code];
}

/** @return array{calls: list<string>, answers: list<array{0: string, 1: string}>} the call ids, and each result's id and content */
function chatIdOnWire(mixed $node): array
{
    $found = ['calls' => [], 'answers' => []];
    if (! is_array($node)) {
        return $found;
    }
    if (is_array($node['tool_calls'] ?? null)) {
        $found['calls'] = array_map(fn (array $c): string => (string) ($c['id'] ?? ''), $node['tool_calls']);
    }
    if (($node['role'] ?? null) === 'tool') {
        $found['answers'][] = [(string) ($node['tool_call_id'] ?? ''), is_string($node['content'] ?? null) ? $node['content'] : json_encode($node['content'] ?? null)];
    }
    foreach ($node as $value) {
        $inner = chatIdOnWire($value);
        $found = ['calls' => [...$found['calls'], ...$inner['calls']], 'answers' => [...$found['answers'], ...$inner['answers']]];
    }

    return $found;
}

/** The form a minted id takes on a provider. */
function chatIdForm(string $provider): string
{
    return $provider === 'mistral' ? '/\A[A-Za-z0-9]{9}\z/' : '/\Acall_[0-9a-f]{32}\z/';
}

afterEach(function (): void {
    ToolCallIds::createIdsUsing(null);
});

$chatIdCells = [];
foreach (['openai-chat', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure'] as $provider) {
    foreach (['text', 'stream'] as $path) {
        $chatIdCells["{$provider}/{$path}"] = [$provider, $path];
    }
}

it('gives a call that arrives with no id one of its own, runs it, and answers it under that id', function (string $provider, string $path, mixed $id): void {
    $run = chatIdRun($provider, $path, [[$id, 'a']]);

    expect($run['code'])->toBeNull()
        ->and($run['ran'])->toBe(['a'])
        ->and($run['calls'])->toHaveCount(1)
        ->and($run['calls'][0])->toMatch(chatIdForm($provider))
        ->and($run['answers'])->toBe([[$run['calls'][0], 'found a']]);
})->with($chatIdCells)->with([
    'no id' => [CHAT_ID_ABSENT],
    'an empty id' => [''],
    'an id of invisible characters only' => ["\u{200B}\u{FEFF}"],
]);

it('gives two calls that arrive with no id two distinct ids, runs both, and answers each under its own', function (string $provider, string $path): void {
    $run = chatIdRun($provider, $path, [['', 'a'], ['', 'b']]);

    expect($run['code'])->toBeNull()
        ->and($run['ran'])->toBe(['a', 'b'])
        ->and($run['calls'])->toHaveCount(2)
        ->and($run['calls'][0])->toMatch(chatIdForm($provider))
        ->and($run['calls'][1])->toMatch(chatIdForm($provider))
        ->and($run['calls'][0])->not->toBe($run['calls'][1])
        ->and($run['answers'])->toBe([[$run['calls'][0], 'found a'], [$run['calls'][1], 'found b']]);
})->with($chatIdCells);

it('keeps an id that has a visible character in it as it came', function (string $provider, string $path, string $id): void {
    $run = chatIdRun($provider, $path, [[$id, 'a']]);

    expect($run['code'])->toBeNull()
        ->and($run['ran'])->toBe(['a'])
        ->and($run['calls'])->toBe([$id])
        ->and($run['answers'])->toBe([[$id, 'found a']]);
})->with($chatIdCells)->with([
    'a plain id' => ['call_x'],
    'a Mongolian vowel separator' => ["\u{180E}"],
]);

it('gives an id no call of the response or of the history already holds, minting again when one would', function (string $provider, string $path): void {
    [$held, $next, $last] = $provider === 'mistral'
        ? ['aaaaaaaaa', 'bbbbbbbbb', 'ccccccccc']
        : ['call_'.str_repeat('a', 32), 'call_'.str_repeat('b', 32), 'call_'.str_repeat('c', 32)];
    // Every mint is first the history's id, then the one just given.
    $mints = [$held, $next, $held, $next, $last];
    ToolCallIds::createIdsUsing(function () use (&$mints): string {
        return array_shift($mints) ?? 'unexpected';
    });
    $history = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($held, 'lookup', ['q' => 'z'])]),
        new ToolResultMessage([new ToolResult($held, 'lookup', ['q' => 'z'], 'found z')]),
    ];

    $run = chatIdRun($provider, $path, [['', 'a'], ['', 'b']], $history);

    expect($run['code'])->toBeNull()
        ->and($run['ran'])->toBe(['a', 'b'])
        ->and($run['calls'])->toBe([$held, $next, $last])
        ->and($run['answers'])->toBe([[$held, 'found z'], [$next, 'found a'], [$last, 'found b']]);
})->with([
    'openai-chat/text' => ['openai-chat', 'text'],
    'openai-chat/stream' => ['openai-chat', 'stream'],
    'mistral/text' => ['mistral', 'text'],
    'mistral/stream' => ['mistral', 'stream'],
]);
