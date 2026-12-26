<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * Anthropic reads the input of a server tool call as a JSON object. A text
 * that stands for no input is sent as an empty object. A text that holds an
 * object with values is refused, so that no value is dropped or sent as text.
 */

/**
 * The events of a streamed Anthropic reply with these blocks.
 *
 * @param  array<string, mixed>  $reply
 */
function serverInputStream(array $reply): string
{
    $events = [['type' => 'message_start', 'message' => [...$reply, 'content' => [], 'stop_reason' => null]]];

    foreach ($reply['content'] as $index => $block) {
        [$start, $delta] = match ($block['type']) {
            'text' => [[...$block, 'text' => ''], ['type' => 'text_delta', 'text' => $block['text']]],
            'tool_use' => [[...$block, 'input' => new stdClass], ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]],
            default => [$block, null],
        };
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $start];

        if ($delta !== null) {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta];
        }

        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }

    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $reply['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
}

/**
 * Sends these messages with the tool `use`. The first replies hold the given
 * blocks, every later one is a plain text.
 *
 * @param  array<int, mixed>  $messages
 * @param  list<list<array<string, mixed>>>  $replies
 * @return array{refused: ?string, message: string, runs: int, bodies: list<string>}
 */
function serverInputSend(string $way, array $messages, array $replies = [], bool $asks = false): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = [];
    $runs = 0;
    Http::swap(new Factory);
    Http::fake(function (Request $request) use (&$bodies, $replies, $way) {
        $bodies[] = $request->body();
        $blocks = $replies[count($bodies) - 1] ?? [['type' => 'text', 'text' => '{"ok":"yes"}']];
        $calls = array_filter($blocks, fn (array $block): bool => $block['type'] === 'tool_use') !== [];
        $reply = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $blocks, 'stop_reason' => $calls ? 'tool_use' : 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        return $way === 'streamed'
            ? Http::response(serverInputStream($reply), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($reply);
    });
    $tool = (new Tool)->as('use')->for('t')->withStringParameter('a', 'a')->using(function (string $a) use (&$runs): string {
        $runs++;

        return 'RAN';
    });
    $tool = $asks ? $tool->requiresApproval() : $tool;
    $schema = new ObjectSchema('o', 'o', [new StringSchema('ok', 'ok')], ['ok']);
    $refused = null;
    $message = '';

    try {
        match ($way) {
            'text' => Prism::text()->using('anthropic', 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asText(),
            'structured' => Prism::structured()->using('anthropic', 'm')->withSchema($schema)->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asStructured(),
            'streamed' => iterator_count(Prism::text()->using('anthropic', 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asStream()),
        };
    } catch (PrismException $e) {
        $refused = method_exists($e, 'code') ? $e->code() : $e::class;
        $message = $e->getMessage();
    }

    return ['refused' => $refused, 'message' => $message, 'runs' => $runs, 'bodies' => $bodies];
}

/**
 * A server tool call of this kind and its result.
 *
 * @param  array<string, mixed>  $input  the field `input`, or nothing
 * @return list<array<string, mixed>>
 */
function serverInputBlocks(string $type, array $input): array
{
    return [
        ['type' => $type, 'id' => 'srvtoolu_1', 'name' => 'web_search', ...$input],
        ['type' => $type === 'mcp_tool_use' ? 'mcp_tool_result' : 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
    ];
}

/**
 * A stored turn with these blocks, and a new question behind it.
 *
 * @param  list<array<string, mixed>>  $blocks
 * @return list<mixed>
 */
function serverInputStored(array $blocks): array
{
    return [new UserMessage('GO'), new AssistantMessage('done', [], ['content_blocks' => [...$blocks, ['type' => 'text', 'text' => 'done']]]), new UserMessage('ON')];
}

/** The server tool call of a request as it is written there. */
function serverInputSent(string $body): string
{
    foreach (json_decode($body)->messages as $message) {
        foreach (is_array($message->content) ? $message->content : [] as $block) {
            if (in_array($block->type, ['server_tool_use', 'mcp_tool_use'], true)) {
                return property_exists($block, 'input') ? json_encode($block->input) : 'no input';
            }
        }
    }

    return 'no call';
}

dataset('server input kinds', ['server_tool_use', 'mcp_tool_use']);
dataset('server input ways', ['text', 'structured', 'streamed']);

it('sends a stored server tool input as an object', function (array $input, string $sent, string $type): void {
    $got = serverInputSend('text', serverInputStored(serverInputBlocks($type, $input)));

    expect([$got['refused'], count($got['bodies']), serverInputSent($got['bodies'][0] ?? '{"messages":[]}')])->toBe([null, 1, $sent]);
})->with([
    'an object with a value' => [['input' => ['query' => 'a']], '{"query":"a"}'],
    'an object with an empty value' => [['input' => ['query' => '']], '{"query":""}'],
    'a decoded object' => [['input' => (object) ['query' => 'a']], '{"query":"a"}'],
    'an empty object' => [['input' => []], '{}'],
    'an empty text' => [['input' => ''], '{}'],
    'the text of an empty object' => [['input' => '{}'], '{}'],
    'the text of an empty object with spaces' => [['input' => ' { } '], '{}'],
    'the text of an empty list' => [['input' => '[]'], '{}'],
    'the text 0' => [['input' => '0'], '{}'],
    'the text null' => [['input' => 'null'], '{}'],
    'the text 5' => [['input' => '5'], '{}'],
    'the text true' => [['input' => 'true'], '{}'],
    'the text of a list' => [['input' => '["a"]'], '{}'],
    'a text that is no JSON' => [['input' => 'a'], '{}'],
    'a text that breaks off' => [['input' => '{"query":"a'], '{}'],
    'a number' => [['input' => 5], '{}'],
    'a list' => [['input' => ['a']], '{}'],
    'null' => [['input' => null], 'null'],
    'no input' => [[], 'no input'],
])->with('server input kinds');

it('refuses a stored server tool input that is the text of an object', function (string $input, string $type): void {
    $got = serverInputSend('text', serverInputStored(serverInputBlocks($type, ['input' => $input])));

    expect($got)->toBe([
        'refused' => 'malformed_tool_call_arguments',
        'message' => 'The input of server tool call web_search is text, not a JSON object. Decode a stored input before it is sent.',
        'runs' => 0,
        'bodies' => [],
    ]);
})->with([
    'one value' => ['{"query":"a"}'],
    'an empty value' => ['{"query":""}'],
    'spaces around it' => [' {"query":"a"} '],
    'a number as its key' => ['{"0":"a"}'],
    'a number that is too large' => ['{"query":1e999}'],
    'a line break inside a value' => ["{\"query\":\"a\nb\"}"],
])->with('server input kinds');

it('refuses it in every kind of request', function (string $way): void {
    $got = serverInputSend($way, serverInputStored(serverInputBlocks('server_tool_use', ['input' => '{"query":"a"}'])));

    expect([$got['refused'], $got['runs'], $got['bodies']])->toBe(['malformed_tool_call_arguments', 0, []]);
})->with('server input ways');

it('sends the same conversation once the input is decoded', function (string $way): void {
    $got = serverInputSend($way, serverInputStored(serverInputBlocks('server_tool_use', ['input' => json_decode('{"query":"a"}', true)])));

    expect([$got['refused'], count($got['bodies']), serverInputSent($got['bodies'][0] ?? '{"messages":[]}')])->toBe([null, 1, '{"query":"a"}']);
})->with('server input ways');

it('looks at a stored input before an approved tool runs', function (mixed $input, ?string $refused, int $runs, string $way): void {
    $blocks = [...serverInputBlocks('server_tool_use', ['input' => $input]), ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'use', 'input' => ['a' => 'x']]];
    $got = serverInputSend($way, [
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('toolu_1', 'use', ['a' => 'x'])], ['content_blocks' => $blocks], [new ToolApprovalRequest('apr_1', 'toolu_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ], [], true);

    expect([$got['refused'], $got['runs'], count($got['bodies'])])->toBe([$refused, $runs, $runs]);
})->with([
    'the text of an object' => ['{"query":"a"}', 'malformed_tool_call_arguments', 0],
    'an object' => [['query' => 'a'], null, 1],
    'an empty text' => ['', null, 1],
])->with('server input ways');

it('looks at the input of a reply before a tool runs', function (mixed $input, ?string $refused, int $runs, int $requests, string $sent, string $way): void {
    $got = serverInputSend($way, [new UserMessage('GO')], [[...serverInputBlocks('server_tool_use', ['input' => $input]), ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'use', 'input' => ['a' => 'x']]]]);

    expect([$got['refused'], $got['runs'], count($got['bodies']), serverInputSent(end($got['bodies']) ?: '{"messages":[]}')])->toBe([$refused, $runs, $requests, $sent]);
})->with([
    'the text of an object' => ['{"query":"a"}', 'malformed_tool_call_arguments', 0, 1, 'no call'],
    'an object' => [['query' => 'a'], null, 1, 2, '{"query":"a"}'],
    'an empty text' => ['', null, 1, 2, '{}'],
    'the text of an empty list' => ['[]', null, 1, 2, '{}'],
])->with('server input ways');

it('looks at the input of a reply without a call for the application', function (mixed $input, ?string $refused, string $way): void {
    $got = serverInputSend($way, [new UserMessage('GO')], [[...serverInputBlocks('server_tool_use', ['input' => $input]), ['type' => 'text', 'text' => '{"ok":"yes"}']]]);

    expect([$got['refused'], count($got['bodies'])])->toBe([$refused, 1]);
})->with([
    'the text of an object' => ['{"query":"a"}', 'malformed_tool_call_arguments'],
    'an object' => [['query' => 'a'], null],
])->with('server input ways');

it('sends a provider tool call that is stored with its input as text', function (string $input, string $sent): void {
    $got = serverInputSend('text', [
        new UserMessage('GO'),
        new AssistantMessage('done', [], ['provider_tool_calls' => [serverInputBlocks('server_tool_use', ['input' => $input])[0]]]),
        new UserMessage('ON'),
    ]);

    expect([$got['refused'], count($got['bodies']), serverInputSent($got['bodies'][0] ?? '{"messages":[]}')])->toBe([null, 1, $sent]);
})->with([
    'the text of an object' => ['{"query":"a"}', '{"query":"a"}'],
    'the text of an empty object' => ['{}', '{}'],
    'an empty text' => ['', '{}'],
]);
