<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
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

/*
 * Bob's payment was asked for in an earlier step and is asked for again under
 * the same id. After that the person says no to the first question and yes to
 * the second. The no stops the later call. It is passed over only where the
 * first question was answered before the later step and the first call has a
 * result of its own, or where that result is this same no, already carried out.
 * Read: who was paid, that one request went out, and that nothing failed.
 */

const EARLIER_NO_REPLACED = 'Tool call was not run because a later step replaced it';

/** @return array{ran: list<string>, sent: int, error: ?string, stored: list<object>} */
function earlierNoSend(string $format, string $mode, array $messages): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', 'responses');
    $text = '{"said":"OK"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => $usage];
    $reply = match ($format) {
        'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => $usage],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        default => $response,
    };
    $events = $format === 'gemini' ? [$reply] : [['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text], ['type' => 'response.completed', 'response' => $response]];
    $body = $mode === 'stream' ? implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)) : $reply;
    $ran = $stored = [];
    $sent = 0;
    $error = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$sent, $body, $mode) {
        $sent++;

        return Http::response($body, 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $refund = Tool::as('refund')->for('r')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = "refund {$to}";

        return "REFUNDED {$to}";
    });
    $look = Tool::as('look')->for('l')->withStringParameter('to', 'to')->using(function (string $to) use (&$ran): string {
        $ran[] = "look {$to}";

        return "SEEN {$to}";
    });
    $request = $mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('answer', 'a', [new StringSchema('said', 's')], ['said'])) : Prism::text();
    $request = $request->using($format === 'responses' ? 'openai' : $format, 'm')->withTools([$pay, $refund, $look])->withMaxSteps(3)->withMessages($messages);

    try {
        match ($mode) {
            'text' => $stored = $request->asText()->messages->values()->all(),
            'structured' => $request->asStructured(),
            'stream' => iterator_count($request->asStream()),
        };
    } catch (Throwable $thrown) {
        $error = $thrown::class.': '.$thrown->getMessage();
    }

    return ['ran' => $ran, 'sent' => $sent, 'error' => $error, 'stored' => $stored];
}

/** The result of a payment, by its two ids and whom it pays. @param  array{0: string, 1: ?string, 2: string}  $call */
function earlierNoResult(array $call, ?array $arguments = null, ?string $text = null): ToolResult
{
    return new ToolResult($call[0], 'pay', $arguments ?? ['to' => $call[2]], $text ?? "DONE {$call[2]}", $call[1]);
}

/**
 * A step: its payments, each with its question, and behind it the results and
 * the answers. A call with a fourth entry is of that tool, and a fifth one is
 * the approval id of its question.
 *
 * @param  list<array{0: string, 1: ?string, 2: string, 3?: string, 4?: string}>  $calls
 * @param  list<ToolResult>  $results
 * @param  array<string, bool>  $answers  by approval id
 * @return list<object>
 */
function earlierNoStep(array $calls, array $results = [], array $answers = []): array
{
    $step = new AssistantMessage(
        '',
        array_map(fn (array $call): ToolCall => new ToolCall($call[0], $call[3] ?? 'pay', ['to' => $call[2]], $call[1]), $calls),
        [],
        array_map(fn (array $call): ToolApprovalRequest => new ToolApprovalRequest($call[4] ?? "apr_{$call[2]}", $call[0], ToolApprovalRequest::ARGUMENTS_AS_SENT), $calls),
    );
    $given = array_map(fn (string $id, bool $yes): ToolApprovalResponse => new ToolApprovalResponse($id, $yes), array_keys($answers), array_values($answers));

    return $results === [] && $given === [] ? [$step] : [$step, new ToolResultMessage($results, $given)];
}

/** The later step with Bob's payment and its yes, and before that yes the late answers. @param  list<ToolApprovalResponse>  $late  @return list<object> */
function earlierNoLater(array $late, string $id = 'a'): array
{
    return [
        new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => 'Bob'], 'c2')], [], [new ToolApprovalRequest('apr_again', $id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [...$late, new ToolApprovalResponse('apr_again', true)]),
    ];
}

/** @return array<string, list<array{string, string}>> the formats and ways; only where results pair by name one step can hold an id twice */
function earlierNoWays(): array
{
    $byName = [['gemini', 'text'], ['gemini', 'structured'], ['gemini', 'stream']];

    return [
        'by name' => $byName,
        'every' => [...$byName, ['responses', 'text'], ['responses', 'structured'], ['responses', 'stream'], ['anthropic', 'text']],
        'one id' => [...$byName, ['anthropic', 'text']],
        'some' => [['gemini', 'structured'], ['responses', 'stream'], ['anthropic', 'text']],
    ];
}

/**
 * Conversations in which the late no holds the later call. Each stands here a
 * second time without the no, and then Bob is paid.
 *
 * @return array<string, array{string, string, list<object>, list<ToolApprovalResponse>, list<string>, string}> the format, the way, the earlier steps, the late answers, who is paid, and the id of the later call
 */
function earlierNoHeldRows(): array
{
    [$ann, $bob, $eve] = [['a', 'c0', 'Ann'], ['a', 'c1', 'Bob'], ['b', 'c9', 'Eve']];
    [$annOneId, $bobOneId] = [['a', null, 'Ann'], ['a', null, 'Bob']];
    [$twin, $twinOneId] = [['a', 'c3', 'Bob', 'pay', 'apr_Twin'], ['a', null, 'Bob', 'pay', 'apr_Twin']];
    ['by name' => $byName, 'every' => $every, 'one id' => $oneId, 'some' => $some] = earlierNoWays();
    $yes = ['apr_Bob' => true];
    $bothYes = ['apr_Bob' => true, 'apr_Twin' => true];
    $rows = $cases = [];

    foreach (['the name of the tool as the id' => 'pay', 'an empty id' => ''] as $kind => $id) {
        $cases["the other call of the step has a result, {$kind}"] = [$byName, earlierNoStep([[$id, 'c0', 'Ann'], [$id, 'c1', 'Bob']], [earlierNoResult([$id, 'c0', 'Ann'])]), $id];
        $cases["the other call of the step has a result, one id each, {$kind}"] = [$byName, earlierNoStep([[$id, null, 'Ann'], [$id, null, 'Bob']], [earlierNoResult([$id, null, 'Ann'])]), $id];
    }

    foreach ([
        'No approval response provided',
        EARLIER_NO_REPLACED,
        'Tool call was not run because another call in this step has the same id',
        'Not run: this call has more than one question, so it is not clear which answer belongs to it.',
        'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.',
        'Not approved: the stored answer was not a clear yes.',
        'Tool call has no stored result, it may have run',
        'Tool call was interrupted, it may have run',
    ] as $text) {
        $cases["nobody answered before, and stored is: {$text}"] = [$some, earlierNoStep([$bob], [earlierNoResult($bob, null, $text)])];
        $cases["a yes before, and stored is: {$text}"] = [$some, earlierNoStep([$bob], [earlierNoResult($bob, null, $text)], $yes)];
    }

    $cases += [
        // The result behind the earlier step is of another call, or can be.
        'the other call of the step has a result' => [$byName, earlierNoStep([$ann, $bob], [earlierNoResult($ann)])],
        'the other call of the step has a result, one id each' => [$byName, earlierNoStep([$annOneId, $bobOneId], [earlierNoResult($annOneId)])],
        'a result can be of either call of the step' => [$byName, earlierNoStep([$annOneId, $bobOneId], [earlierNoResult($annOneId, [])])],
        'the result is a further one of the step before' => [$every, [...earlierNoStep([$ann], [earlierNoResult($ann)]), ...earlierNoStep([$bob], [earlierNoResult($ann)])]],
        'the result has the id of his call and the second id of the one beside it' => [[['responses', 'text'], ['responses', 'structured'], ['responses', 'stream'], ['anthropic', 'text']], earlierNoStep([$bob, $eve], [earlierNoResult(['a', 'c9', 'Bob'])])],
        'the result is of the step before, one id each' => [$oneId, [...earlierNoStep([$annOneId]), ...earlierNoStep([$bobOneId], [earlierNoResult($annOneId)])]],
        'the result is of the step before, which has both ids too' => [$every, [...earlierNoStep([['a', 'c1', 'Ann']]), ...earlierNoStep([$bob], [earlierNoResult(['a', 'c1', 'Ann'])])]],
        'the same call in two steps and one result, one id each' => [$oneId, [...earlierNoStep([$twinOneId]), ...earlierNoStep([$bobOneId], [earlierNoResult($bobOneId)])]],
        // His own result, but nobody answered before the later step.
        'his own result, and nobody answered before' => [$every, earlierNoStep([$bob], [earlierNoResult($bob)])],
        'his result is a denial with a reason that this no does not have' => [$every, earlierNoStep([$bob], [earlierNoResult($bob, null, 'Too much')])],
        'the answer before is of another question with the same approval id' => [$every, [...earlierNoStep([['x', 'c7', 'Eve', 'pay', 'apr_Bob']], [earlierNoResult(['x', 'c7', 'Eve'])], $yes), ...earlierNoStep([$bob], [earlierNoResult($bob)])]],
        // A yes before the later step, but no result of his own.
        'a yes before, and the result has one id and stands behind a step that uses it again' => [$oneId, [...earlierNoStep([$bobOneId], [], $yes), ...earlierNoStep([$annOneId], [earlierNoResult($bobOneId)])]],
        'a yes before, and the result stands before the step' => [$every, [new ToolResultMessage([earlierNoResult($bob)]), ...earlierNoStep([$bob], [], $yes)]],
        'a yes before, and the result has no arguments' => [$every, earlierNoStep([$bob], [earlierNoResult($bob, [])], $yes)],
        'a yes before, and the result has other arguments' => [$every, earlierNoStep([$bob], [earlierNoResult($bob, ['to' => 'Ann'])], $yes)],
        'a yes to two calls alike, and one result' => [$byName, earlierNoStep([$bob, $twin], [earlierNoResult($bob)], $bothYes)],
        'a yes to two calls alike, and one result, one id each' => [$byName, earlierNoStep([$bobOneId, $twinOneId], [earlierNoResult($bobOneId)], $bothYes)],
        'a yes to two calls alike, and two results, one id each' => [$byName, earlierNoStep([$bobOneId, $twinOneId], [earlierNoResult($bobOneId), earlierNoResult($bobOneId)], $bothYes)],
        // An app can close an old question with the text that Prism stored.
        'the reason of the no is the stored text that a later step came' => [$every, earlierNoStep([$bob], [earlierNoResult($bob, null, EARLIER_NO_REPLACED)]), 'a', EARLIER_NO_REPLACED],
    ];

    foreach ($cases as $name => $case) {
        [$ways, $steps, $id, $reason] = $case + [2 => 'a', 3 => null];

        foreach ($ways as [$format, $mode]) {
            $rows["{$format} {$mode}, {$name}"] = [$format, $mode, $steps, [new ToolApprovalResponse('apr_Bob', false, $reason)], [], $id];
            $rows["{$format} {$mode}, without the no: {$name}"] = [$format, $mode, $steps, [], ['Bob'], $id];
        }
    }

    return $rows;
}

/** Conversations in which Bob is paid. @return array<string, array{string, string, list<object>, list<ToolApprovalResponse>, list<string>, string}> as above */
function earlierNoPaidRows(): array
{
    [$ann, $bob, $eve] = [['a', 'c0', 'Ann'], ['a', 'c1', 'Bob'], ['b', 'c9', 'Eve']];
    [$annOneId, $bobOneId, $eveOneId] = [['a', null, 'Ann'], ['a', null, 'Bob'], ['b', null, 'Eve']];
    ['by name' => $byName, 'every' => $every, 'one id' => $oneId] = earlierNoWays();
    $no = [new ToolApprovalResponse('apr_Bob', false)];
    $yes = ['apr_Bob' => true];
    $rows = [];

    foreach ([
        'one question and one yes' => [$every, [], []],
        'the same call in three steps, each with its yes and its result' => [$every, [...earlierNoStep([$bob], [earlierNoResult($bob)], $yes), ...earlierNoStep([['a', 'c3', 'Bob', 'pay', 'apr_Second']], [earlierNoResult(['a', 'c3', 'Bob'])], ['apr_Second' => true])], []],
        'a no directly behind the earlier step' => [$every, earlierNoStep([$bob], [], ['apr_Bob' => false]), []],
        'a yes and his result before, then a late no' => [$every, earlierNoStep([$bob], [earlierNoResult($bob)], $yes), $no],
        'a no and its result before, then a second no' => [$every, earlierNoStep([$bob], [earlierNoResult($bob, null, 'User denied tool execution')], ['apr_Bob' => false]), $no],
        'a late no to a call with another id' => [$every, earlierNoStep([['b1', 'c1', 'Bob']]), $no],
        'a late no to a call of another tool' => [$every, earlierNoStep([['a', 'c1', 'Bob', 'refund']]), $no],
        'a late no to a call with other arguments' => [$every, earlierNoStep([['a', 'c1', 'Ann']]), [new ToolApprovalResponse('apr_Ann', false)]],
        'a late yes, and no result' => [$every, earlierNoStep([$bob]), [new ToolApprovalResponse('apr_Bob', true)]],
        'a late yes, and his result' => [$every, earlierNoStep([$bob], [earlierNoResult($bob)]), [new ToolApprovalResponse('apr_Bob', true)]],
        'a yes before, and his call and the one beside it have their results' => [$every, earlierNoStep([$bob, $eve], [earlierNoResult($bob), earlierNoResult($eve)], $yes), $no],
        'a yes before, and both calls under the id have their result' => [$byName, earlierNoStep([$ann, $bob], [earlierNoResult($ann), earlierNoResult($bob)], $yes), $no],
        'a yes before, and both calls under the id have their result, one id each' => [$byName, earlierNoStep([$annOneId, $bobOneId], [earlierNoResult($annOneId), earlierNoResult($bobOneId)], $yes), $no],
        // Stored behind a later step, but it can only be his result: it is sent beside his call.
        'a yes before, and his result with both ids behind a step that uses the id again' => [$every, $again = [...earlierNoStep([$bob], [], $yes), ...earlierNoStep([$ann], [earlierNoResult($bob), earlierNoResult($ann)])], $no],
        'without the no: his result with both ids behind a step that uses the id again' => [$every, $again, []],
        'a yes before, and his result with both ids behind a step with another id' => [$every, $other = [...earlierNoStep([$bob], [], $yes), ...earlierNoStep([$eve], [earlierNoResult($bob), earlierNoResult($eve)])], $no],
        'without the no: his result with both ids behind a step with another id' => [$every, $other, []],
        'a yes before, and his result with one id behind a step with another id' => [$oneId, $single = [...earlierNoStep([$bobOneId], [], $yes), ...earlierNoStep([$eveOneId], [earlierNoResult($bobOneId), earlierNoResult($eveOneId)])], $no],
        'without the no: his result with one id behind a step with another id' => [$oneId, $single, []],
    ] as $name => [$ways, $steps, $late]) {
        foreach ($ways as [$format, $mode]) {
            $rows["{$format} {$mode}, {$name}"] = [$format, $mode, $steps, $late, ['Bob'], 'a'];
        }
    }

    return $rows;
}

it('starts the later call on its yes only where no late denial of the earlier question stops it', function (string $format, string $mode, array $steps, array $late, array $paid, string $id): void {
    $sent = earlierNoSend($format, $mode, [new UserMessage('GO'), ...$steps, ...earlierNoLater($late, $id)]);

    expect([$sent['ran'], $sent['sent'], $sent['error']])->toBe([$paid, 1, null]);

    if ($mode === 'text') {
        $next = earlierNoSend($format, $mode, [...$sent['stored'], new UserMessage('NEXT')]);

        expect($next['ran'])->toBe([], (string) $next['error']);
    }
})->with([...earlierNoHeldRows(), ...earlierNoPaidRows()]);

// Such an app sends every decision again at the end, also a no that was carried
// out long ago. Each later question has its own yes.
it('starts the call on each new yes where an app stores all its decisions together at the end', function (string $format, string $mode, ?string $reason): void {
    $denied = $reason ?? 'User denied tool execution';
    $asks = fn (int $n): AssistantMessage => earlierNoStep([['a', "c{$n}", 'Bob', 'pay', "apr_{$n}"]])[0];
    $chat = [new UserMessage('GO'), $asks(0), new ToolResultMessage([earlierNoResult(['a', 'c0', 'Bob'], null, $denied)])];
    $decisions = [new ToolApprovalResponse('apr_0', false, $reason)];

    foreach ([1, 2, 3] as $n) {
        $chat[] = $asks($n);
        $decisions[] = new ToolApprovalResponse("apr_{$n}", true);
        $sent = earlierNoSend($format, $mode, [...$chat, new ToolResultMessage([], $decisions)]);

        expect([$sent['ran'], $sent['sent'], $sent['error']])->toBe([['Bob'], 1, null]);

        if ($mode === 'text') {
            $results = array_merge([], ...array_map(fn (object $message): array => $message instanceof ToolResultMessage ? $message->toolResults : [], $sent['stored']));
            $first = array_values(array_filter($results, fn (ToolResult $result): bool => $result->toolCallResultId === 'c0'));

            expect(array_map(fn (ToolResult $result): mixed => $result->result, $first))->toBe([$denied]);
        }

        $chat[] = new ToolResultMessage([earlierNoResult(['a', "c{$n}", 'Bob'], null, 'PAID Bob')]);
    }
})->with(earlierNoWays()['every'])->with(['with a reason' => ['Not today'], 'with the standard text' => [null]]);

// Two calls with nearly the same id share one result here, and the results of
// the payments stand behind later steps. The conversation is refused only while
// an approved call waits, and the late no holds that call while it stands apart
// from its result. Beside its call the result counts: with a yes before it the
// no is passed over and Bob is paid.
it('reads the late no with each result beside its call', function (string $format, string $mode, array $answers, array $paid): void {
    $sent = earlierNoSend($format, $mode, [
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('z', 'look', ['to' => 'Ann'], 'k1'), new ToolCall('z ', 'look', ['to' => 'Eve'], 'k2')]),
        new ToolResultMessage([new ToolResult('z', 'look', ['to' => 'Ann'], 'SEEN Ann', 'k2')]),
        ...earlierNoStep([['a', 'c0', 'Ann']]),
        ...earlierNoStep([['a', 'c1', 'Bob']], [earlierNoResult(['a', 'c0', 'Ann'])], $answers),
        ...earlierNoStep([['a', 'c5', 'Eve']], [earlierNoResult(['a', 'c1', 'Bob']), earlierNoResult(['a', 'c5', 'Eve'])]),
        ...earlierNoLater([new ToolApprovalResponse('apr_Bob', false)]),
    ]);

    expect([$sent['ran'], $sent['sent'], $sent['error']])->toBe([$paid, 1, null]);
})->with(earlierNoWays()['by name'])->with([
    'a yes before' => [['apr_Bob' => true], ['Bob']],
    'nobody answered before' => [[], []],
]);
