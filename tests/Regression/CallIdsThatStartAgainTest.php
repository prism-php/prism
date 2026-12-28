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

// Some servers number the calls of every reply from the start: call_0, call_1.
// The same id then names a new call once the one before it has its result.
// Each row plays a conversation with such a server and stores what Prism hands
// back; what is read is what the tool did and what each request holds.

const RESTART_UNDECIDED = 'No approval response provided';

/** @return array<string, mixed> */
function restartItem(string $name, int $id): array
{
    return ['type' => 'function_call', 'id' => "fc_{$id}", 'call_id' => "call_{$id}", 'status' => 'completed', 'name' => 'pay', 'arguments' => (string) json_encode(['to' => $name])];
}

/**
 * @param  list<string>  $to  the calls of the reply; none: a text
 * @param  int  $from  the number of the first id
 */
function restartReply(string $format, bool $stream, array $to, int $from): string
{
    $at = array_keys($to);
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'responses') {
        $items = $to === []
            ? [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]]]
            : array_map(fn (int $i, string $name): array => restartItem($name, $from + $i), $at, $to);
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $items, 'usage' => $usage];
        $events = $to === [] ? [['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE']] : [];

        foreach ($to === [] ? [] : $items as $i => $item) {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $i, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']];
            $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $i, 'item_id' => $item['id'], 'arguments' => $item['arguments']];
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $i, 'item' => $item];
        }

        return $stream
            ? $sse([['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]], ...$events, ['type' => 'response.completed', 'response' => $response]])
            : (string) json_encode($response);
    }

    if ($format === 'anthropic') {
        $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage];
        $stop = $to === [] ? 'end_turn' : 'tool_use';

        if (! $stream) {
            return (string) json_encode([...$message, 'stop_reason' => $stop, 'content' => $to === [] ? [['type' => 'text', 'text' => 'DONE']] : array_map(fn (int $i, string $name): array => ['type' => 'tool_use', 'id' => 'call_'.($from + $i), 'name' => 'pay', 'input' => ['to' => $name]], $at, $to)]);
        }

        $blocks = [];

        foreach ($to === [] ? [null] : $to as $i => $name) {
            $blocks[] = ['type' => 'content_block_start', 'index' => $i, 'content_block' => $name === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => 'call_'.($from + $i), 'name' => 'pay', 'input' => (object) []]];
            $blocks[] = ['type' => 'content_block_delta', 'index' => $i, 'delta' => $name === null ? ['type' => 'text_delta', 'text' => 'DONE'] : ['type' => 'input_json_delta', 'partial_json' => json_encode(['to' => $name])]];
            $blocks[] = ['type' => 'content_block_stop', 'index' => $i];
        }

        return $sse([['type' => 'message_start', 'message' => $message], ...$blocks, ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
    }

    $calls = array_map(fn (int $i, string $name): array => [...($stream ? ['index' => $i] : []), 'id' => 'call_'.($from + $i), 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => json_encode(['to' => $name])]], $at, $to);
    $said = ['role' => 'assistant', ...($to === [] ? ['content' => 'DONE'] : ['content' => null, 'tool_calls' => $calls])];
    $finish = $to === [] ? 'stop' : 'tool_calls';
    $chunk = fn (array $choice): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];

    return $stream
        ? $sse([$chunk(['delta' => $said, 'finish_reason' => null]), $chunk(['delta' => (object) [], 'finish_reason' => $finish])])."data: [DONE]\n\n"
        : (string) json_encode($chunk(['message' => $said, 'finish_reason' => $finish]));
}

/**
 * Every call of a request with the text under it. Calls that stand together
 * are one step, and a result answers the call with its id in the step before
 * it. "apart": something else stands between the two.
 *
 * @return list<array{string, ?string, string}>
 */
function restartRead(string $body): array
{
    $body = json_decode($body, true);
    $items = [];

    foreach ($body['messages'] ?? $body['input'] as $message) {
        $type = $message['type'] ?? null;

        if ($type === 'function_call') {
            $items[] = ['call', $message['call_id'], json_decode((string) $message['arguments'], true)['to']];
        } elseif ($type === 'function_call_output') {
            $items[] = ['result', $message['call_id'], $message['output']];
        } elseif (($message['role'] ?? null) === 'tool') {
            $items[] = ['result', $message['tool_call_id'], $message['content']];
        } else {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                $items[] = match ($part['type'] ?? null) {
                    'tool_use' => ['call', $part['id'], $part['input']['to']],
                    'tool_result' => ['result', $part['tool_use_id'], $part['content']],
                    default => ['said', '', ''],
                };
            }

            if (is_string($message['content'] ?? null) && $message['content'] !== '') {
                $items[] = ['said', '', ''];
            }

            foreach ($message['tool_calls'] ?? [] as $call) {
                $items[] = ['call', $call['id'], json_decode((string) $call['function']['arguments'], true)['to']];
            }
        }
    }

    $read = $open = [];
    $before = null;
    $apart = false;

    foreach ($items as [$kind, $id, $value]) {
        if ($kind === 'call') {
            $open = $before === 'call' ? $open : [];
            $apart = false;
            $open[$id] = count($read);
            $read[] = [$value, null, ''];
        } elseif ($kind === 'said') {
            $apart = true;
        } elseif (isset($open[$id])) {
            $read[$open[$id]] = [$read[$open[$id]][0], $value, $apart ? 'apart' : 'beside'];
            unset($open[$id]);
        } else {
            $read[] = ['no call', $value, ''];
        }

        $before = $kind;
    }

    return $read;
}

/**
 * @param  list<object>  $messages
 * @param  list<list<string>>  $replies  one per request
 * @return array{stored: list<object>, code: ?string, ran: list<string>, read: list<list<array{string, ?string, string}>>}
 */
function restartSend(string $format, bool $stream, array $messages, array $replies): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = $ran = $stored = [];
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $replies, $format, $stream) {
        $bodies[] = $request->body();

        return Http::response(restartReply($format, $stream, $replies[count($bodies) - 1] ?? [], 0), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    // A payment to a name with B needs a yes.
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval(fn (array $arguments): bool => str_starts_with((string) ($arguments['to'] ?? ''), 'B'));

    try {
        $request = Prism::text()->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$tool])->withMaxSteps(6)->withMessages($messages);
        $stored = $stream
            ? [...$messages, ...StreamedMessages::fromEvents(iterator_to_array($request->asStream(), false))->all()]
            : $request->asText()->messages->all();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['stored' => array_values($stored), 'code' => $code, 'ran' => $ran, 'read' => array_map(restartRead(...), $bodies)];
}

/**
 * Plays the sends in order. "yes" and "no" decide the newest question, "first
 * yes" the first one; anything else is said by the user.
 *
 * @param  list<array{0: string, 1?: list<list<string>>}>  $sends  what is said, and the calls of each reply
 * @return array{code: ?string, ran: list<string>, last: list<array{string, ?string, string}>}
 */
function restartPlay(string $format, bool $stream, array $sends): array
{
    $chat = $ran = $last = [];

    foreach ($sends as $send) {
        $asked = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? array_values($message->toolApprovalRequests) : [], $chat));
        $chat[] = match ($send[0]) {
            'yes', 'no' => new ToolResultMessage([], [new ToolApprovalResponse($asked[count($asked) - 1]->approvalId, $send[0] === 'yes')]),
            'first yes' => new ToolResultMessage([], [new ToolApprovalResponse($asked[0]->approvalId, true)]),
            default => new UserMessage($send[0]),
        };
        $sent = restartSend($format, $stream, $chat, $send[1] ?? []);
        $ran = [...$ran, ...$sent['ran']];
        $last = $sent['read'] === [] ? [] : $sent['read'][count($sent['read']) - 1];

        if ($sent['code'] !== null) {
            return ['code' => $sent['code'], 'ran' => $ran, 'last' => $last];
        }

        $chat = $sent['stored'];
    }

    return ['code' => null, 'ran' => $ran, 'last' => $last];
}

/** A stored call under the first id: a question for the payment, or a call of a tool that needs no yes. */
function restartCall(string $format, string $to, ?string $asks = null): AssistantMessage
{
    $name = $asks === null ? 'look' : 'pay';
    $call = $format === 'responses' ? new ToolCall('fc_0', $name, ['to' => $to], 'call_0') : new ToolCall('call_0', $name, ['to' => $to]);

    return new AssistantMessage('', [$call], [], $asks === null ? [] : [new ToolApprovalRequest($asks, $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
}

function restartResult(string $format, string $to, string $text): ToolResultMessage
{
    return new ToolResultMessage([$format === 'responses' ? new ToolResult('fc_0', 'look', ['to' => $to], $text, 'call_0') : new ToolResult('call_0', 'look', ['to' => $to], $text)]);
}

dataset('restart formats', ['anthropic', 'responses', 'chat']);
dataset('restart ways', ['whole' => [false], 'streamed' => [true]]);

it('goes on with a server whose call ids start again in every reply', function (string $format, bool $stream, array $sends, array $ran, array $answers): void {
    expect(restartPlay($format, $stream, $sends))->toBe([
        'code' => null, 'ran' => $ran, 'last' => array_map(fn (string $to, string $answer): array => [$to, $answer, 'beside'], array_keys($answers), array_values($answers)),
    ]);
})->with('restart formats')->with('restart ways')->with([
    'steps of one turn' => [[['GO', [['A1'], ['A2'], ['A3']]], ['LAST']], ['A1', 'A2', 'A3'], ['A1' => 'PAID_A1', 'A2' => 'PAID_A2', 'A3' => 'PAID_A3']],
    'turns' => [[['GO1', [['A1']]], ['GO2', [['A2']]], ['LAST']], ['A1', 'A2'], ['A1' => 'PAID_A1', 'A2' => 'PAID_A2']],
    'two calls in each turn' => [[['GO1', [['A1', 'C1']]], ['GO2', [['A2', 'C2']]], ['LAST']], ['A1', 'C1', 'A2', 'C2'], ['A1' => 'PAID_A1', 'C1' => 'PAID_C1', 'A2' => 'PAID_A2', 'C2' => 'PAID_C2']],
    'a question nobody answers' => [[['GO1', [['A1']]], ['GO2', [['B2']]], ['WAIT'], ['LAST']], ['A1'], ['A1' => 'PAID_A1', 'B2' => RESTART_UNDECIDED]],
    'two questions nobody answers' => [[['GO1', [['B1']]], ['GO2', [['B2']]], ['WAIT'], ['LAST']], [], ['B1' => RESTART_UNDECIDED, 'B2' => RESTART_UNDECIDED]],
    'a yes for each' => [[['GO1', [['B1']]], ['yes'], ['GO2', [['B2']]], ['yes'], ['LAST']], ['B1', 'B2'], ['B1' => 'PAID_B1', 'B2' => 'PAID_B2']],
    'a yes, then no answer' => [[['GO1', [['B1']]], ['yes'], ['GO2', [['B2']]], ['WAIT'], ['LAST']], ['B1'], ['B1' => 'PAID_B1', 'B2' => RESTART_UNDECIDED]],
    'a no, then a yes' => [[['GO1', [['B1']]], ['no'], ['GO2', [['B2']]], ['yes'], ['LAST']], ['B2'], ['B1' => 'User denied tool execution', 'B2' => 'PAID_B2']],
    'a yes, then the same yes again' => [[['GO1', [['B1']]], ['yes'], ['GO2', [['B2']]], ['first yes'], ['LAST']], ['B1'], ['B1' => 'PAID_B1', 'B2' => RESTART_UNDECIDED]],
    'no answer, then a yes to the first question' => [[['GO1', [['B1']]], ['GO2', [['B2']]], ['first yes'], ['LAST']], [], ['B1' => RESTART_UNDECIDED, 'B2' => RESTART_UNDECIDED]],
]);

it('asks for each call on its own when both have the same arguments', function (string $format, bool $stream, string $first, string $second, array $ran, array $answers): void {
    expect(restartPlay($format, $stream, [['GO1', [['B']]], [$first], ['GO2', [['B']]], [$second], ['LAST']]))->toBe([
        'code' => null, 'ran' => $ran, 'last' => array_map(fn (string $answer): array => ['B', $answer, 'beside'], $answers),
    ]);
})->with('restart formats')->with('restart ways')->with([
    'a yes, then no answer' => ['yes', 'WAIT', ['B'], ['PAID_B', RESTART_UNDECIDED]],
    'a no, then a yes' => ['no', 'yes', ['B'], ['User denied tool execution', 'PAID_B']],
    'a yes for each' => ['yes', 'yes', ['B', 'B'], ['PAID_B', 'PAID_B']],
]);

it('runs nothing where a repeated id does not say which call a result answers', function (string $format, bool $stream, Closure $history, ?string $code): void {
    $sent = restartSend($format, $stream, [new UserMessage('GO'), ...$history($format), restartCall($format, 'B', 'apr_new'), new ToolResultMessage([], [new ToolApprovalResponse('apr_new', true)])], []);

    expect([$sent['code'], $sent['ran'], count($sent['read'])])->toBe($code === null ? [null, ['B'], 1] : [$code, [], 0]);
})->with('restart formats')->with('restart ways')->with([
    'each call has its result' => [fn (string $format): array => [restartCall($format, 'A1'), restartResult($format, 'A1', 'SEEN_A1'), restartCall($format, 'A2'), restartResult($format, 'A2', 'SEEN_A2')], null],
    'the first call has none' => [fn (string $format): array => [restartCall($format, 'A1'), restartCall($format, 'A2'), restartResult($format, 'A2', 'SEEN_A2')], 'duplicate_tool_call_id'],
    'the first result stands after the second call' => [fn (string $format): array => [restartCall($format, 'A1'), restartCall($format, 'A2'), restartResult($format, 'A1', 'SEEN_A1'), restartResult($format, 'A2', 'SEEN_A2')], 'duplicate_tool_call_id'],
    'the call before has none' => [fn (string $format): array => [restartCall($format, 'A1'), restartResult($format, 'A1', 'SEEN_A1'), restartCall($format, 'A2')], 'duplicate_tool_call_id'],
    'the first call has two' => [fn (string $format): array => [restartCall($format, 'A1'), restartResult($format, 'A1', 'SEEN_A1'), restartResult($format, 'A1', 'SEEN_A1_AGAIN')], 'duplicate_tool_call_id'],
]);
