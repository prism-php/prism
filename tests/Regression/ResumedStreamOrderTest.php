<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A resumed stream reports the results of the calls that waited before it
 * reports the next step. StreamedMessages stores them in that order, and a
 * conversation stored with such a result after a later assistant message is
 * sent with it beside its call. Every row reads what ran, the stored messages
 * and the bodies of the requests.
 */

/**
 * A streamed reply: one call of `pay`, or text.
 */
function resumedReply(string $format, ?string $to): string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
    $arguments = json_encode(['to' => $to]);

    if ($format === 'gemini') {
        return $sse([['candidates' => [['content' => ['role' => 'model', 'parts' => [$to === null ? ['text' => 'DONE'] : ['functionCall' => ['id' => "call_{$to}", 'name' => 'pay', 'args' => ['to' => $to]]]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]]);
    }

    if ($format === 'responses') {
        $item = $to === null
            ? ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]]
            : ['type' => 'function_call', 'id' => "item_{$to}", 'call_id' => "call_{$to}", 'status' => 'completed', 'name' => 'pay', 'arguments' => $arguments];
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$item], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        return $sse([
            ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ...($to === null ? [['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE']] : [
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
                ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => $item['id'], 'arguments' => $arguments],
                ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ]),
            ['type' => 'response.completed', 'response' => $response],
        ]);
    }

    if ($format === 'anthropic') {
        return $sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $to === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => "call_{$to}", 'name' => 'pay', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $to === null ? ['type' => 'text_delta', 'text' => 'DONE'] : ['type' => 'input_json_delta', 'partial_json' => $arguments]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $to === null ? 'end_turn' : 'tool_use'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]);
    }

    $chunk = fn (array $delta, ?string $finish): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];

    return $sse([
        $chunk(['role' => 'assistant', ...($to === null ? ['content' => 'DONE'] : ['content' => null, 'tool_calls' => [['index' => 0, 'id' => "call_{$to}", 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]]]])], null),
        $chunk([], $to === null ? 'stop' : 'tool_calls'),
    ])."data: [DONE]\n\n";
}

/**
 * Streams `$messages` against these replies, the last one again for every
 * further request.
 *
 * @param  list<object>  $messages
 * @param  list<?string>  $replies
 * @param  list<string>  $gated  the arguments that need a decision
 * @return array{code: ?string, events: list<object>, ran: list<string>, bodies: list<string>}
 */
function resumedSend(string $format, array $messages, array $replies = [null], array $gated = ['Bob', 'Ann']): array
{
    foreach (['openai', 'anthropic', 'gemini', 'azure'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    $events = $ran = $bodies = [];
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $replies, $format) {
        $bodies[] = $request->body();

        return Http::response(resumedReply($format, $replies[min(count($bodies), count($replies)) - 1]), 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval(fn (array $arguments): bool => in_array($arguments['to'] ?? null, $gated, true));

    try {
        $events = iterator_to_array(Prism::text()->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withTools([$tool])->withMaxSteps(5)->withMessages($messages)->asStream(), false);
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'events' => $events, 'ran' => $ran, 'bodies' => $bodies];
}

/**
 * What a request body says, in its order: texts, calls by their argument and
 * results. A message without anything in it is said to be empty.
 *
 * @return list<string>
 */
function resumedOnWire(string $body): array
{
    $body = json_decode($body, true);
    $said = [];

    foreach ($body['messages'] ?? $body['input'] ?? $body['contents'] as $message) {
        $type = $message['type'] ?? null;
        $parts = match (true) {
            in_array($type, ['function_call', 'function_call_output'], true) => [$message],
            ($message['role'] ?? null) === 'tool' => [['type' => 'tool_result', 'content' => $message['content']]],
            is_string($message['content'] ?? null) => [['text' => $message['content']]],
            default => $message['parts'] ?? $message['content'] ?? [],
        };
        $parts = array_filter([...$parts, ...array_map(fn (array $call): array => ['type' => 'function_call', 'arguments' => $call['function']['arguments']], $message['tool_calls'] ?? [])], fn (array $part): bool => ($part['text'] ?? null) !== '');

        if ($parts === []) {
            $said[] = 'empty';
        }

        foreach ($parts as $part) {
            $said[] = match (true) {
                isset($part['functionCall']) => 'call '.$part['functionCall']['args']['to'],
                isset($part['functionResponse']) => 'result '.trim((string) $part['functionResponse']['response']['content'], '"'),
                ($part['type'] ?? null) === 'tool_use' => 'call '.$part['input']['to'],
                ($part['type'] ?? null) === 'function_call' => 'call '.json_decode((string) $part['arguments'], true)['to'],
                in_array($part['type'] ?? null, ['tool_result', 'function_call_output'], true) => 'result '.($part['content'] ?? $part['output']),
                default => $part['text'],
            };
        }
    }

    return $said;
}

/** @param  iterable<object>  $messages */
function resumedStored(iterable $messages): string
{
    $said = [];

    foreach ($messages as $message) {
        $said[] = $message instanceof AssistantMessage
            ? 'calls['.implode(',', array_map(fn (ToolCall $call): string => $call->arguments()['to'], $message->toolCalls)).']'.($message->content === '' ? '' : ' '.$message->content)
            : 'results['.implode(',', array_map(fn (ToolResult $result): string => $result->result, $message->toolResults)).']';
    }

    return implode(' ', $said);
}

function resumedCall(string $format, string $to): ToolCall
{
    return $format === 'responses' ? new ToolCall("item_{$to}", 'pay', ['to' => $to], "call_{$to}") : new ToolCall("call_{$to}", 'pay', ['to' => $to]);
}

/** @param  ?array<string, mixed>  $arguments */
function resumedResult(string $format, string $to, string $text, string $name = 'pay', ?array $arguments = null): ToolResult
{
    return $format === 'responses' ? new ToolResult("item_{$to}", $name, $arguments ?? ['to' => $to], $text, "call_{$to}") : new ToolResult("call_{$to}", $name, $arguments ?? ['to' => $to], $text);
}

/**
 * @param  array<string, bool>  $decisions
 * @return list<object> the step that waited, with its decisions
 */
function resumedWaiting(string $format, array $decisions): array
{
    $calls = array_map(fn (string $to): ToolCall => resumedCall($format, $to), array_keys($decisions));

    return [
        new UserMessage('GO'),
        new AssistantMessage('', $calls, [], array_map(fn (ToolCall $call): ToolApprovalRequest => new ToolApprovalRequest("apr_{$call->arguments()['to']}", $call->id), $calls)),
        new ToolResultMessage([], array_map(fn (string $to, bool $approved): ToolApprovalResponse => new ToolApprovalResponse("apr_{$to}", $approved, $approved || $to === 'Bob' ? null : 'TOO_RISKY'), array_keys($decisions), $decisions)),
    ];
}

/**
 * @param  array<string, bool>  $decisions
 * @return list<string> each call's result
 */
function resumedAnswers(array $decisions): array
{
    return array_map(fn (string $to, bool $approved): string => $approved ? "PAID_{$to}" : ($to === 'Bob' ? 'User denied tool execution' : 'TOO_RISKY'), array_keys($decisions), $decisions);
}

dataset('resumed decisions', [
    'a yes' => [['Bob' => true]],
    'a no' => [['Bob' => false]],
    'a yes and a no' => [['Bob' => true, 'Ann' => false]],
    'two times yes' => [['Bob' => true, 'Ann' => true]],
]);
dataset('resumed ends', ['then text' => [false], 'then another step' => [true]]);

it('stores a resumed stream in the order it happened, and goes on from it', function (string $format, array $decisions, bool $step): void {
    $waiting = resumedWaiting($format, $decisions);
    $answers = resumedAnswers($decisions);
    $first = resumedSend($format, $waiting, $step ? ['Cid', null] : [null]);
    $stored = StreamedMessages::fromEvents($first['events'])->all();
    $second = resumedSend($format, unserialize(serialize([...$waiting, ...$stored, new UserMessage('NEXT')])));

    expect([$first['code'], $first['ran']])->toBe([null, [...array_keys(array_filter($decisions)), ...($step ? ['Cid'] : [])]])
        ->and(resumedStored($stored))->toBe('results['.implode(',', $answers).']'.($step ? ' calls[Cid] results[PAID_Cid]' : '').' calls[] DONE')
        ->and([$second['code'], $second['ran'], count($second['bodies'])])->toBe([null, [], 1])
        ->and(resumedOnWire($second['bodies'][0]))->toBe([
            'GO', ...array_map(fn (string $to): string => "call {$to}", array_keys($decisions)), ...array_map(fn (string $answer): string => "result {$answer}", $answers),
            ...($step ? ['call Cid', 'result PAID_Cid'] : []), 'DONE', 'NEXT',
        ]);
})->with(['anthropic', 'responses', 'chat', 'azure', 'gemini'])->with('resumed decisions')->with('resumed ends');

it('stores each step of a stream with its own results', function (string $format): void {
    $run = resumedSend($format, [new UserMessage('GO')], ['Cid', 'Dan', null]);

    expect([$run['code'], $run['ran']])->toBe([null, ['Cid', 'Dan']])
        ->and(resumedStored(StreamedMessages::fromEvents($run['events'])))->toBe('calls[Cid] results[PAID_Cid] calls[Dan] results[PAID_Dan] calls[] DONE');
})->with(['anthropic', 'responses', 'chat', 'azure', 'gemini']);

it('sends a result that is stored after a later message beside its call', function (string $format, array $decisions, bool $step): void {
    $answers = resumedAnswers($decisions);
    $late = array_map(fn (string $to, string $answer): ToolResult => resumedResult($format, $to, $answer), array_keys($decisions), $answers);
    $messages = [
        ...resumedWaiting($format, $decisions),
        ...($step
            ? [new AssistantMessage('', [resumedCall($format, 'Cid')]), new ToolResultMessage([...$late, resumedResult($format, 'Cid', 'PAID_Cid')]), new AssistantMessage('DONE')]
            : [new AssistantMessage('DONE'), new ToolResultMessage($late)]),
        new UserMessage('NEXT'),
    ];
    $stored = serialize($messages);
    $run = resumedSend($format, $messages);

    expect([$run['code'], $run['ran'], count($run['bodies']), serialize($messages) === $stored])->toBe([null, [], 1, true])
        ->and(resumedOnWire($run['bodies'][0]))->toBe([
            'GO', ...array_map(fn (string $to): string => "call {$to}", array_keys($decisions)), ...array_map(fn (string $answer): string => "result {$answer}", $answers),
            ...($step ? ['call Cid', 'result PAID_Cid'] : []), 'DONE', 'NEXT',
        ]);
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with('resumed decisions')->with('resumed ends');

it('sends a result after a later step once, and where it is stored when a stored no contradicts it', function (string $format, Closure $results, array $decisions, array $wire, ?array $onGemini = null): void {
    [$go, $turn] = resumedWaiting($format, ['Bob' => true]);
    $run = resumedSend($format, [
        $go, $turn, new ToolResultMessage([], array_map(fn (bool $approved): ToolApprovalResponse => new ToolApprovalResponse('apr_Bob', $approved), $decisions)),
        new AssistantMessage('', [resumedCall($format, 'Cid')]), new ToolResultMessage([...$results($format), resumedResult($format, 'Cid', 'PAID_Cid')]), new AssistantMessage('DONE'), new UserMessage('NEXT'),
    ]);

    // Nothing runs, so the conversation goes out.
    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1])
        ->and(resumedOnWire($run['bodies'][0]))->toBe($format === 'gemini' ? $onGemini ?? $wire : $wire);
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with([
    'a second result for the call' => [fn (string $format): array => [resumedResult($format, 'Bob', 'PAID_Bob'), resumedResult($format, 'Bob', 'PAID_Bob')], [true], ['GO', 'call Bob', 'result PAID_Bob', 'call Cid', 'result PAID_Cid', 'DONE', 'NEXT']],
    // Gemini is sent the conversation "with the results of one tool in a step in
    // the order of its calls where each has one". Cid's is the only call of the
    // later step: its result goes first, and Bob's, of no call there, behind it.
    'a result of the tool after a stored no' => [fn (string $format): array => [resumedResult($format, 'Bob', 'PAID_Bob')], [false], ['GO', 'call Bob', 'result Tool call has no stored result, it may have run', 'call Cid', 'result PAID_Bob', 'result PAID_Cid', 'DONE', 'NEXT'], ['GO', 'call Bob', 'result Tool call has no stored result, it may have run', 'call Cid', 'result PAID_Cid', 'result PAID_Bob', 'DONE', 'NEXT']],
]);

/**
 * A result stored after a later step, and a second request elsewhere in the
 * conversation, for `$approvalId`.
 *
 * @return list<object>
 */
function resumedWithSecondRequest(string $format, string $position, string $approvalId): array
{
    [$go, $turn, $yes] = resumedWaiting($format, ['Bob' => true]);
    $asks = function (string $to) use ($format, $approvalId): AssistantMessage {
        $call = resumedCall($format, $to);

        return new AssistantMessage('', [$call], [], [new ToolApprovalRequest($approvalId, $call->id)]);
    };
    $late = new ToolResultMessage([resumedResult($format, 'Bob', 'PAID_Bob'), resumedResult($format, 'Cid', 'PAID_Cid')]);
    $ann = resumedCall($format, 'Ann');
    $end = [new AssistantMessage('DONE'), new UserMessage('NEXT')];

    return match ($position) {
        'before the result' => [$go, $turn, $yes, $asks('Cid'), $late, ...$end],
        'after the result' => [
            $go, $turn, $yes, new AssistantMessage('', [resumedCall($format, 'Cid')]), $late,
            $asks('Dan'), new ToolResultMessage([resumedResult($format, 'Dan', 'PAID_Dan')]), ...$end,
        ],
        'in the same step' => [
            $go, new AssistantMessage('', [...$turn->toolCalls, $ann], [], [...$turn->toolApprovalRequests, new ToolApprovalRequest($approvalId, $ann->id)]),
            new ToolResultMessage([resumedResult($format, 'Ann', 'PAID_Ann')], $yes->toolApprovalResponses),
            new AssistantMessage('', [resumedCall($format, 'Cid')]), $late, ...$end,
        ],
    };
}

dataset('second request', ['before the result', 'after the result', 'in the same step']);

it('sends a result after a later step beside its call, whatever a second request says', function (string $format, string $position, string $approvalId): void {
    $run = resumedSend($format, resumedWithSecondRequest($format, $position, $approvalId));

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1])
        ->and(resumedOnWire($run['bodies'][0]))->toBe(match ($position) {
            'before the result' => ['GO', 'call Bob', 'result PAID_Bob', 'call Cid', 'result PAID_Cid', 'DONE', 'NEXT'],
            'after the result' => ['GO', 'call Bob', 'result PAID_Bob', 'call Cid', 'result PAID_Cid', 'call Dan', 'result PAID_Dan', 'DONE', 'NEXT'],
            'in the same step' => ['GO', 'call Bob', 'call Ann', 'result PAID_Bob', 'result PAID_Ann', 'call Cid', 'result PAID_Cid', 'DONE', 'NEXT'],
        });
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with('second request')->with(['its own approval id' => ['apr_other'], 'the same approval id' => ['apr_Bob']]);

it('runs a new approved call after a result that was stored after a later step', function (string $format): void {
    $dan = resumedCall($format, 'Dan');
    $run = resumedSend($format, [
        ...resumedWaiting($format, ['Bob' => true]),
        new AssistantMessage('', [resumedCall($format, 'Cid')]), new ToolResultMessage([resumedResult($format, 'Bob', 'PAID_Bob'), resumedResult($format, 'Cid', 'PAID_Cid')]),
        new AssistantMessage('', [$dan], [], [new ToolApprovalRequest('apr_Dan', $dan->id)]), new ToolResultMessage([], [new ToolApprovalResponse('apr_Dan', true)]),
    ], gated: ['Bob', 'Dan']);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, ['Dan'], 1]);
})->with(['anthropic', 'responses', 'chat', 'gemini']);

const RESUMED_UNDECIDED = 'No approval response provided';
const RESUMED_REPLACED = 'Tool call was not run because a later step replaced it';
const RESUMED_REPEATED = 'Tool call was not run because another call in this step has the same id';
const RESUMED_NO_RESULT = 'Tool call has no stored result, it may have run';

/**
 * A call that waited, what was said since, and the results stored after it.
 *
 * @param  list<bool>  $decisions  for the call that waited
 * @param  list<object>  $between
 * @param  list<ToolResult>  $results
 * @return list<object>
 */
function resumedAfter(string $format, array $decisions, array $between, array $results): array
{
    [$go, $turn] = resumedWaiting($format, ['Bob' => true]);

    return [
        $go, $turn, ...($decisions === [] ? [] : [new ToolResultMessage([], array_map(fn (bool $approved): ToolApprovalResponse => new ToolApprovalResponse('apr_Bob', $approved), $decisions))]),
        ...$between, new ToolResultMessage($results), new UserMessage('NEXT'),
    ];
}

dataset('resumed between', [
    'a question' => [fn (string $format): array => [new UserMessage('WAIT')], ['WAIT']],
    'a question and a reply' => [fn (string $format): array => [new UserMessage('WAIT'), new AssistantMessage('DONE')], ['WAIT', 'DONE']],
    'a question and another step' => [fn (string $format): array => [new UserMessage('WAIT'), new AssistantMessage('', [resumedCall($format, 'Cid')]), new ToolResultMessage([resumedResult($format, 'Cid', 'PAID_Cid')])], ['WAIT', 'call Cid', 'result PAID_Cid']],
]);

it('sends the one stored answer of a call beside it, whatever was said in between', function (string $format, Closure $between, array $said, array $decisions, array $texts, string $answer): void {
    $messages = resumedAfter($format, $decisions, $between($format), array_map(fn (string $text): ToolResult => resumedResult($format, 'Bob', $text), $texts));
    $stored = serialize($messages);
    $run = resumedSend($format, $messages);

    expect([$run['code'], $run['ran'], count($run['bodies']), serialize($messages) === $stored])->toBe([null, [], 1, true])
        ->and(resumedOnWire($run['bodies'][0]))->toBe(['GO', 'call Bob', "result {$answer}", ...$said, 'NEXT']);
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with('resumed between')->with([
    'a yes and its result' => [[true], ['PAID_Bob'], 'PAID_Bob'],
    'a no and its denial' => [[false], ['User denied tool execution'], 'User denied tool execution'],
    'nobody decided' => [[], [RESUMED_UNDECIDED], RESUMED_UNDECIDED],
    'a yes given after nobody decided' => [[true], [RESUMED_UNDECIDED], RESUMED_UNDECIDED],
    'a no given after nobody decided' => [[false], [RESUMED_UNDECIDED], RESUMED_UNDECIDED],
    'replaced, nobody decided' => [[], [RESUMED_REPLACED], RESUMED_REPLACED],
    'replaced, said three times' => [[], [RESUMED_REPLACED, RESUMED_REPLACED, RESUMED_REPLACED], RESUMED_REPLACED],
    'a repeated approval id' => [[true], [RESUMED_REPEATED], RESUMED_REPEATED],
    'a result, then replaced twice' => [[true], ['PAID_Bob', RESUMED_REPLACED, RESUMED_REPLACED], 'PAID_Bob'],
    'replaced, then a result' => [[true], [RESUMED_REPLACED, 'PAID_Bob'], 'PAID_Bob'],
    'a denial and replaced' => [[false], ['User denied tool execution', RESUMED_REPLACED], 'User denied tool execution'],
    'nobody decided and replaced' => [[], [RESUMED_UNDECIDED, RESUMED_REPLACED], RESUMED_UNDECIDED],
    'nobody decided, then a yes and its result' => [[true], [RESUMED_UNDECIDED, 'PAID_Bob'], 'PAID_Bob'],
    'a result, then nobody decided' => [[true], ['PAID_Bob', RESUMED_UNDECIDED], 'PAID_Bob'],
    'a result without a decision' => [[], ['PAID_Bob'], 'PAID_Bob'],
    'a result and nobody decided, without a yes' => [[], ['PAID_Bob', RESUMED_UNDECIDED], 'PAID_Bob'],
    'a denial after a yes' => [[true], ['User denied tool execution'], 'User denied tool execution'],
    'a result after a yes and a no' => [[true, false], ['PAID_Bob'], 'PAID_Bob'],
    'nearly the text for nobody decided' => [[], [RESUMED_UNDECIDED.' '], RESUMED_UNDECIDED.' '],
]);

it('leaves stored answers that do not agree where they are, and sends two equal ones once beside the call', function (string $format, Closure $between, array $said, array $decisions, Closure $results, bool $equal = false): void {
    $results = $results($format);
    $run = resumedSend($format, resumedAfter($format, $decisions, $between($format), $results));
    $wire = $equal
        ? ['GO', 'call Bob', 'result PAID_Bob', ...$said, 'NEXT']
        : ['GO', 'call Bob', ...(in_array('call Cid', $said, true) ? ['result '.RESUMED_NO_RESULT] : []), ...$said, ...array_map(fn (ToolResult $result): string => "result {$result->result}", $results), 'NEXT'];

    // Nothing runs, so the conversation goes out.
    expect([$run['code'], $run['ran']])->toBe([null, []])
        ->and(array_map(resumedOnWire(...), $run['bodies']))->toBe([$wire]);
})->with(['anthropic', 'gemini', 'responses', 'chat'])->with('resumed between')->with([
    'a result after a no' => [[false], fn (string $format): array => [resumedResult($format, 'Bob', 'PAID_Bob')]],
    'two results' => [[true], fn (string $format): array => [resumedResult($format, 'Bob', 'PAID_Bob'), resumedResult($format, 'Bob', 'PAID_Bob')], true],
    'a result and nearly the same text' => [[true], fn (string $format): array => [resumedResult($format, 'Bob', 'PAID_Bob'), resumedResult($format, 'Bob', RESUMED_REPLACED.'.')]],
    'replaced under another tool' => [[true], fn (string $format): array => [resumedResult($format, 'Bob', 'PAID_Bob'), resumedResult($format, 'Bob', RESUMED_REPLACED, 'mail')]],
]);

// Gemini reads a result by the tool's name, so another name answers nothing
// there and stays where it is stored.
it('sends the only answer of a call beside it, whatever tool or arguments it names', function (string $format, Closure $between, array $said, string $name, array $arguments, string $text): void {
    $run = resumedSend($format, resumedAfter($format, [true], $between($format), [resumedResult($format, 'Bob', $text, $name, $arguments)]));

    expect([$run['code'], $run['ran']])->toBe([null, []])
        ->and(array_map(resumedOnWire(...), $run['bodies']))->toBe([$format !== 'gemini' || $name === 'pay'
            ? ['GO', 'call Bob', "result {$text}", ...$said, 'NEXT']
            : ['GO', 'call Bob', ...$said, "result {$text}", 'NEXT']]);
})->with(['anthropic', 'gemini', 'responses', 'chat'])->with('resumed between')->with([
    'another tool' => ['mail', ['to' => 'Bob']],
    'other arguments' => ['pay', ['to' => 'Eve']],
])->with(['PAID_Bob', 'No approval response provided']);

it('does not run a call for a yes that comes after its stored answer', function (string $format, Closure $between, array $said): void {
    $messages = resumedAfter($format, [], $between($format), [resumedResult($format, 'Bob', RESUMED_UNDECIDED)]);
    $first = resumedSend($format, $messages);
    $second = resumedSend($format, [...$messages, ...StreamedMessages::fromEvents($first['events']), new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', true)])]);

    expect([$first['code'], $second['code'], $first['ran'], $second['ran'], count($second['bodies'])])->toBe([null, null, [], [], 1])
        ->and(resumedOnWire($second['bodies'][0]))->toBe(['GO', 'call Bob', 'result '.RESUMED_UNDECIDED, ...$said, 'NEXT', 'DONE']);
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with('resumed between');

it('recognises the text it stores for a call it did not run', function (string $format, Closure $waiting, int $answers): void {
    $messages = $waiting($format);
    $first = resumedSend($format, [...$messages, new UserMessage('WAIT')]);
    $results = array_values(array_map(fn (ToolResultEvent $event): ToolResult => $event->toolResult, array_filter($first['events'], fn (object $event): bool => $event instanceof ToolResultEvent)));
    $next = resumedSend($format, [...$messages, new UserMessage('WAIT'), new AssistantMessage('DONE'), new ToolResultMessage($results), new UserMessage('NEXT')]);

    // The text comes from the first send. The second puts it where the first had it.
    expect([$first['code'], $first['ran'], count($results)])->toBe([null, [], $answers])
        ->and([$next['code'], $next['ran'], count($next['bodies'])])->toBe([null, [], 1])
        ->and(resumedOnWire($next['bodies'][0]))->toBe([...resumedOnWire($first['bodies'][0]), 'DONE', 'NEXT']);
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with([
    'nobody decided' => [fn (string $format): array => array_slice(resumedWaiting($format, ['Bob' => true]), 0, 2), 1],
    'a later step' => [fn (string $format): array => [
        ...array_slice(resumedWaiting($format, ['Bob' => true]), 0, 2),
        new AssistantMessage('', [resumedCall($format, 'Cid')]), new ToolResultMessage([resumedResult($format, 'Cid', 'PAID_Cid')]),
    ], 1],
    'a repeated approval id' => [function (string $format): array {
        [$go, $turn, $yes] = resumedWaiting($format, ['Bob' => true, 'Ann' => true]);

        return [$go, new AssistantMessage('', $turn->toolCalls, [], array_map(fn (ToolCall $call): ToolApprovalRequest => new ToolApprovalRequest('apr_Bob', $call->id), $turn->toolCalls)), $yes];
    }, 2],
]);

it('leaves out the text it stored for a call that has a result', function (string $format): void {
    $messages = [
        ...array_slice(resumedWaiting($format, ['Bob' => true]), 0, 2),
        new AssistantMessage('', [resumedCall($format, 'Cid')]), new ToolResultMessage([resumedResult($format, 'Cid', 'PAID_Cid')]), new UserMessage('WAIT'),
    ];
    $text = array_values(array_filter(resumedSend($format, $messages)['events'], fn (object $event): bool => $event instanceof ToolResultEvent))[0]->toolResult;
    array_splice($messages, 2, 0, [new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', true)])]);
    $run = resumedSend($format, [...$messages, new ToolResultMessage([$text, resumedResult($format, 'Bob', 'PAID_Bob'), $text])]);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1])
        ->and(resumedOnWire($run['bodies'][0]))->toBe(['GO', 'call Bob', 'result PAID_Bob', 'call Cid', 'result PAID_Cid', 'WAIT']);
})->with(['anthropic', 'responses', 'chat', 'gemini']);

it('refuses a stored answer that names another call while an approved call would run, and sends it otherwise', function (string $format, Closure $between, array $said): void {
    $run = resumedSend($format, resumedAfter($format, [true], $between($format), [resumedResult($format, 'Eve', RESUMED_UNDECIDED)]));

    // The yes still counts across a question, not across a reply or a later step.
    $wire = match (true) {
        $said === ['WAIT'] => [],
        // Gemini is sent the conversation "with the results of one tool in a step in
        // the order of its calls where each has one". Bob's is the only call: its
        // text goes first, and the one stored for Eve, who has no call, behind it.
        $format === 'gemini' && in_array('DONE', $said, true) => [['GO', 'call Bob', 'WAIT', 'DONE', 'NEXT', 'result '.RESUMED_NO_RESULT, 'result '.RESUMED_UNDECIDED]],
        in_array('DONE', $said, true) => [['GO', 'call Bob', 'WAIT', 'DONE', 'NEXT', 'result '.RESUMED_UNDECIDED, 'result '.RESUMED_NO_RESULT]],
        default => [['GO', 'call Bob', 'result '.RESUMED_NO_RESULT, 'WAIT', 'call Cid', 'result PAID_Cid', 'result '.RESUMED_UNDECIDED, 'NEXT']],
    };

    expect([$run['ran'], array_map(resumedOnWire(...), $run['bodies'])])->toBe([[], $wire])
        ->and($run['code'] === null)->toBe($wire !== []);
})->with(['anthropic', 'gemini'])->with('resumed between');
