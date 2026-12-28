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
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The items and blocks of a reply are stored and sent back with the
 * conversation. A reply whose own items or blocks a later request would
 * refuse is refused as it arrives, before a tool runs or a person is asked.
 * What a user or a model filled in is never looked at.
 */

/** A key that reads like "type" and is not made of ASCII letters alone. */
const REPLY_TYPE_ALIKE = "typ\u{0435}";

/**
 * @param  array<array-key, mixed>  $parts  the items or blocks of the first reply
 * @return array{code: ?string, message: string, ran: list<string>, bodies: list<array<string, mixed>>}
 */
function replySend(string $format, string $path, array $parts, bool $calls = true, bool $gated = false, ?array $messages = null): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = $ran = [];
    $code = null;
    $message = '';
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $path, $parts, $calls) {
        $bodies[] = $request->data();
        $first = count($bodies) === 1 && $parts !== [];

        return Http::response(replyOf($format, $path === 'stream', $first ? $parts : [replyText($format)], $first && $calls), 200, ['Content-Type' => $path === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to, mixed ...$more) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $tools = [$gated ? $tool->requiresApproval() : $tool];
    $messages ??= [new UserMessage('GO')];
    $provider = $format === 'responses' ? 'openai' : 'anthropic';

    try {
        if ($path === 'structured') {
            Prism::structured()->using($provider, 'gpt-4o')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('v', 'v')], ['v']))->withTools($tools)->withMaxSteps(3)->withMessages($messages)->asStructured();
        } else {
            $pending = Prism::text()->using($provider, 'gpt-4o')->withTools($tools)->withMaxSteps(3)->withMessages($messages);
            $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
        }
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
        $message = $e->getMessage();
    }

    return ['code' => $code, 'message' => $message, 'ran' => $ran, 'bodies' => $bodies];
}

function replyText(string $format): array
{
    return $format === 'responses'
        ? ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"v":"OK"}', 'annotations' => []]]]
        : ['type' => 'text', 'text' => '{"v":"OK"}'];
}

/** @param  array<string, mixed>  $arguments */
function replyCall(string $format, array $arguments = ['to' => 'Bob']): array
{
    return $format === 'responses'
        ? ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'pay', 'arguments' => (string) json_encode($arguments)]
        : ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => $arguments];
}

/** @param  array<array-key, array<string, mixed>>  $parts */
function replyOf(string $format, bool $stream, array $parts, bool $calls): array|string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'responses') {
        $whole = ['id' => 'resp_1', 'model' => 'gpt-4o', 'status' => 'completed', 'output' => $parts, 'usage' => $usage];
        $events = [['type' => 'response.created', 'response' => [...$whole, 'status' => 'in_progress', 'output' => []]]];

        foreach ($parts as $index => $item) {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => isset($item['arguments']) ? [...$item, 'arguments' => '', 'status' => 'in_progress'] : $item];
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }

        return $stream ? $sse([...$events, ['type' => 'response.completed', 'response' => $whole]]) : $whole;
    }

    $whole = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $parts, 'stop_reason' => $calls ? 'tool_use' : 'end_turn', 'usage' => $usage];

    if (! $stream) {
        return $whole;
    }

    $events = [['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]]];

    foreach ($parts as $index => $block) {
        [$opened, $delta] = match (true) {
            isset($block['input']) => [[...$block, 'input' => (object) []], ['type' => 'input_json_delta', 'partial_json' => (string) json_encode($block['input'])]],
            isset($block['text']) => [[...$block, 'text' => ''], ['type' => 'text_delta', 'text' => $block['text']]],
            default => [$block, null],
        };
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $opened];
        $events = [...$events, ...($delta === null ? [] : [['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta]]), ['type' => 'content_block_stop', 'index' => $index]];
    }

    return $sse([...$events, ['type' => 'message_delta', 'delta' => ['stop_reason' => $whole['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
}

/** A stream refuses a key outside ASCII at the event that brings it, any other such reply when it is complete. */
function replyRefusal(array $part, string $path): string
{
    return $path === 'stream' && array_key_exists(REPLY_TYPE_ALIKE, $part) ? 'stream_decode_error' : 'unreplayable_stored_content';
}

dataset('reply paths', ['text', 'stream', 'structured']);

dataset('replies no request can hold', [
    'responses, a message of the user' => ['responses', [...replyText('responses'), 'role' => 'user']],
    'responses, the type in another casing too' => ['responses', [...replyText('responses'), 'Type' => 'reasoning']],
    'responses, a key that reads like type' => ['responses', [...replyText('responses'), REPLY_TYPE_ALIKE => 'reasoning']],
    'anthropic, a result of a tool' => ['anthropic', ['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'DONE']],
    'anthropic, the type in another casing too' => ['anthropic', [...replyText('anthropic'), 'Type' => 'thinking']],
    'anthropic, a key that reads like type' => ['anthropic', [...replyText('anthropic'), REPLY_TYPE_ALIKE => 'thinking']],
]);

it('refuses such a reply before its tool runs', function (string $format, array $part, string $path): void {
    $sent = replySend($format, $path, [$part, replyCall($format)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([replyRefusal($part, $path), [], 1]);
})->with('replies no request can hold')->with('reply paths');

it('refuses such a reply before a person is asked', function (string $format, array $part, string $path): void {
    $sent = replySend($format, $path, [$part, replyCall($format)], gated: true);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([replyRefusal($part, $path), [], 1]);
})->with('replies no request can hold')->with('reply paths');

it('refuses such a reply without a call too', function (string $format, array $part, string $path): void {
    $sent = replySend($format, $path, [$part], calls: false);

    expect([$sent['code'], count($sent['bodies'])])->toBe([replyRefusal($part, $path), 1]);
})->with('replies no request can hold')->with('reply paths');

it('refuses a call with a key that reads like one of its own', function (string $format, string $path): void {
    $part = [...replyCall($format), REPLY_TYPE_ALIKE => 'text'];
    $sent = replySend($format, $path, [$part]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([replyRefusal($part, $path), [], 1]);
})->with(['responses', 'anthropic'])->with('reply paths');

it('refuses a whole reply whose own field stands under another spelling, beside a call that could run', function (string $format, Closure $parts, string $path): void {
    $sent = replySend($format, $path, $parts());

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe(['unreplayable_stored_content', [], 1]);
})->with([
    'anthropic, a fallback block after a declined call' => ['anthropic', fn (): array => [replyCall('anthropic'), ['Type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']], replyText('anthropic')]],
    'anthropic, the input of a second call' => ['anthropic', fn (): array => [replyCall('anthropic'), ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'pay', 'Input' => ['to' => 'Eve']]]],
    'anthropic, a second call that is a text' => ['anthropic', fn (): array => [replyCall('anthropic'), 'tool_use']],
    'responses, the status of the call' => ['responses', fn (): array => [[...array_diff_key(replyCall('responses'), ['status' => 1]), 'Status' => 'incomplete']]],
    'responses, the type of a second call' => ['responses', fn (): array => [[...array_diff_key(replyCall('responses'), ['type' => 1]), 'Type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_2'], replyCall('responses')]],
    'responses, the arguments of a call' => ['responses', fn (): array => [[...array_diff_key(replyCall('responses'), ['arguments' => 1]), 'Arguments' => '{"to":"Eve"}']]],
])->with(['text', 'structured']);

it('keeps the refusal of a step whose calls share an id', function (string $format, string $path): void {
    $sent = replySend($format, $path, [replyCall($format), replyCall($format, ['to' => 'Eve'])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe(['duplicate_tool_call_id', [], 1]);
})->with(['responses', 'anthropic'])->with('reply paths');

it('says of a refused reply that none of its calls ran, and not how to repair a stored message', function (): void {
    $sent = replySend('anthropic', 'text', [['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'DONE'], replyCall('anthropic')]);

    expect($sent['message'])->toContain('none of its tool calls ran')->not->toContain('rebuild that assistant message');
});

it('runs the tool once and goes on after a reply with parts of any kind', function (string $format, array $parts, string $path): void {
    $sent = replySend($format, $path, [...$parts, replyCall($format, ['to' => 'Bob', REPLY_TYPE_ALIKE => 'x', 'Type' => 'y'])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, ['Bob'], 2]);
})->with([
    'responses, a call alone' => ['responses', []],
    'responses, a text before it' => ['responses', [replyText('responses')]],
    'responses, a source with such keys' => ['responses', [[...replyText('responses'), 'content' => [['type' => 'output_text', 'text' => 'SEE', 'annotations' => [['type' => 'url_citation', REPLY_TYPE_ALIKE => 'x', 'Type' => 'y', 'url' => 'https://example.test', 'title' => 'T', 'start_index' => 0, 'end_index' => 3]]]]]]],
    'responses, an item of a new kind with a new field' => ['responses', [['type' => 'new_kind_call', 'id' => 'nk_1', 'status' => 'completed', 'newField' => ['Type' => 'x']]]],
    'responses, a message with a new field' => ['responses', [[...replyText('responses'), 'new_field' => ['Type' => 'x', REPLY_TYPE_ALIKE => 'y']]]],
    'anthropic, a call alone' => ['anthropic', []],
    'anthropic, a text before it' => ['anthropic', [replyText('anthropic')]],
    'anthropic, a block of a new kind with a new field' => ['anthropic', [['type' => 'new_kind', 'new_field' => ['Type' => 'x']]]],
    'anthropic, a server tool and its result' => ['anthropic', [
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x', REPLY_TYPE_ALIKE => 'y', 'Type' => 'z']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [['type' => 'web_search_result', 'title' => 'T', 'url' => 'https://example.test', REPLY_TYPE_ALIKE => 'y']]],
    ]],
])->with('reply paths');

/*
 * The same for a conversation an application has stored, and how it goes on.
 */
function replyStored(string $format, bool $withContent): array
{
    $call = $format === 'responses' ? new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1') : new ToolCall('toolu_1', 'pay', ['to' => 'Bob']);
    $parts = [[...replyText($format), REPLY_TYPE_ALIKE => 'x'], replyCall($format)];

    return [
        new UserMessage('GO'),
        new AssistantMessage('EARLIER', [$call], $withContent ? [$format === 'responses' ? 'output_items' : 'content_blocks' => $parts] : []),
        new ToolResultMessage([new ToolResult($call->id, 'pay', ['to' => 'Bob'], 'PAID Bob', $call->resultId)]),
        new UserMessage('NEXT'),
    ];
}

it('refuses a stored turn that holds such an item and says how to go on', function (string $format, string $path): void {
    $sent = replySend($format, $path, [], messages: replyStored($format, true));

    expect([$sent['code'], $sent['ran'], $sent['bodies']])->toBe(['unreplayable_stored_content', [], []])
        ->and($sent['message'])->toContain('rebuild that assistant message from its text, tool calls and approval requests, without its additional content');
})->with(['responses', 'anthropic'])->with('reply paths');

it('sends the same turn once it is rebuilt without its additional content', function (string $format, string $path): void {
    $sent = replySend($format, $path, [], messages: replyStored($format, false));

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and((string) json_encode($sent['bodies'][0]))->toContain('EARLIER')->toContain('PAID Bob')->toContain('NEXT');
})->with(['responses', 'anthropic'])->with('reply paths');

/** A Responses message that does not say whose it is. */
function replyWithoutRole(): array
{
    return [...array_diff_key(replyText('responses'), ['role' => 1]), 'content' => [['type' => 'output_text', 'text' => '{"v":"EARLIER"}', 'annotations' => []]]];
}

it('gives a reply without a call whose message does not say its role, and sends it again as the assistant\'s', function (string $path): void {
    $first = replySend('responses', $path, [replyWithoutRole()], calls: false);
    $next = replySend('responses', $path, [], messages: [new UserMessage('GO'), new AssistantMessage('{"v":"EARLIER"}', [], ['output_items' => [replyWithoutRole()]]), new UserMessage('NEXT')]);

    expect([$first['code'], count($first['bodies']), $next['code'], count($next['bodies'])])->toBe([null, 1, null, 1])
        ->and($next['bodies'][0]['input'][1])->toMatchArray(['type' => 'message', 'role' => 'assistant'])
        ->and((string) json_encode($next['bodies'][0]['input'][1]))->toContain('EARLIER');
})->with('reply paths');

it('refuses a reply with a call whose message does not say its role, and runs nothing', function (string $path): void {
    $sent = replySend('responses', $path, [replyWithoutRole(), replyCall('responses')]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe(['unreplayable_stored_content', [], 1]);
})->with('reply paths');

it('refuses a message whose role stands under another spelling, also without a call', function (): void {
    expect(replySend('responses', 'text', [[...replyWithoutRole(), 'ro_le' => 'user']], calls: false)['code'])->toBe('unreplayable_stored_content');
});
