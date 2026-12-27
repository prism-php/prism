<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A stored conversation whose results do not all pair with a call. Where no
// tool runs it is sent in the order it is stored. Where an approved tool would
// run it is refused before the tool runs, and a denial lets it go on. What is
// read is the request, what the tools did, and the code of a refusal.

const AS_STORED_MAY = 'Tool call has no stored result, it may have run';
const AS_STORED_UNREAD = 'Tool call arguments for tool look are not a JSON object';

/** One stored call. Without arguments of its own it is about its name. */
function asStoredCall(string $format, string $id, string $to, string $tool = 'look', string|array|null $arguments = null): ToolCall
{
    return new ToolCall($format === 'responses' ? "fc_{$id}" : $id, $tool, $arguments ?? ['to' => $to], $format === 'responses' ? $id : null);
}

function asStoredResult(string $format, string $id, string $to, string $text, string $tool = 'look', ?array $arguments = null): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($format === 'responses' ? "fc_{$id}" : $id, $tool, $arguments ?? ['to' => $to], $text, $format === 'responses' ? $id : null)]);
}

/** A question about a payment, and what was decided. */
function asStoredAsks(string $format, string $id, string $to, ?bool ...$decided): array
{
    $call = asStoredCall($format, $id, $to, 'pay');

    return [
        new AssistantMessage('', [$call], [], [new ToolApprovalRequest("apr_{$to}", $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        ...array_map(fn (bool $yes): ToolResultMessage => new ToolResultMessage([], [new ToolApprovalResponse("apr_{$to}", $yes)]), array_values($decided)),
    ];
}

/** @return array{code: ?string, message: string, ran: list<string>, bodies: list<string>, order: list<string>, unchanged: bool, stored: list<string>} */
function asStoredSend(string $format, bool $stream, array $messages, string $pay = 'pay'): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = $ran = [];
    $code = null;
    $message = '';
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $stream) {
        $bodies[] = (string) $request->body();

        return Http::response(asStoredReply($format, $stream), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tool = function (string $name) use (&$ran) {
        return Tool::as($name)->for('t')->withStringParameter('to', 't', false)->using(function (string $to = '') use ($name, &$ran): string {
            $ran[] = "{$name} {$to}";

            return "NOW_{$to}";
        });
    };
    $before = serialize($messages);
    $kept = [];

    try {
        $request = Prism::text()->using($format === 'anthropic' || $format === 'gemini' ? $format : 'openai', 'm')->withTools([$tool('look'), $tool($pay)->requiresApproval()])->withMaxSteps(3)->withMessages($messages);
        $kept = $stream ? StreamedMessages::fromEvents(iterator_to_array($request->asStream(), false))->all() : $request->asText()->messages->all();
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
        $message = $e->getMessage();
    }

    return ['code' => $code, 'message' => $message, 'ran' => $ran, 'bodies' => $bodies, 'order' => $bodies === [] ? [] : asStoredOrder($format, $bodies[0]), 'unchanged' => serialize($messages) === $before, 'stored' => array_merge([], ...array_map(fn (object $message): array => $message instanceof ToolResultMessage ? array_map(fn (ToolResult $result): string => "{$result->toolCallId} ".(is_string($result->result) ? $result->result : ''), $message->toolResults) : [], array_values($kept)))];
}

function asStoredReply(string $format, bool $stream): array|string
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $whole = match ($format) {
        'chat' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, $stream ? 'delta' : 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]]], 'usage' => $usage],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'OK']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]],
        default => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => $usage],
    };

    if (! $stream) {
        return $whole;
    }

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", match ($format) {
        'responses' => [['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress']], ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'OK'], ['type' => 'response.completed', 'response' => $whole]],
        'anthropic' => [
            ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'OK']], ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop'],
        ],
        default => [$whole],
    })).($format === 'chat' ? "data: [DONE]\n\n" : '');
}

/** What a request holds, in its order: calls, results and texts. */
function asStoredOrder(string $format, string $body): array
{
    $data = json_decode($body, true);
    $order = [];
    $about = fn (mixed $arguments): string => (string) (((array) (is_string($arguments) ? json_decode($arguments, true) : $arguments))['to'] ?? '-');

    foreach ($data['messages'] ?? $data['input'] ?? $data['contents'] as $message) {
        if ($format === 'responses' && isset($message['type'])) {
            $order[] = match ($message['type']) {
                'function_call' => "call {$message['call_id']} ".$about($message['arguments']),
                'message' => implode('', array_column($message['content'], 'text')),
                default => "result {$message['call_id']} {$message['output']}",
            };

            continue;
        }

        if (($message['role'] ?? '') === 'tool') {
            $order[] = "result {$message['tool_call_id']} {$message['content']}";

            continue;
        }

        foreach ($message['tool_calls'] ?? [] as $call) {
            $order[] = "call {$call['id']} ".$about($call['function']['arguments']);
        }

        foreach ($message['parts'] ?? (is_array($message['content'] ?? null) ? $message['content'] : [['text' => $message['content'] ?? '']]) as $part) {
            $line = match (true) {
                ($part['type'] ?? '') === 'tool_use' => "call {$part['id']} ".$about($part['input'] ?? []),
                ($part['type'] ?? '') === 'tool_result' => "result {$part['tool_use_id']} ".(is_array($part['content']) ? $part['content'][0]['text'] : $part['content']),
                isset($part['functionCall']) => "call {$part['functionCall']['name']} ".$about($part['functionCall']['args'] ?? []),
                isset($part['functionResponse']) => "result {$part['functionResponse']['name']} ".json_decode((string) $part['functionResponse']['response']['content']),
                default => $part['text'],
            };

            if ($line !== '') {
                $order[] = $line;
            }
        }
    }

    return $order;
}

dataset('as stored formats', ['anthropic', 'chat', 'responses']);
dataset('as stored ways', ['whole' => [false], 'streamed' => [true]]);

/*
 * The conversations: their messages, the order they are sent in, and whether a
 * payment nobody decided on is enough to refuse them. On Responses, some are
 * refused whatever waits: there the order is null. A last true marks those in
 * which every result has its place, so that an approved payment runs.
 */
dataset('as stored chats', [
    'two different results' => [fn (string $f): array => [
        [new AssistantMessage('', [asStoredCall($f, 'c1', 'A')]), asStoredResult($f, 'c1', 'A', 'SEEN'), asStoredResult($f, 'c1', 'A', 'OTHER'), new UserMessage('NEXT')],
        ['call c1 A', 'result c1 SEEN', 'result c1 OTHER', 'NEXT'], false,
    ]],
    'a result of no call' => [fn (string $f): array => [
        [asStoredResult($f, 'c9', 'Z', 'LOST'), new UserMessage('NEXT')],
        ['result c9 LOST', 'NEXT'], false, true,
    ]],
    'the id again, the first call without a result' => [fn (string $f): array => [
        [new AssistantMessage('', [asStoredCall($f, 'c1', 'A')]), new UserMessage('WAIT'), new AssistantMessage('', [asStoredCall($f, 'c1', 'B')]), asStoredResult($f, 'c1', 'B', 'SEEN_B'), new UserMessage('NEXT')],
        ['call c1 A', 'WAIT', 'call c1 B', 'result c1 SEEN_B', 'NEXT'], $f === 'responses',
    ]],
    'the id again, the result fits only the first call' => [fn (string $f): array => [
        [new AssistantMessage('', [asStoredCall($f, 'c1', 'A')]), new UserMessage('WAIT'), new AssistantMessage('', [asStoredCall($f, 'c1', 'B')]), asStoredResult($f, 'c1', 'A', 'SEEN_A'), new UserMessage('NEXT')],
        $f === 'responses' ? null : ['call c1 A', 'WAIT', 'call c1 B', 'result c1 SEEN_A', 'NEXT'], $f === 'responses',
    ]],
    'the id again, the result not directly after its call' => [fn (string $f): array => [
        [new AssistantMessage('', [asStoredCall($f, 'c1', 'A')]), new UserMessage('WAIT'), new AssistantMessage('', [asStoredCall($f, 'c1', 'B')]), new UserMessage('AND'), asStoredResult($f, 'c1', 'B', 'SEEN_B'), new UserMessage('NEXT')],
        $f === 'responses' ? null : ['call c1 A', 'WAIT', 'call c1 B', 'AND', 'result c1 SEEN_B', 'NEXT'], $f === 'responses',
    ]],
    'arguments nobody could read, then none' => [fn (string $f): array => [
        [new AssistantMessage('', [asStoredCall($f, 'c1', '', arguments: '{"to":"A')]), asStoredResult($f, 'c1', '', AS_STORED_UNREAD, arguments: []), new UserMessage('WAIT'), new AssistantMessage('', [asStoredCall($f, 'c1', '', arguments: [])]), asStoredResult($f, 'c1', '', 'SEEN', arguments: []), new UserMessage('NEXT')],
        ['call c1 -', 'result c1 '.AS_STORED_UNREAD, 'WAIT', 'call c1 -', 'result c1 SEEN', 'NEXT'], false, true,
    ]],
    'two results of one tool in the other order, and one of no call' => [fn (string $f): array => [
        [new AssistantMessage('', [asStoredCall($f, 'c1', 'A'), asStoredCall($f, 'c2', 'B')]), asStoredResult($f, 'c2', 'B', 'SEEN_B'), asStoredResult($f, 'c1', 'A', 'SEEN_A'), asStoredResult($f, 'c9', 'Z', 'LOST'), new UserMessage('NEXT')],
        ['call c1 A', 'call c2 B', 'result c2 SEEN_B', 'result c1 SEEN_A', 'result c9 LOST', 'NEXT'], false,
    ]],
]);

it('sends the conversation in the order it is stored when no tool runs', function (string $format, bool $stream, Closure $chat): void {
    [$messages, $order] = $chat($format);
    $sent = asStoredSend($format, $stream, [new UserMessage('GO'), ...$messages]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies']), $sent['unchanged']])->toBe($order === null ? ['duplicate_tool_call_id', [], 0, true] : [null, [], 1, true])
        ->and($sent['order'])->toBe($order === null ? [] : ['GO', ...$order]);
})->with('as stored formats')->with('as stored ways')->with('as stored chats');

it('refuses it when an approved tool would run, unless every result has its place, and goes on after a denial', function (string $format, bool $stream, Closure $chat): void {
    [$messages, $order, , $runs] = [...$chat($format), false];
    $start = [new UserMessage('GO'), ...$messages];
    $yes = [...$start, ...asStoredAsks($format, 'c7', 'Bob', true)];
    // Sent again as it is, or with the result of the first run stored.
    $first = asStoredSend($format, $stream, $yes);
    $again = asStoredSend($format, $stream, $runs ? [...$yes, asStoredResult($format, 'c7', 'Bob', 'NOW_Bob', 'pay')] : $yes);

    if ($runs) {
        foreach ([[$first, ['pay Bob']], [$again, []]] as [$sent, $ran]) {
            expect([$sent['code'], $sent['ran'], count($sent['bodies']), $sent['unchanged']])->toBe([null, $ran, 1, true])
                ->and($sent['order'])->toBe(['GO', ...$order, 'call c7 Bob', 'result c7 NOW_Bob']);
        }
    }

    foreach ($runs ? [] : [$first, $again] as $sent) {
        expect($sent['code'])->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result'])
            ->and([$sent['ran'], $sent['bodies'], $sent['unchanged']])->toBe([[], [], true])
            // The way out is named where it is one.
            ->and(str_contains($sent['message'], 'The approved call'.($format === 'responses' ? ' [fc_c7]' : ' [c7]').' to pay was not run. To go on without it, store a denial for it'))->toBe($order !== null);
    }

    $no = asStoredSend($format, $stream, [...$yes, new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', false)])]);

    expect([$no['code'], $no['ran'], count($no['bodies'])])->toBe($order === null ? ['duplicate_tool_call_id', [], 0] : [null, [], 1])
        ->and($no['order'])->toBe($order === null ? [] : ['GO', ...$order, 'call c7 Bob', 'result c7 '.AS_STORED_MAY]);
})->with('as stored formats')->with('as stored ways')->with('as stored chats');

it('sends both results of a call when an assistant message stands between them, and the approved tool runs', function (bool $stream): void {
    $messages = [
        new UserMessage('GO'), new AssistantMessage('', [asStoredCall('responses', 'c1', 'A')]), asStoredResult('responses', 'c1', 'A', 'SEEN'),
        new AssistantMessage('WAIT'), asStoredResult('responses', 'c1', 'A', 'OTHER'), new UserMessage('NEXT'),
    ];
    $sent = asStoredSend('responses', $stream, [...$messages, ...asStoredAsks('responses', 'c7', 'Bob', true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies']), $sent['unchanged']])->toBe([null, ['pay Bob'], 1, true])
        ->and($sent['order'])->toEqualCanonicalizing(['GO', 'call c1 A', 'result c1 SEEN', 'WAIT', 'result c1 OTHER', 'NEXT', 'call c7 Bob', 'result c7 NOW_Bob']);
})->with('as stored ways');

it('refuses it as well when the approved call stands before the results that do not match', function (string $format, bool $stream, bool $approved): void {
    $messages = [new UserMessage('GO'), ...asStoredAsks($format, 'c7', 'Bob', ...($approved ? [true] : [])), asStoredResult($format, 'c9', 'Z', 'LOST'), new UserMessage('LAST')];
    $sent = asStoredSend($format, $stream, $messages);

    // Without a yes nothing can run, so the conversation goes out.
    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe($approved ? ['unresolved_tool_result', [], 0] : [null, [], 1]);
})->with('as stored formats')->with('as stored ways')->with(['approved' => [true], 'waiting' => [false]]);

it('names the approved call in the refusal by plain characters only', function (string $format, string $id, string $tool, string $named): void {
    $call = new ToolCall($format === 'responses' ? "fc{$id}" : $id, $tool, ['to' => 'Bob'], $format === 'responses' ? $id : null);
    $sent = asStoredSend($format, false, [
        new UserMessage('GO'), new AssistantMessage('', [asStoredCall($format, 'c1', 'A')]), asStoredResult($format, 'c1', 'A', 'SEEN'), asStoredResult($format, 'c9', 'Z', 'LOST'), new UserMessage('NEXT'),
        new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_7', $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]), new ToolResultMessage([], [new ToolApprovalResponse('apr_7', true)]),
    ], $tool);

    expect([$sent['code'], $sent['ran'], $sent['bodies']])->toBe(['unresolved_tool_result', [], []])
        ->and($sent['message'])->toEndWith("so the request could not be sent. {$named} was not run. To go on without it, store a denial for it and send the conversation again.");
})->with(['anthropic', 'chat'])->with([
    'plain' => ['c7', 'pay', 'The approved call [c7] to pay'],
    'an odd id' => ["c7\n<b>", 'pay', 'The approved call to pay'],
    'an odd name' => ['c7', "pay\n<b>now", 'The approved call [c7]'],
    'both odd' => ["c7\n<b>", "pay\n<b>now", 'The approved call'],
    'a long id' => [str_repeat('c', 65), 'pay', 'The approved call to pay'],
]);

it('runs the approved tool once the conversation pairs', function (string $format, bool $stream): void {
    $messages = [new UserMessage('GO'), new AssistantMessage('', [asStoredCall($format, 'c1', 'A')]), asStoredResult($format, 'c1', 'A', 'SEEN'), new UserMessage('NEXT'), ...asStoredAsks($format, 'c7', 'Bob', true)];
    $sent = asStoredSend($format, $stream, $messages);

    expect([$sent['code'], $sent['ran'], $sent['order']])->toBe([null, ['pay Bob'], ['GO', 'call c1 A', 'result c1 SEEN', 'NEXT', 'call c7 Bob', 'result c7 NOW_Bob']]);
})->with('as stored formats')->with('as stored ways');

it('keeps to its limits while a payment waits for a decision', function (string $format, bool $stream, Closure $chat): void {
    [$messages, $order, $refused] = $chat($format);
    $sent = asStoredSend($format, $stream, [new UserMessage('GO'), ...$messages, ...asStoredAsks($format, 'c7', 'Bob'), new UserMessage('LAST')]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe($refused || $order === null ? ['duplicate_tool_call_id', [], 0] : [null, [], 1]);
})->with('as stored formats')->with('as stored ways')->with('as stored chats');

/*
 * A result that comes after Prism wrote that the call may have run.
 */
it('reads the one result a call has instead of the text that it may have run', function (string $format, bool $stream, array $decided, Closure $after, array $order): void {
    $asks = asStoredAsks($format, 'c1', 'A', ...$decided);
    $may = asStoredResult($format, 'c1', 'A', AS_STORED_MAY, 'pay');
    $sent = asStoredSend($format, $stream, [new UserMessage('GO'), ...$asks, $may, new AssistantMessage('FINE'), new UserMessage('WAIT'), ...$after($format), new UserMessage('LAST')]);
    $named = array_map(fn (string $line): string => $format === 'gemini' ? strtr($line, ['call c1' => 'call pay', 'result c1' => 'result pay']) : $line, $order);

    expect([$sent['code'], $sent['ran'], count($sent['bodies']), $sent['unchanged']])->toBe([null, [], 1, true])
        ->and($sent['order'])->toBe(['GO', ...$named, 'LAST']);
})->with(['anthropic', 'chat', 'responses', 'gemini'])->with('as stored ways')->with([
    'a yes, one result' => [[true], fn (string $f): array => [asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay')], ['call c1 A', 'result c1 PAID_A', 'FINE', 'WAIT']],
    'nobody decided, one result' => [[], fn (string $f): array => [asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay')], ['call c1 A', 'result c1 PAID_A', 'FINE', 'WAIT']],
    'a yes, the same result twice' => [[true], fn (string $f): array => [asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay'), asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay')], ['call c1 A', 'result c1 PAID_A', 'FINE', 'WAIT']],
    'a yes, two different results' => [[true], fn (string $f): array => [asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay'), asStoredResult($f, 'c1', 'A', 'PAID_X', 'pay')], ['call c1 A', 'result c1 '.AS_STORED_MAY, 'FINE', 'WAIT', 'result c1 PAID_A', 'result c1 PAID_X']],
    'a no, one result' => [[false], fn (string $f): array => [asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay')], ['call c1 A', 'result c1 '.AS_STORED_MAY, 'FINE', 'WAIT', 'result c1 PAID_A']],
    'a yes, then a no, one result' => [[true, false], fn (string $f): array => [asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay')], ['call c1 A', 'result c1 PAID_A', 'FINE', 'WAIT']],
]);

it('keeps the text when the result names another tool or could be for two calls', function (string $format, bool $stream, Closure $chat, array $order): void {
    $sent = asStoredSend($format, $stream, [new UserMessage('GO'), ...$chat($format), new UserMessage('LAST')]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['order'])->toBe(['GO', ...$order, 'LAST']);
})->with('as stored formats')->with('as stored ways')->with([
    'another tool' => [
        fn (string $f): array => [...asStoredAsks($f, 'c1', 'A', true), asStoredResult($f, 'c1', 'A', AS_STORED_MAY, 'pay'), new UserMessage('WAIT'), asStoredResult($f, 'c1', 'A', 'SEEN', 'look')],
        ['call c1 A', 'result c1 '.AS_STORED_MAY, 'WAIT', 'result c1 SEEN'],
    ],
    'two calls with the id and the same arguments' => [
        fn (string $f): array => [
            new AssistantMessage('', [asStoredCall($f, 'c1', 'A', 'pay'), asStoredCall($f, 'c1', 'A', 'pay')]),
            asStoredResult($f, 'c1', 'A', AS_STORED_MAY, 'pay'), asStoredResult($f, 'c1', 'A', AS_STORED_MAY, 'pay'), new UserMessage('WAIT'), asStoredResult($f, 'c1', 'A', 'PAID_A', 'pay'),
        ],
        ['call c1 A', 'call c1 A', 'result c1 '.AS_STORED_MAY, 'result c1 '.AS_STORED_MAY, 'WAIT', 'result c1 PAID_A'],
    ],
]);

it('sends the result of a call beside it when the result stands after a later step', function (string $format, bool $stream): void {
    $sent = asStoredSend($format, $stream, [
        new UserMessage('GO'), ...asStoredAsks($format, 'c1', 'A'), new UserMessage('WAIT'),
        new AssistantMessage('', [asStoredCall($format, 'c2', 'B')]), asStoredResult($format, 'c2', 'B', 'SEEN_B'), asStoredResult($format, 'c1', 'A', 'PAID_A', 'pay'), new UserMessage('LAST'),
    ]);

    expect([$sent['code'], $sent['ran'], $sent['order']])->toBe([null, [], ['GO', 'call c1 A', 'result c1 PAID_A', 'WAIT', 'call c2 B', 'result c2 SEEN_B', 'LAST']]);
})->with('as stored formats')->with('as stored ways');

it('stores a text for a call that a later step replaced only when no result for it stands after that step', function (string $format, bool $stream, bool $late): void {
    // Nobody decided about this call, so it runs in neither case.
    $sent = asStoredSend($format, $stream, [
        new UserMessage('GO'), ...asStoredAsks($format, 'c1', 'A'), new UserMessage('WAIT'),
        new AssistantMessage('', [asStoredCall($format, 'c2', 'B')]), asStoredResult($format, 'c2', 'B', 'SEEN_B'),
        ...($late ? [asStoredResult($format, 'c1', 'A', 'PAID_A', 'pay')] : []), new UserMessage('LAST'),
    ]);
    $id = $format === 'responses' ? 'fc_c1' : 'c1';
    $texts = array_map(fn (string $text): bool => in_array("{$id} {$text}", $sent['stored'], true), [AS_STORED_MAY, 'Tool call was not run because a later step replaced it']);

    expect([$sent['code'], $sent['ran'], count($sent['bodies']), $texts])->toBe([null, [], 1, [false, ! $late]])
        ->and($sent['order'])->toBe(['GO', 'call c1 A', $late ? 'result c1 PAID_A' : 'result c1 Tool call was not run because a later step replaced it', 'WAIT', 'call c2 B', 'result c2 SEEN_B', 'LAST']);
})->with('as stored formats')->with('as stored ways')->with(['a late result' => [true], 'none' => [false]]);

it('runs a call of the newest step when it is approved', function (string $format, bool $stream): void {
    // The control for the rows above: the same call, now with a yes.
    $sent = asStoredSend($format, $stream, [new UserMessage('GO'), ...asStoredAsks($format, 'c1', 'A', true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, ['pay A'], 1]);
})->with('as stored formats')->with('as stored ways');

it('sends a late result after a yes, a reply and a no', function (string $format, bool $stream): void {
    [$turn, $yes] = asStoredAsks($format, 'c1', 'A', true);
    $sent = asStoredSend($format, $stream, [
        new UserMessage('GO'), $turn, $yes, new AssistantMessage('FINE'), new UserMessage('WAIT'), new ToolResultMessage([], [new ToolApprovalResponse('apr_A', false)]), asStoredResult($format, 'c1', 'A', 'PAID_A', 'pay'), new UserMessage('LAST'),
    ]);
    $id = $format === 'gemini' ? 'pay' : 'c1';

    expect([$sent['code'], $sent['ran'], $sent['order']])->toBe([null, [], ['GO', "call {$id} A", "result {$id} PAID_A", 'FINE', 'WAIT', 'LAST']]);
})->with(['anthropic', 'chat', 'responses', 'gemini'])->with('as stored ways');
