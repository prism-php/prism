<?php

declare(strict_types=1);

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

// An Anthropic turn with stored content is sent as that content. A call of the
// turn that a result answers and that the stored content does not hold is sent
// with it, so the result has its call. A call the provider declined before a
// fallback is held there and stays out: a result of it is refused and nothing
// is sent. The turns in Fixtures/anthropic/stored are stored turns of a
// streamed reply, as an app keeps them. Every check reads what ran and what was
// sent.

const OMITTED_CALL_REFUSAL = 'unresolved_tool_result';

/** @return list<object> the stored turn between two user messages */
function omittedCallHistory(string $fixture): array
{
    $messages = array_map(fn (array $message): object => $message['type'] === 'assistant'
        ? new AssistantMessage($message['content'], array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments']), $message['tool_calls']), $message['additional_content'])
        : new ToolResultMessage(array_map(fn (array $result): ToolResult => new ToolResult($result['tool_call_id'], $result['tool_name'], $result['args'], $result['result']), $message['tool_results'])),
        json_decode((string) file_get_contents(__DIR__."/../Fixtures/anthropic/stored/{$fixture}.json"), true));

    return [new UserMessage('go'), ...$messages, new UserMessage('next')];
}

/**
 * @param  list<object>  $messages
 * @return array{sent: int, code: ?string, calls: list<string>, results: list<string>}
 */
function omittedCallSend(string $mode, array $messages, array $tools = []): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::fake(fn () => Http::response(['error' => ['type' => 'x', 'message' => 'stop']], 400));
    $code = null;

    try {
        $request = ($mode === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))
            : Prism::text())->using('anthropic', 'm')->withTools($tools)->withMessages($messages);
        match ($mode) {
            'structured' => $request->asStructured(),
            'stream' => iterator_count($request->asStream()),
            default => $request->asText(),
        };
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : null;
    }

    $sent = Http::recorded();
    $blocks = $sent->isEmpty() ? [] : array_merge(...array_map(
        fn (array $message): array => is_array($message['content']) ? $message['content'] : [],
        json_decode((string) $sent[0][0]->body(), true)['messages']
    ));

    return [
        'sent' => $sent->count(),
        'code' => $code,
        'calls' => array_values(array_column(array_filter($blocks, fn (array $block): bool => $block['type'] === 'tool_use'), 'id')),
        'results' => array_values(array_column(array_filter($blocks, fn (array $block): bool => $block['type'] === 'tool_result'), 'tool_use_id')),
    ];
}

dataset('omitted call modes', ['text', 'stream', 'structured']);
dataset('releases that stored a fallback turn', ['v0.132.0', 'v0.156.2']);

it('refuses a stored fallback turn whose results answer the declined call too', function (string $release, string $mode): void {
    $run = omittedCallSend($mode, omittedCallHistory("fallback-turn-answered-{$release}"));

    expect($run['sent'])->toBe(0)
        ->and($run['code'])->toBe(OMITTED_CALL_REFUSAL);
})->with('releases that stored a fallback turn')->with('omitted call modes');

it('sends a stored fallback turn whose results answer only the call that was kept', function (string $release, string $mode): void {
    $run = omittedCallSend($mode, omittedCallHistory("fallback-turn-{$release}"));

    expect($run)->toBe(['sent' => 1, 'code' => null, 'calls' => ['toolu_t2'], 'results' => ['toolu_t2']]);
})->with('releases that stored a fallback turn')->with('omitted call modes');

/** @return list<string> every block of the request, in order: its type, its id and what it holds */
function omittedCallBlocks(): array
{
    $out = [];

    foreach (json_decode((string) Http::recorded()[0][0]->body(), true)['messages'] as $message) {
        foreach ($message['content'] as $block) {
            $out[] = $message['role'].' '.match ($block['type']) {
                'text' => 'text '.$block['text'],
                'tool_use' => "tool_use {$block['id']} {$block['name']} ".json_encode($block['input']),
                'tool_result' => "tool_result {$block['tool_use_id']}",
                default => $block['type'],
            };
        }
    }

    return $out;
}

it('sends a call the stored content does not hold beside its result', function (string $mode): void {
    $run = omittedCallSend($mode, [
        new UserMessage('go'),
        new AssistantMessage('Hi.', [new ToolCall('toolu_1', 'look', ['q' => 'a'])], ['content_blocks' => [['type' => 'text', 'text' => 'Hi.']]]),
        new ToolResultMessage([new ToolResult('toolu_1', 'look', ['q' => 'a'], 'found')]),
        new UserMessage('next'),
    ]);

    expect([$run['sent'], $run['code']])->toBe([1, null])
        ->and(array_slice(omittedCallBlocks(), 0, 5))->toBe(['user text go', 'assistant text Hi.', 'assistant tool_use toolu_1 look {"q":"a"}', 'user tool_result toolu_1', 'user text next']);
})->with('omitted call modes');

it('sends the call that is missing after the one the stored content holds, each once', function (string $mode): void {
    $run = omittedCallSend($mode, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_1', 'look', ['q' => 'a']), new ToolCall('toolu_2', 'look', ['q' => 'b'])], ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'look', 'input' => ['q' => 'b']]]]),
        new ToolResultMessage([new ToolResult('toolu_1', 'look', ['q' => 'a'], 'found a'), new ToolResult('toolu_2', 'look', ['q' => 'b'], 'found b')]),
    ]);

    expect($run)->toBe(['sent' => 1, 'code' => null, 'calls' => ['toolu_2', 'toolu_1'], 'results' => ['toolu_1', 'toolu_2']]);
})->with('omitted call modes');

it('leaves out a call the stored content does not hold when nothing answers it', function (string $mode): void {
    $run = omittedCallSend($mode, [
        new UserMessage('go'),
        new AssistantMessage('Hi.', [new ToolCall('toolu_1', 'look', ['q' => 'a'])], ['content_blocks' => [['type' => 'text', 'text' => 'Hi.']]]),
        new UserMessage('next'),
    ]);

    expect($run)->toBe(['sent' => 1, 'code' => null, 'calls' => [], 'results' => []]);
})->with('omitted call modes');

it('sends the same turn stored without content', function (string $mode): void {
    $run = omittedCallSend($mode, [
        new UserMessage('go'),
        new AssistantMessage('Hi.', [new ToolCall('toolu_1', 'look', ['q' => 'a'])]),
        new ToolResultMessage([new ToolResult('toolu_1', 'look', ['q' => 'a'], 'found')]),
        new UserMessage('next'),
    ]);

    expect($run)->toBe(['sent' => 1, 'code' => null, 'calls' => ['toolu_1'], 'results' => ['toolu_1']]);
})->with('omitted call modes');

/** @return array{int, array<string, mixed>} how often the approved tool ran, and the request */
function omittedCallApproved(string $mode, AssistantMessage $turn): array
{
    $ran = 0;
    $tool = Tool::as('look')->for('l')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'found';
    })->requiresApproval();
    $run = omittedCallSend($mode, [new UserMessage('go'), $turn, new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])], [$tool]);

    return [$ran, $run];
}

it('sends an approved call the stored content does not hold beside the result of its run', function (string $mode): void {
    [$ran, $run] = omittedCallApproved($mode, new AssistantMessage('Hi.', [new ToolCall('toolu_1', 'look', ['q' => 'a'])], ['content_blocks' => [['type' => 'text', 'text' => 'Hi.']]], [new ToolApprovalRequest('apr_1', 'toolu_1')]));

    expect($ran)->toBe(1)
        ->and($run)->toBe(['sent' => 1, 'code' => null, 'calls' => ['toolu_1'], 'results' => ['toolu_1']]);
})->with('omitted call modes');

it('does not run a call the provider declined before a fallback', function (string $mode): void {
    [$ran, $run] = omittedCallApproved($mode, new AssistantMessage('Hi.', [new ToolCall('toolu_1', 'look', ['q' => 'a'])], ['content_blocks' => [
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'look', 'input' => ['q' => 'a']],
        ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']],
        ['type' => 'text', 'text' => 'Hi.'],
    ]], [new ToolApprovalRequest('apr_1', 'toolu_1')]));

    expect($ran)->toBe(0)
        ->and($run)->toBe(['sent' => 0, 'code' => OMITTED_CALL_REFUSAL, 'calls' => [], 'results' => []]);
})->with('omitted call modes');
