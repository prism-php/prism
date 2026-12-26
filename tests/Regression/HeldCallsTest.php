<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A call that waits for an answer does not start while a stored question or
 * result could be about it and does not say so clearly. Read: which tools ran,
 * compared first and alone, and what the request holds.
 */

const HELD_NAMES_NO_CALL = 'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.';
const HELD_TWO_QUESTIONS = 'Not run: this call has more than one question, so it is not clear which answer belongs to it.';
const HELD_MAY_HAVE_RUN = 'Tool call was interrupted, it may have run';

/** @return array{ran: list<string>, code: ?string, message: string, bodies: list<string>, stored: list<object>} */
function heldSend(string $format, array $messages, bool $fails = false): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $isStream = $format === 'responses, streamed';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $run = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]]], 'usage' => $usage];
    $reply = match ($format) {
        'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => $usage],
        'chat' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'OK']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        'responses, streamed' => implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", [
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'OK'], ['type' => 'response.completed', 'response' => $run],
        ])),
        default => $run,
    };
    $bodies = $ran = $stored = [];
    $code = null;
    $message = '';
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $reply, $fails, $isStream) {
        $bodies[] = (string) $request->body();

        return $fails
            ? Http::response(['error' => ['type' => 'server_error', 'message' => 'down']], 500)
            : Http::response($reply, 200, ['Content-Type' => $isStream ? 'text/event-stream' : 'application/json']);
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $look = Tool::as('look')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "SEEN {$to}";
    });

    try {
        $request = Prism::text()->using(match ($format) {
            'anthropic', 'gemini' => $format,
            default => 'openai',
        }, 'm')->withTools([$pay, $look])->withMaxSteps(3)->withMessages($messages);

        if ($isStream) {
            iterator_count($request->asStream());
        } else {
            $stored = $request->asText()->messages->values()->all();
        }
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
        $message = $e->getMessage();
    }

    return ['ran' => $ran, 'code' => $code, 'message' => $message, 'bodies' => $bodies, 'stored' => $stored];
}

/** The whole outcome, for the message of a row that fails. */
function heldSeen(array $sent): string
{
    return (string) json_encode(array_diff_key($sent, ['stored' => 1]), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** One question: its approval id and the id of its call. */
function heldAsks(string $approvalId, string $callId): ToolApprovalRequest
{
    return new ToolApprovalRequest($approvalId, $callId, ToolApprovalRequest::ARGUMENTS_AS_SENT);
}

function heldAnswer(string $approvalId, bool $yes, ?string $reason = null): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse($approvalId, $yes, $reason)]);
}

/** Ann's call with its question, and these further ones in the same message. */
function heldAnn(ToolApprovalRequest ...$more): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'], 'r1')], [], [heldAsks('apr_1', 'c1'), ...$more]);
}

/** An earlier step whose call was approved and has its result. @return list<object> */
function heldBefore(): array
{
    return [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('c0', 'pay', ['to' => 'Al'], 'r0')], [], [heldAsks('apr_0', 'c0')]),
        new ToolResultMessage([new ToolResult('c0', 'pay', ['to' => 'Al'], 'PAID Al', 'r0')], [new ToolApprovalResponse('apr_0', true)]), new UserMessage('GO ON'),
    ];
}

/** A message that holds only a question. */
function heldLater(string $approvalId, string $callId): AssistantMessage
{
    return new AssistantMessage('', [], [], [heldAsks($approvalId, $callId)]);
}

dataset('held formats', ['anthropic', 'responses']);

it('sends or refuses a result of two calls without an approval', function (): void {
    $sent = heldSend('responses', [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', 'look', ['to' => 'Ann'], 'call_1'), new ToolCall('fc_2', 'look', ['to' => 'Bob'], 'call_2')]),
        new ToolResultMessage([new ToolResult('fc_1', 'look', ['to' => 'Ann'], 'ONE', 'call_2')]), new UserMessage('NEXT'),
    ]);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], $sent['message'], $sent['bodies']])->toBe(['unresolved_tool_result', 'The two ids of a tool result in this request, [fc_1] and [call_2], name two different tool calls, so the request could not be sent. Store the result with the id and the call_id of its own call.', []], heldSeen($sent));
});

/** Two calls: what is Ann's own id is the second id of Bob's. */
function heldSharing(): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall('call_7', 'pay', ['to' => 'Ann'], 'call_x'), new ToolCall('fc_y', 'pay', ['to' => 'Bob'], 'call_7')], [], [heldAsks('apr_1', 'call_7'), heldAsks('apr_2', 'fc_y')]);
}

it('runs neither of two calls when a result stands under an id of both', function (string $format, string $id, ?string $second): void {
    $first = heldSend($format, [new UserMessage('GO'), heldSharing(), new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'Bob'], 'ONE', $second)]), heldAnswer('apr_1', true), heldAnswer('apr_2', true)]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_1', true), heldAnswer('apr_2', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], '"ONE"') + substr_count($sent['bodies'][0], '\"ONE\"'), substr_count($sent['bodies'][0], HELD_MAY_HAVE_RUN)])->toBe([1, 1], heldSeen($sent));
    }
})->with('held formats')->with(['beside an id of no call' => ['fc_9', 'call_7'], 'alone' => ['call_7', null]]);

it('runs neither of two calls when a denial stands under an id of both', function (string $format, bool $noFirst): void {
    $yes = [heldAnswer('apr_1', true), heldAnswer('apr_2', true)];
    $no = heldAnswer('call_7', false);
    $sent = heldSend($format, [new UserMessage('GO'), heldSharing(), ...($noFirst ? [$no, ...$yes] : [...$yes, $no])]);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent));
})->with('held formats')->with(['the denial first' => [true], 'the denial last' => [false]]);

it('runs the other call when a denial stands under the id of one', function (string $format): void {
    $sent = heldSend($format, [new UserMessage('GO'), heldSharing(), heldAnswer('apr_1', true), heldAnswer('apr_2', true), heldAnswer('fc_y', false)]);

    expect($sent['ran'])->toBe(['Ann'], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent));
})->with('held formats');

it('runs neither of two calls that one result names, and none in the next send', function (string $format, bool $isEarlier): void {
    $step = new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'], 'r1'), new ToolCall('c2', 'pay', ['to' => 'Bob'], 'r2')], [], [heldAsks('apr_1', 'c1'), heldAsks('apr_2', 'c2')]);
    $result = new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'Ann'], 'ONE', 'r2')], [new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)]);
    $later = $isEarlier ? [new UserMessage('GO ON'), new AssistantMessage('', [new ToolCall('c3', 'pay', ['to' => 'Cid'], 'r3')], [], [heldAsks('apr_3', 'c3')]), heldAnswer('apr_3', true)] : [];
    $first = heldSend($format, [new UserMessage('GO'), $step, $result, ...$later]);
    $next = heldSend($format, [...$first['stored'], new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([$isEarlier ? ['Cid'] : [], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies']), substr_count($sent['bodies'][0] ?? '', HELD_MAY_HAVE_RUN)])->toBe([null, 1, 2], heldSeen($sent));
    }
})->with('held formats')->with(['in the newest step' => [false], 'in an earlier step' => [true]]);

it('gives each of two calls one text when a result names both and only one of them needs an approval', function (string $format, string $earlier, string $later, bool $isBesideAnother): void {
    $calls = [new ToolCall('fc_2', $later, ['to' => 'Bob'], 'call_2'), ...($isBesideAnother ? [new ToolCall('fc_3', 'look', ['to' => 'Cid'], 'call_3')] : [])];
    $questions = [heldAsks('apr_2', 'fc_2'), ...($isBesideAnother ? [heldAsks('apr_3', 'fc_3')] : [])];
    $first = heldSend($format, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', $earlier, ['to' => 'Ann'], 'call_1')], [], [heldAsks('apr_1', 'fc_1')]), new UserMessage('GO ON'),
        new AssistantMessage('', $calls, [], $questions), new ToolResultMessage([new ToolResult('fc_1', $earlier, ['to' => 'Ann'], 'ONE', 'call_2')]),
        heldAnswer('apr_1', true), heldAnswer('apr_2', true), heldAnswer('apr_3', true), new UserMessage('NEXT'),
    ]);
    $sends = $format === 'responses, streamed' ? [$first] : [$first, heldSend($format, [...$first['stored'], new UserMessage('LAST')])];

    foreach ($sends as $sent) {
        expect($sent['ran'])->toBe([], heldSeen($sent))
            ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], '"ONE"') + substr_count($sent['bodies'][0], '\"ONE\"'), substr_count($sent['bodies'][0], HELD_MAY_HAVE_RUN)])->toBe([0, 2], heldSeen($sent));
    }
})->with(['anthropic', 'responses', 'responses, streamed'])->with([
    'the earlier one' => ['pay', 'look', false], 'the later one' => ['look', 'pay', false], 'the earlier one, a further call beside the later one' => ['pay', 'look', true],
]);

it('starts neither of two calls of different steps when a result can be of either', function (string $format, ?string $second, string $of): void {
    $first = heldSend($format, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'Ann'], $second)]), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('fc_2', 'pay', ['to' => 'Bob'], 'call_1')], [], [heldAsks('apr_2', 'fc_2')]),
        new ToolResultMessage([new ToolResult('call_1', 'pay', ['to' => $of], 'STORED', $second)], [new ToolApprovalResponse('apr_2', true)]),
    ]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_2', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], HELD_MAY_HAVE_RUN)])->toBe([0, 2], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini'])->with([
    'the earlier one has no second id' => [null], 'the earlier one has the same text as both ids' => ['call_1'],
])->with(['it is of the later one' => ['Bob'], 'it is of the earlier one' => ['Ann']]);

dataset('held ids of no call', ['an empty id' => [''], 'an id of no call' => ['fc_9']]);

/** An earlier call whose own id is the second id of a later one, which waits. @return list<object> */
function heldOwnIsSecond(ToolResult ...$results): array
{
    return [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'Ann'], 'r1')]), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('fc_2', 'pay', ['to' => 'Bob'], 'call_1')], [], [heldAsks('apr_2', 'fc_2')]),
        new ToolResultMessage($results, [new ToolApprovalResponse('apr_2', true)]),
    ];
}

it('starts neither of two calls when the call_id of a result is the own id of the earlier and the second id of the later one', function (string $format, string $id): void {
    $first = heldSend($format, heldOwnIsSecond(new ToolResult($id, 'pay', ['to' => 'Bob'], 'STORED', 'call_1')));
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_2', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], HELD_MAY_HAVE_RUN)])->toBe([0, 2], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini', 'responses'])->with('held ids of no call');

it('keeps the output of a call that ran when another result can mean it or an earlier one', function (string $format, string $id): void {
    $first = heldSend($format, heldOwnIsSecond(new ToolResult('fc_2', 'pay', ['to' => 'Bob'], 'REAL OUTPUT', 'call_1'), new ToolResult($id, 'pay', ['to' => 'Bob'], 'STORED', 'call_1')));
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_2', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'REAL OUTPUT'), substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], HELD_MAY_HAVE_RUN)])->toBe([1, 0, 1], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini', 'responses'])->with('held ids of no call');

it('reads a result once when its call_id is the second id of the waiting call only', function (string $format, string $id): void {
    $first = heldSend($format, [
        ...heldBefore(), new AssistantMessage('', [new ToolCall('fc_2', 'pay', ['to' => 'Bob'], 'call_1')], [], [heldAsks('apr_2', 'fc_2')]),
        new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'Bob'], 'STORED', 'call_1')], [new ToolApprovalResponse('apr_2', true)]),
    ]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_2', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], 'may have run')])->toBe([1, 0], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini', 'responses'])->with('held ids of no call');

it('does not run a call again that has the same text as both ids and its result', function (string $format, ?string $second, bool $isBehind): void {
    $first = heldSend($format, [
        ...($isBehind ? heldBefore() : [new UserMessage('GO')]), new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'], 'c1')], [], [heldAsks('apr_1', 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'Ann'], 'STORED', $second)], [new ToolApprovalResponse('apr_1', true)]),
    ]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_1', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], 'may have run')])->toBe([1, 0], heldSeen($sent));
    }
})->with(['chat', 'responses'])->with(['the result has it twice' => ['c1'], 'the result has it once' => [null]])->with(['alone' => [false], 'behind a finished step' => [true]]);

it('runs a later call once when a result of an earlier call with the same id stands behind it', function (string $format, string $id, ?string $second, string $to): void {
    $first = heldSend($format, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1')]), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => $to], 'call_2')], [], [heldAsks('apr_1', 'fc_1')]),
        new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'Bob'], 'STORED', $second)], [new ToolApprovalResponse('apr_1', true)]),
    ]);
    $sends = $format === 'responses, streamed' ? [$first] : [$first, heldSend($format, [...$first['stored'], new UserMessage('NEXT')])];

    expect(array_column($sends, 'ran'))->toBe(array_slice([[$to], []], 0, count($sends)), implode('', array_map(heldSeen(...), $sends)));

    foreach ($sends as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], "PAID {$to}"), substr_count($sent['bodies'][0], 'may have run')])->toBe([1, 1, 0], heldSeen($sent));

        if (str_starts_with($format, 'responses')) {
            $outputs = array_values(array_filter(json_decode($sent['bodies'][0], true)['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));

            expect(array_map(fn (array $item): array => [$item['call_id'], $item['output']], $outputs))->toBe([['call_1', 'STORED'], ['call_2', "PAID {$to}"]], heldSeen($sent));
        }
    }
})->with(['anthropic', 'chat', 'gemini', 'responses', 'responses, streamed'])->with([
    'under both its ids' => ['fc_1', 'call_1'], 'under its second id' => ['call_1', null],
])->with(['the same arguments' => ['Bob'], 'other arguments' => ['Ann']]);

it('reads the stored result of a denied call once when it stands behind a later call with the same id, and runs the later call once', function (string $format, bool $noFirst): void {
    $no = heldAnswer('apr_0', false, 'NOT TODAY');
    $result = new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Bob'], 'STORED', 'call_1')]);
    $first = heldSend($format, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1')], [], [heldAsks('apr_0', 'fc_1')]), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Ann'], 'call_2')], [], [heldAsks('apr_1', 'fc_1')]),
        ...($noFirst ? [$no, $result] : [$result, $no]), heldAnswer('apr_1', true),
    ]);
    $next = heldSend($format, [...$first['stored'], new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([['Ann'], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'STORED'), substr_count($sent['bodies'][0], 'may have run'), substr_count($sent['bodies'][0], 'PAID Ann')])->toBe([1, 0, 1], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini', 'responses'])->with(['the denial before the result' => [true], 'the denial behind the result' => [false]]);

it('sends no result for a later call without one when the result behind it is of an earlier call with the same id', function (string $format, string $result): void {
    $first = heldSend($format, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1')]), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('fc_1', 'look', ['to' => 'Ann'], 'call_2')]),
        new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Bob'], 'STORED', 'call_1')]), new UserMessage('NEXT'),
    ]);
    $next = heldSend($format, [...$first['stored'], new UserMessage('LAST')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], $result), substr_count($sent['bodies'][0], 'STORED')])->toBe([1, 1], heldSeen($sent))
            ->and(strpos($sent['bodies'][0], 'STORED') < strpos($sent['bodies'][0], 'GO ON'))->toBeTrue(heldSeen($sent));
    }
})->with([
    'anthropic' => ['anthropic', '"type":"tool_result"'], 'chat' => ['chat', '"role":"tool"'],
    'gemini' => ['gemini', '"functionResponse":'], 'responses' => ['responses', '"type":"function_call_output"'],
]);

it('keeps the output of a call beside another result that has only its second id', function (string $format): void {
    $first = heldSend($format, [
        ...heldBefore(), new AssistantMessage('', [new ToolCall('fc_2', 'pay', ['to' => 'Bob'], 'call_1')], [], [heldAsks('apr_2', 'fc_2')]),
        new ToolResultMessage([new ToolResult('fc_2', 'pay', ['to' => 'Bob'], 'REAL OUTPUT', 'call_1'), new ToolResult('fc_9', 'pay', ['to' => 'Bob'], 'STORED', 'call_1')], [new ToolApprovalResponse('apr_2', true)]),
    ]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_2', true), new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and([substr_count($sent['bodies'][0], 'REAL OUTPUT'), substr_count($sent['bodies'][0], 'STORED')])->toBe([1, 1], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini', 'responses']);

/**
 * The results the request holds for the one call of the first step and for the
 * one of the second: by the end of the call_id where the format sends one,
 * otherwise by the step they stand behind.
 *
 * @return array<int, list<mixed>>
 */
function heldReads(array $sent): array
{
    $body = json_decode($sent['bodies'][0] ?? '', true);
    $reads = [1 => [], 2 => []];
    $step = 0;

    foreach ($body['input'] ?? $body['contents'] ?? $body['messages'] ?? [] as $item) {
        foreach ($item['parts'] ?? (is_array($item['content'] ?? null) ? $item['content'] : [$item]) as $part) {
            $type = $part['type'] ?? null;

            if (isset($part['functionCall']) || isset($part['tool_calls']) || in_array($type, ['tool_use', 'function_call'], true)) {
                $step++;
            } elseif ($type === 'function_call_output') {
                $reads[(int) substr((string) $part['call_id'], -1)][] = $part['output'];
            } elseif ($type === 'tool_result') {
                $reads[$step][] = $part['content'][0]['text'] ?? $part['content'];
            } elseif (isset($part['functionResponse'])) {
                $reads[$step][] = json_decode((string) $part['functionResponse']['response']['content'], true);
            } elseif (($part['role'] ?? null) === 'tool') {
                $reads[$step][] = $part['content'];
            }
        }
    }

    return $reads;
}

/** Bob's call and what is stored for it, then a call with the same id and its yes, and Bob's result behind that one. @return list<object> */
function heldBehind(string $text, string $to, bool $hasRun, ToolResult $result, ?bool $answer = null): array
{
    return [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1')], [], $answer === null ? [] : [heldAsks('apr_0', 'fc_1')]),
        new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Bob'], $text, 'call_1')], $answer === null ? [] : [new ToolApprovalResponse('apr_0', $answer)]), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => $to], 'call_2')], [], [heldAsks('apr_1', 'fc_1')]),
        new ToolResultMessage([...($hasRun ? [new ToolResult('fc_1', 'pay', ['to' => $to], "PAID {$to}", 'call_2')] : []), $result], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

it('gives a result of an earlier call to that call in place of a stored text, and runs the later call with the same id once', function (string $format, string $to, bool $hasRun, string $text, string $id, ?string $second): void {
    $first = heldSend($format, heldBehind($text, $to, $hasRun, new ToolResult($id, 'pay', ['to' => 'Bob'], 'STORED', $second)));
    $next = heldSend($format, [...$first['stored'], new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([$hasRun ? [] : [$to], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
            ->and(heldReads($sent))->toBe([1 => ['STORED'], 2 => ["PAID {$to}"]], heldSeen($sent));
    }
})->with(['anthropic', 'chat', 'gemini', 'responses'])->with([
    'the later one waits, other arguments' => ['Ann', false, 'Tool call was not run because a later step replaced it', 'fc_1', 'call_1'],
    'the later one waits, the same arguments' => ['Bob', false, 'Tool call was not run because a later step replaced it', 'fc_1', 'call_1'],
    'the later one ran, other arguments' => ['Ann', true, 'Tool call was not run because a later step replaced it', 'fc_1', 'call_1'],
    'the later one ran, the same arguments' => ['Bob', true, 'Tool call was not run because a later step replaced it', 'fc_1', 'call_1'],
    'the text that nobody answered' => ['Ann', false, 'No approval response provided', 'fc_1', 'call_1'],
    'the text that it may have run' => ['Ann', false, HELD_MAY_HAVE_RUN, 'fc_1', 'call_1'],
    'the result under the second id only' => ['Ann', false, 'Tool call was not run because a later step replaced it', 'call_1', null],
]);

it('keeps what an earlier call has when it is no text for a missing result, and another result with both its ids stands behind a later call with the same id', function (string $format, string $has, bool $answer): void {
    $sent = heldSend($format, heldBehind($has, 'Ann', false, new ToolResult('fc_1', 'pay', ['to' => 'Bob'], 'STORED', 'call_1'), $answer));
    $reads = heldReads($sent);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
        ->and($reads[1][0] ?? null)->toBe($has, heldSeen($sent))
        ->and(count(array_keys(array_merge(...$reads), $has, true)))->toBe(1, heldSeen($sent));
})->with(['anthropic', 'chat', 'gemini', 'responses'])->with([
    'the output of a call that ran' => ['REAL OUTPUT', true],
    'the refusal of a denied call' => ['User denied tool execution', false],
]);

it('does not give a held call the reason of a denial whose question names no call', function (string $format, bool $isInStep, string $callId, string $text): void {
    $chat = $isInStep ? [heldAnn(heldAsks('apr_9', $callId))] : [heldAnn(), heldLater('apr_9', $callId)];
    $sent = heldSend($format, [new UserMessage('GO'), ...$chat, heldAnswer('apr_1', true), heldAnswer('apr_9', false, 'NOT TODAY')]);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
        ->and([substr_count($sent['bodies'][0], 'NOT TODAY'), substr_count($sent['bodies'][0], $text)])->toBe([0, 1], heldSeen($sent));
})->with('held formats')->with(['in the step' => [true], 'behind the step' => [false]])->with([
    'an id of no call' => ['x9', HELD_NAMES_NO_CALL], 'an empty id' => ['', HELD_TWO_QUESTIONS],
]);

it('holds a call beside a question that names no call, and goes on in the next turn', function (string $format, bool $isInStep, ?bool $answer): void {
    $answers = [heldAnswer('apr_1', true), ...($answer === null ? [] : [heldAnswer('apr_9', $answer)])];
    $chat = $isInStep ? [heldAnn(heldAsks('apr_9', 'x9'))] : [heldAnn(), heldLater('apr_9', 'x9')];
    $first = heldSend($format, [new UserMessage('GO'), ...$chat, ...$answers]);
    $next = heldSend($format, [...$first['stored'], new UserMessage('NEXT')]);

    expect([$first['ran'], $next['ran']])->toBe([[], []], heldSeen($first).heldSeen($next));

    foreach ([$first, $next] as $sent) {
        expect([$sent['code'], count($sent['bodies']), substr_count($sent['bodies'][0] ?? '', HELD_NAMES_NO_CALL)])->toBe([null, 1, 1], heldSeen($sent));
    }
})->with('held formats')->with(['in the step' => [true], 'behind the step' => [false]])->with(['a yes' => [true], 'a no' => [false], 'no answer' => [null]]);

it('holds a call while a question about an earlier call that stands beside or behind it is open', function (string $format, string $place, ?bool $answer, array $ran): void {
    $chat = match ($place) {
        'in' => [heldAnn(heldAsks('apr_9', 'c0'))],
        'behind' => [heldAnn(), heldLater('apr_9', 'c0')],
        'before' => [heldLater('apr_9', 'c0'), new UserMessage('AND'), heldAnn()],
    };
    $sent = heldSend($format, [...heldBefore(), ...$chat, heldAnswer('apr_1', true), ...($answer === null ? [] : [heldAnswer('apr_9', $answer)])]);

    expect($sent['ran'])->toBe($ran, heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies']), substr_count($sent['bodies'][0] ?? '', HELD_NAMES_NO_CALL)])->toBe([null, 1, $ran === [] ? 1 : 0], heldSeen($sent));
})->with('held formats')->with([
    'behind the step, open' => ['behind', null, []], 'in the step, open' => ['in', null, []],
    'behind the step, a yes' => ['behind', true, ['Ann']], 'behind the step, a no' => ['behind', false, ['Ann']], 'before the step, open' => ['before', null, ['Ann']],
]);

it('runs a call beside a question of no call that has the approval id of an earlier question', function (string $format): void {
    $sent = heldSend($format, [...heldBefore(), heldAnn(), heldLater('apr_0', 'x9'), heldAnswer('apr_1', true)]);

    expect($sent['ran'])->toBe(['Ann'], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent));
})->with('held formats');

/** What another question holds, and who answers it later. @return list<object> */
function heldBy(string $other): array
{
    return match ($other) {
        'of no call' => [new UserMessage('GO'), heldAnn(), heldLater('apr_9', 'x9')],
        'about an earlier call' => [...heldBefore(), heldAnn(), heldLater('apr_9', 'c0')],
        'about the same call' => [new UserMessage('GO'), heldAnn(), heldLater('apr_9', 'c1')],
    };
}

it('does not start a held call later once the chat went on with the result it was given', function (string $format, string $other, bool $yesFirst): void {
    $first = heldSend($format, [...heldBy($other), ...($yesFirst ? [heldAnswer('apr_1', true)] : [])]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_9', true), ...($yesFirst ? [] : [heldAnswer('apr_1', true)]), new UserMessage('NEXT')]);
    $last = heldSend($format, [...$next['stored'], heldAnswer('apr_1', true), new UserMessage('LAST')]);

    expect([$first['ran'], $next['ran'], $last['ran']])->toBe([[], [], []], heldSeen($first).heldSeen($next).heldSeen($last))
        ->and(array_map(fn (array $sent): array => [$sent['code'], count($sent['bodies'])], [$first, $next, $last]))->toBe([[null, 1], [null, 1], [null, 1]], heldSeen($first).heldSeen($next).heldSeen($last));
})->with('held formats')->with(['of no call', 'about an earlier call', 'about the same call'])->with(['its yes was there' => [true], 'its yes comes later' => [false]]);

it('does not start a call whose approval id another question has too, in this send or a later one', function (string $format, bool $isInStep): void {
    $two = new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'], 'r1'), new ToolCall('c2', 'pay', ['to' => 'Bob'], 'r2')], [], [heldAsks('apr_1', 'c1'), heldAsks('apr_1', 'c2')]);
    $chat = $isInStep ? [$two] : [heldAnn(), heldLater('apr_1', 'x9')];
    $first = heldSend($format, [new UserMessage('GO'), ...$chat, heldAnswer('apr_1', true)]);
    $next = heldSend($format, [...$first['stored'], heldAnswer('apr_1', true), new UserMessage('NEXT')]);
    $last = heldSend($format, [...$next['stored'], heldAnswer('apr_1', true)]);

    expect([$first['ran'], $next['ran'], $last['ran']])->toBe([[], [], []], heldSeen($first).heldSeen($next).heldSeen($last))
        ->and(array_map(fn (array $sent): array => [$sent['code'], count($sent['bodies'])], [$first, $next, $last]))->toBe([[null, 1], [null, 1], [null, 1]], heldSeen($first).heldSeen($next).heldSeen($last));
})->with('held formats')->with(['of a call beside it' => [true], 'of a question behind the step' => [false]]);

it('starts a held call once on its own later approval where the result it was given is not stored', function (string $format, bool $fails): void {
    $chat = heldBy('about an earlier call');
    $held = [heldSend($format, $chat, $fails), heldSend($format, $chat, $fails)];
    $chat = [...$chat, ...($fails ? [] : [new AssistantMessage('OK')]), heldAnswer('apr_9', true), heldAnswer('apr_1', true)];
    $runs = heldSend($format, $chat);
    $after = heldSend($format, [...$runs['stored'], new UserMessage('NEXT')]);

    expect([$held[0]['ran'], $held[1]['ran'], $runs['ran'], $after['ran']])->toBe([[], [], ['Ann'], []], heldSeen($held[0]).heldSeen($runs).heldSeen($after))
        ->and([$held[0]['code'] === null, $runs['code'], count($runs['bodies']), $after['code'], count($after['bodies'])])->toBe([! $fails, null, 1, null, 1], heldSeen($held[0]).heldSeen($runs).heldSeen($after));
})->with('held formats')->with(['only the reply is stored' => [false], 'the request failed twice' => [true]]);

it('does not run a call whose only question names it by its second id, and reads that nobody answered', function (string $format, bool $answer): void {
    $sent = heldSend($format, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'], 'r1')], [], [heldAsks('apr_1', 'r1')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $answer, 'NOT TODAY')]),
    ]);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent))
        ->and([substr_count($sent['bodies'][0], 'No approval response provided'), substr_count($sent['bodies'][0], 'NOT TODAY')])->toBe([1, 0], heldSeen($sent));
})->with('held formats')->with(['a no with a reason' => [false], 'a yes' => [true]]);

it('runs and sends nothing when an entry of the questions is null', function (string $format): void {
    $step = new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'], 'r1')], [], [heldAsks('apr_1', 'c1'), null]);
    $sent = heldSend($format, [new UserMessage('GO'), $step, heldAnswer('apr_1', true)]);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], $sent['bodies']])->toBe([TypeError::class, []], heldSeen($sent));
})->with('held formats');

it('does not run a new call on a late approval of an earlier question', function (string $format): void {
    $sent = heldSend($format, [
        new UserMessage('GO'), heldAnn(), new UserMessage('GO ON'),
        new AssistantMessage('', [new ToolCall('c2', 'pay', ['to' => 'Bob'], 'r2')], [], [heldAsks('apr_2', 'c2')]), heldAnswer('apr_1', true),
    ]);

    expect($sent['ran'])->toBe([], heldSeen($sent))
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1], heldSeen($sent));
})->with(['anthropic', 'chat', 'responses', 'gemini', 'responses, streamed']);
