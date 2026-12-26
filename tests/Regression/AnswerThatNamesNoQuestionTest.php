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

// A stored answer that says neither yes nor no, under an id that no question
// before it has, stops the waiting calls of its step, like an answer that
// cannot be read. A clear yes or no for another question does not.

const NO_QUESTION_UNCLEAR = 'Not approved: the stored answer was not a clear yes.';

/** A reply in text, whole or streamed. */
function noQuestionReply(string $format, bool $stream): string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'gemini') {
        $body = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'DONE']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];

        return $stream ? $sse([$body]) : (string) json_encode($body);
    }

    if ($format === 'chat') {
        $chunk = fn (array $choice): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
        $said = ['role' => 'assistant', 'content' => 'DONE'];

        return $stream
            ? $sse([$chunk(['delta' => $said, 'finish_reason' => null]), $chunk(['delta' => (object) [], 'finish_reason' => 'stop'])])."data: [DONE]\n\n"
            : (string) json_encode($chunk(['message' => $said, 'finish_reason' => 'stop']));
    }

    if ($format === 'responses') {
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]]], 'usage' => $usage];

        return $stream ? $sse([
            ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE'],
            ['type' => 'response.completed', 'response' => $response],
        ]) : (string) json_encode($response);
    }

    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage];

    return $stream ? $sse([
        ['type' => 'message_start', 'message' => $message],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'DONE']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]) : (string) json_encode([...$message, 'content' => [['type' => 'text', 'text' => 'DONE']], 'stop_reason' => 'end_turn']);
}

/** @return list<string> every text the model reads as the result of a call */
function noQuestionRead(array $body): array
{
    $read = [];

    foreach ($body['messages'] ?? $body['input'] ?? $body['contents'] as $message) {
        foreach ([$message, ...($message['parts'] ?? []), ...(is_array($message['content'] ?? null) ? $message['content'] : [])] as $part) {
            $type = $part['type'] ?? null;
            $text = match (true) {
                isset($part['functionResponse']) => json_decode((string) $part['functionResponse']['response']['content'], true),
                $type === 'tool_result', ($part['role'] ?? null) === 'tool' => $part['content'],
                $type === 'function_call_output' => $part['output'],
                default => null,
            };

            if ($text !== null) {
                $read[] = $text;
            }
        }
    }

    return $read;
}

function noQuestionCall(string $format, string $id, string $tool): ToolCall
{
    return new ToolCall($id, $tool, ['to' => 'Bob'], $format === 'responses' ? "call_{$id}" : null);
}

/** @param  array<string, string>  $asks  by tool the approval id of its question */
function noQuestionStep(string $format, array $asks): AssistantMessage
{
    return new AssistantMessage(
        '',
        array_map(fn (string $tool): ToolCall => noQuestionCall($format, "id_{$tool}", $tool), array_keys($asks)),
        [],
        array_map(fn (string $tool, string $id): ToolApprovalRequest => new ToolApprovalRequest($id, "id_{$tool}"), array_keys($asks), $asks),
    );
}

/** An earlier step whose one call is answered, with these answers behind its result. @return list<object> */
function noQuestionFinished(string $format, string $approvalId, ToolResultMessage ...$behind): array
{
    $call = noQuestionCall($format, 'id_fee', 'fee');

    return [noQuestionStep($format, ['fee' => $approvalId]), new ToolResultMessage([new ToolResult($call->id, 'fee', $call->arguments(), 'PAID_fee', $call->resultId)]), ...$behind, new UserMessage('NEXT')];
}

/** Called from inside PHP, so a value gets here as from a file without strict types. */
function noQuestionAnswer(string $id, mixed $value): ToolApprovalResponse
{
    return (new ReflectionClass(ToolApprovalResponse::class))->newInstance($id, $value, $value === false ? 'TOO_MUCH' : null);
}

function noQuestionAnswers(ToolApprovalResponse ...$answers): ToolResultMessage
{
    return new ToolResultMessage([], array_values($answers));
}

/**
 * Sends the conversation once.
 *
 * @param  list<object>  $stored
 * @return array{array{ran: list<string>, sent: int, error: bool, read: list<string>}, mixed} what happened, and the response
 */
function noQuestionSend(string $format, string $way, array $stored): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = new ArrayObject;
    $ran = new ArrayObject;
    Http::swap(new Factory);
    Http::fake(function ($request) use ($bodies, $format, $way) {
        $bodies[] = $request->body();

        return Http::response(noQuestionReply($format, $way === 'streamed'), 200, ['Content-Type' => $way === 'streamed' ? 'text/event-stream' : 'application/json']);
    });
    $tools = array_map(fn (string $name) => Tool::as($name)->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($ran, $name): string {
        $ran[] = $name;

        return "RAN_{$name}";
    }), ['pay', 'fee']);
    $request = Prism::text()->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withTools($tools)->withMessages([new UserMessage('GO'), ...$stored]);
    $error = false;
    $response = null;

    try {
        $response = $way === 'streamed' ? iterator_to_array($request->asStream(), false) : $request->asText();
    } catch (Throwable) {
        $error = true;
    }

    return [['ran' => [...$ran], 'sent' => count($bodies), 'error' => $error, 'read' => array_merge([], ...array_map(fn (string $body): array => noQuestionRead(json_decode($body, true)), [...$bodies]))], $response];
}

/** One request goes out, exactly these tools run, and the model reads exactly these texts, one for each call. */
function noQuestionIs(array $seen, array $ran, array $read): void
{
    expect($seen)->toBe(['ran' => $ran, 'sent' => 1, 'error' => false, 'read' => $read], (string) json_encode($seen));
}

/** @param  array<string, array<int, mixed>>  $states  @return array<string, array<int, mixed>> each state in every format, whole and streamed */
function noQuestionRows(array $states, array $formats = ['anthropic', 'responses', 'chat', 'gemini']): array
{
    $rows = [];

    foreach ($formats as $format) {
        foreach (['whole', 'streamed'] as $way) {
            foreach ($states as $name => $state) {
                $rows["{$format}, {$way}, {$name}"] = [$format, $way, ...$state];
            }
        }
    }

    return $rows;
}

it('runs no call beside an answer that is not clear and names no question', function (string $format, string $way, string $id, bool $behind): void {
    $answers = [noQuestionAnswers(noQuestionAnswer('apr_pay', true)), noQuestionAnswers(new ToolApprovalResponse($id, null))];
    [$seen] = noQuestionSend($format, $way, [noQuestionStep($format, ['pay' => 'apr_pay']), ...($behind ? $answers : array_reverse($answers))]);

    noQuestionIs($seen, [], [NO_QUESTION_UNCLEAR]);
})->with(noQuestionRows([
    'cut off, behind the yes' => ['apr_pa', true],
    'cut off, before the yes' => ['apr_pa', false],
    'an entirely different one, behind the yes' => ['7f3a', true],
    'an entirely different one, before the yes' => ['7f3a', false],
    'not valid UTF-8, behind the yes' => ["apr_pay\xFF", true],
    'one that looks like it, before the yes' => ['APR_Pay', false],
]));

it('runs no call when the answer for another agent in its list is not clear', function (string $format, string $way, mixed $value): void {
    [$seen] = noQuestionSend($format, $way, [noQuestionStep($format, ['pay' => 'apr_pay']), noQuestionAnswers(noQuestionAnswer('agent_b_1', $value), noQuestionAnswer('apr_pay', true))]);

    noQuestionIs($seen, [], [NO_QUESTION_UNCLEAR]);
})->with(noQuestionRows(['nothing' => [null], 'the text yes' => ['yes'], 'an empty text' => [''], 'the text false' => ['false'], '2' => [2]]));

it('runs an approved call once beside a clear answer for another agent in its list', function (string $format, string $way, mixed $value): void {
    [$seen] = noQuestionSend($format, $way, [noQuestionStep($format, ['pay' => 'apr_pay']), noQuestionAnswers(noQuestionAnswer('agent_b_1', $value), noQuestionAnswer('apr_pay', true))]);

    noQuestionIs($seen, ['pay'], ['RAN_pay']);
})->with(noQuestionRows(['1' => [1], 'the text 1' => ['1'], '0' => [0], 'the text 0' => ['0']]));

it('runs an approved call once when the other answer belongs to what was before it', function (string $format, string $way, Closure $stored): void {
    [$seen] = noQuestionSend($format, $way, $stored($format));

    noQuestionIs($seen, ['pay'], ['PAID_fee', 'RAN_pay']);
})->with(noQuestionRows([
    'an unclear answer to the earlier question' => [fn (string $format): array => [
        ...noQuestionFinished($format, 'apr_fee'), noQuestionStep($format, ['pay' => 'apr_pay']), noQuestionAnswers(noQuestionAnswer('apr_pay', true)), noQuestionAnswers(new ToolApprovalResponse('apr_fee', null)),
    ]],
    'an unclear answer without a question, stored before its question' => [fn (string $format): array => [
        ...noQuestionFinished($format, 'apr_fee', noQuestionAnswers(new ToolApprovalResponse('agent_b_1', null))), noQuestionStep($format, ['pay' => 'apr_pay']), noQuestionAnswers(noQuestionAnswer('apr_pay', true)),
    ]],
    'a denial under an id that looks like its own, stored before its question' => [fn (string $format): array => [
        ...noQuestionFinished($format, 'apr_fee', noQuestionAnswers(noQuestionAnswer('APR_Pay ', false))), noQuestionStep($format, ['pay' => 'apr_pay']), noQuestionAnswers(noQuestionAnswer('apr_pay', true)),
    ]],
]));

it('reads approval ids that are only digits as texts', function (string $format, string $way, array $asks, array $answers, array $ran, array $read): void {
    [$seen] = noQuestionSend($format, $way, [noQuestionStep($format, $asks), ...array_map(fn (array $answer): ToolResultMessage => noQuestionAnswers(noQuestionAnswer(...$answer)), $answers)]);

    noQuestionIs($seen, $ran, $read);
})->with(noQuestionRows([
    'a denial with a space more' => [['pay' => '5'], [['5', true], ['5 ', false]], [], ['Tool call has no stored result, it may have run. TOO_MUCH']],
    'a denial of the other question' => [['pay' => '5', 'fee' => '6'], [['5', true], ['6', false]], ['pay'], ['RAN_pay', 'TOO_MUCH']],
    'a denial with a space more for the other question' => [['pay' => '5', 'fee' => '6'], [['5', true], ['6 ', false]], ['pay'], ['RAN_pay', 'TOO_MUCH']],
]));

it('hands back one denial that counts for two questions once, also after the next request', function (string $format): void {
    $no = noQuestionAnswer('Apr_Pay', false);
    $stored = [noQuestionStep($format, ['pay' => 'apr_pay', 'fee' => 'APR_PAY']), noQuestionAnswers($no)];

    foreach (['the first request', 'the next one'] as $which) {
        [$seen, $response] = noQuestionSend($format, 'whole', $stored);
        noQuestionIs($seen, [], ['TOO_MUCH', 'TOO_MUCH']);
        $held = array_merge([], ...$response->messages->map(fn (object $message): array => $message instanceof ToolResultMessage ? $message->toolApprovalResponses : [])->all());

        expect($held)->toHaveCount(1, $which)->and($held[0])->toBe($no, $which);

        // Without the first message, which each request puts in front again.
        $stored = [...$response->messages->slice(1)->values()->all(), new UserMessage('NEXT')];
    }
})->with(['anthropic' => ['anthropic'], 'responses' => ['responses'], 'chat' => ['chat'], 'gemini' => ['gemini']]);

/** Two questions about the call 5. The call id of one of them is stored as something else than its text. */
it('runs no call with a second question whose call id is no text', function (string $format, string $way, array $other, bool $otherFirst, array $answers): void {
    $asks = [['approval_id' => 'q1', 'tool_call_id' => '5'], ['approval_id' => 'q2', ...$other]];
    $step = new AssistantMessage('', [noQuestionCall($format, '5', 'pay')], [], array_map(ToolApprovalRequest::fromArray(...), $otherFirst ? array_reverse($asks) : $asks));
    [$seen] = noQuestionSend($format, $way, [$step, noQuestionAnswers(...array_map(fn (array $answer): ToolApprovalResponse => noQuestionAnswer(...$answer), $answers))]);

    // The second question names no call, so the reason of its denial is given to none.
    noQuestionIs($seen, [], [in_array(['q1', false], $answers, true) ? 'TOO_MUCH' : 'Not run: this call has more than one question, so it is not clear which answer belongs to it.']);
})->with(noQuestionRows(['' => []], ['anthropic', 'chat']))->with([
    'a number' => [['tool_call_id' => 5]], 'a float' => [['tool_call_id' => 5.0]], 'nothing' => [['tool_call_id' => null]], 'missing' => [[]], 'a list' => [['tool_call_id' => ['5']]], 'an object' => [['tool_call_id' => (object) ['id' => '5']]],
])->with(['behind the other' => [false], 'before the other' => [true]])->with([
    'yes, and no to the second' => [[['q1', true], ['q2', false]]], 'no to the second, and yes' => [[['q2', false], ['q1', true]]],
    'no, and yes to the second' => [[['q1', false], ['q2', true]]], 'yes twice' => [[['q1', true], ['q2', true]]],
]);

it('runs no new call on a late yes to an earlier question whose approval id was stored as a number', function (string $format, string $way): void {
    $step = fn (string $id, string $tool, mixed $approvalId): AssistantMessage => new AssistantMessage('', [noQuestionCall($format, $id, $tool)], [], [ToolApprovalRequest::fromArray(['approval_id' => $approvalId, 'tool_call_id' => $id])]);
    [$seen] = noQuestionSend($format, $way, [$step('c1', 'fee', 7), $step('c2', 'pay', '7'), noQuestionAnswers(noQuestionAnswer('7', true))]);

    // One text for each of the two calls.
    expect([$seen['ran'], $seen['sent'], $seen['error'], count($seen['read'])])->toBe([[], 1, false, 2], (string) json_encode($seen));
})->with(noQuestionRows(['a late yes' => []]));
