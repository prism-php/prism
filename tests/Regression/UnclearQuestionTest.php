<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A stored step can hold more questions than calls. A question whose id is no
 * call's id, but the same as one apart from characters nobody sees at its
 * ends, could mean that call. The call then does not run. Read: which tools
 * ran, and what the request holds.
 */

/**
 * @param  array<int, mixed>  $messages
 * @return array{code: ?string, ran: list<string>, bodies: list<string>, stored: array<int, mixed>}
 */
function unclearSend(string $format, bool $stream, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $bodies = $ran = $stored = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $stream) {
        $bodies[] = (string) $request->body();

        return Http::response(unclearReply($format, $stream), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $send = Tool::as('send')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "send did {$to}";
    });

    try {
        $request = Prism::text()->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withMaxSteps(3)->withMessages($messages)->withTools([$send]);

        if ($stream) {
            iterator_count($request->asStream());
        } else {
            $stored = $request->asText()->messages->all();
        }
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies, 'stored' => $stored];
}

/** @return array<string, mixed>|string */
function unclearReply(string $format, bool $stream): array|string
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));

    if ($format === 'ollama') {
        return json_encode(['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => 'DONE'], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
    }

    if ($format === 'gemini' || $format === 'vertex') {
        $data = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'DONE']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];

        return $stream ? 'data: '.json_encode($data)."\n\n" : $data;
    }

    if ($format === 'chat') {
        $says = ['role' => 'assistant', 'content' => 'DONE'];
        $count = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];

        return $stream
            ? 'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $says, 'finish_reason' => null]]])."\n\ndata: ".json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => 'stop']], 'usage' => $count])."\n\ndata: [DONE]\n\n"
            : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => $says, 'finish_reason' => 'stop']], 'usage' => $count];
    }

    if ($format === 'anthropic') {
        return $stream ? $sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'DONE']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]) : ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'DONE']], 'stop_reason' => 'end_turn', 'usage' => $usage];
    }

    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]]], 'usage' => $usage];

    return $stream ? $sse([
        ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE'],
        ['type' => 'response.completed', 'response' => $response],
    ]) : $response;
}

/**
 * By name: the ids of the calls, the questions with their answers (true, false
 * or null for none, and a reason), who is sent to, and what the model reads
 * with how often. The first call sends to Ann, the next one to Bob.
 *
 * @return array<string, array{list<string>, list<array{0: string, 1: ?bool, 2?: string}>, list<string>, array<string, int>}>
 */
function unclearRows(string $id): array
{
    $unclear = 'Not run: this call has more than one question, so it is not clear which answer belongs to it.';
    $namesNoCall = 'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.';
    $unseen = "\u{200B}";

    return [
        // Another question could mean the call.
        'yes, and no with a reason after a space' => [[$id], [[$id, true], ["{$id} ", false, 'WRONG PERSON']], [], ['WRONG PERSON' => 1]],
        'yes, and no with a reason after an unseen character' => [[$id], [[$id, true], [$id.$unseen, false, 'WRONG PERSON']], [], ['WRONG PERSON' => 1]],
        'no with a reason first, then yes' => [[$id], [["{$id} ", false, 'WRONG PERSON'], [$id, true]], [], ['WRONG PERSON' => 1]],
        'yes, and no without a reason' => [[$id], [[$id, true], ["{$id} ", false]], [], [$unclear => 1]],
        'no without a reason first, then yes' => [[$id], [[$unseen.$id, false], [$id, true]], [], [$unclear => 1]],
        'yes twice' => [[$id], [[$id, true], ["{$id} ", true]], [], [$unclear => 1]],
        'yes, and no answer' => [[$id], [[$id, true], ["{$id} ", null]], [], [$unclear => 1]],
        'no answer, and yes' => [[$id], [[$id, null], ["{$id} ", true]], [], [$unclear => 1]],
        'no answer, and no with a reason' => [[$id], [[$id, null], ["{$id} ", false, 'WRONG PERSON']], [], ['WRONG PERSON' => 1]],
        // A question without an id that names no call could mean every call of its step.
        'only one of two calls has two questions' => [[$id, 'c2'], [[$id, true], ["{$id} ", false], ['c2', true]], $id === '' ? [] : ['Bob'], $id === '' ? [$unclear => 2] : [$unclear => 1, 'send did Bob' => 1]],
        'yes, and no with an empty reason' => [[$id], [[$id, true], ["{$id} ", false, '']], [], [$unclear => 1]],
        'yes, and two times no with different reasons' => [[$id], [[$id, true], ["{$id} ", false, 'WRONG PERSON'], [$id.$unseen, false, 'TOO LATE']], [], ['WRONG PERSON; TOO LATE' => 1]],
        'yes, and two times no with the same reason' => [[$id], [[$id, true], ["{$id} ", false, 'WRONG PERSON'], [$id.$unseen, false, 'WRONG PERSON']], [], ['WRONG PERSON' => 1]],
        'the same id asked twice, and a second call' => [[$id, 'c2'], [[$id, true], [$id, false], ['c2', true]], [], [$unclear => 1, 'Tool call was not run because another call in this step has the same id' => 1]],
        // The call's own answer is a no, or the call has no question of its own.
        'no without a reason, and no with one' => [[$id], [[$id, false], ["{$id} ", false, 'WRONG PERSON']], [], ['WRONG PERSON' => 1]],
        'no with a reason, and no with another one' => [[$id], [[$id, false, 'TOO LATE'], ["{$id} ", false, 'WRONG PERSON']], [], ['TOO LATE; WRONG PERSON' => 1]],
        'no with a reason, and yes' => [[$id], [[$id, false, 'WRONG PERSON'], ["{$id} ", true]], [], ['WRONG PERSON' => 1]],
        'no without a reason, and yes' => [[$id], [[$id, false], ["{$id} ", true]], [], ['User denied tool execution' => 1]],
        'only a question that is no call\'s, yes' => [[$id], [["{$id} ", true]], [], ['No approval response provided' => 1]],
        'the same id asked twice, yes and no' => [[$id], [[$id, true], [$id, false]], [], [$unclear => 1]],
        'the same id asked twice, yes, and no with a reason' => [[$id], [[$id, true], [$id, false, 'WRONG PERSON']], [], ['WRONG PERSON' => 1]],
        'the same id asked twice, yes twice' => [[$id], [[$id, true], [$id, true]], [], [$unclear => 1]],
        // A question that names no call could be about any of them.
        'yes, and no for an id that is like none' => [[$id], [[$id, true], ['x9', false]], [], [$namesNoCall => 1]],
        // Every other call runs by its own answer.
        'one question, yes' => [[$id], [[$id, true]], ['Ann'], ['send did Ann' => 1]],
        ...($id === '' ? [
            'two calls, a question for each, yes twice' => [['', ' '], [['', true], [' ', true]], ['Ann', 'Bob'], ['send did Ann' => 1, 'send did Bob' => 1]],
            'two calls, a question for each, yes and no' => [['', ' '], [['', true], [' ', false, 'WRONG PERSON']], ['Ann'], ['send did Ann' => 1, 'WRONG PERSON' => 1]],
            'two calls, a question for each and one more' => [['', ' '], [['', true], [' ', true], [$unseen, null]], [], [$unclear => 2]],
        ] : [
            'two calls, a question for each, yes twice' => [[$id, 'c2'], [[$id, true], ['c2', true]], ['Ann', 'Bob'], ['send did Ann' => 1, 'send did Bob' => 1]],
            'two calls, a question for each, yes and no' => [[$id, 'c2'], [[$id, true], ['c2', false, 'WRONG PERSON']], ['Ann'], ['send did Ann' => 1, 'WRONG PERSON' => 1]],
            'yes, and no for an id that is not UTF-8' => [[$id], [[$id, true], ["{$id}\xFF", false]], [], [$namesNoCall => 1]],
        ]),
    ];
}

/** @return list<object> */
function unclearChat(string $format, string $id, string $row): array
{
    [$ids, $questions] = unclearRows($id)[$row];
    $calls = $asked = $answers = [];

    foreach ($ids as $at => $one) {
        $calls[] = new ToolCall($one, 'send', ['to' => ['Ann', 'Bob'][$at]], $format === 'responses' ? "call_{$at}" : null);
    }

    foreach ($questions as $at => $question) {
        $asked[] = new ToolApprovalRequest("apr_{$at}", $question[0], ToolApprovalRequest::ARGUMENTS_AS_SENT);

        if ($question[1] !== null) {
            $answers[] = new ToolApprovalResponse("apr_{$at}", $question[1], $question[2] ?? null);
        }
    }

    return [new UserMessage('GO'), new AssistantMessage('', $calls, [], $asked), new ToolResultMessage([], $answers)];
}

function unclearWrites(string $format, bool $stream, string $row, array $sent): void
{
    if (getenv('KIT') === '1') {
        file_put_contents((string) getenv('KIT_ROWS'), json_encode(['format' => $format, 'stream' => $stream, 'row' => $row, 'ran' => $sent['ran'], 'code' => $sent['code'], 'requests' => count($sent['bodies']), 'first_body' => $sent['bodies'][0] ?? null], JSON_INVALID_UTF8_SUBSTITUTE)."\n", FILE_APPEND);
    }
}

/** @return array<string, array{string, bool, string, string}> */
function unclearCells(): array
{
    $cells = [];

    foreach (['c1' => ['chat', 'anthropic', 'responses', 'gemini', 'vertex', 'ollama'], '' => ['gemini', 'vertex', 'ollama']] as $id => $formats) {
        foreach ($formats as $format) {
            foreach (['whole' => false, 'streamed' => true] as $way => $stream) {
                foreach (array_keys(unclearRows($id)) as $row) {
                    $cells[$format.' '.$way.', '.($id === '' ? 'an empty id' : 'an id').', '.$row] = [$format, $stream, $id, $row];
                }
            }
        }
    }

    return $cells;
}

// The kit runs these first, on every version: one question with a yes runs its call.
it('runs a call with one question', function (string $format, bool $stream): void {
    $sent = unclearSend($format, $stream, unclearChat($format, 'c1', 'one question, yes'));
    unclearWrites($format, $stream, 'plain', $sent);

    expect($sent['ran'])->toBe(['Ann'], 'not exactly the approved call')->and($sent['code'])->toBeNull('refused')->and($sent['bodies'])->toHaveCount(1);
})->with(['chat', 'anthropic', 'responses', 'gemini', 'vertex', 'ollama'])->with(['whole' => [false], 'streamed' => [true]]);

it('runs a call only when no other question could mean it', function (string $format, bool $stream, string $id, string $row): void {
    [, , $ran, $reads] = unclearRows($id)[$row];
    $sent = unclearSend($format, $stream, unclearChat($format, $id, $row));
    unclearWrites($format, $stream, ($id === '' ? 'empty id, ' : 'id, ').$row, $sent);

    expect($sent['ran'])->toBe($ran, 'not exactly the calls that may run')
        ->and($sent['code'])->toBeNull('refused')
        ->and($sent['bodies'])->toHaveCount(1);

    foreach ($reads as $text => $times) {
        expect(substr_count($sent['bodies'][0], $text))->toBe($times, 'the model reads another text');
    }
})->with(unclearCells());

// Two earlier calls whose ids differ by a space, and results that name one of
// them by each of their two ids.
it('runs no unclear call behind results of two calls each, and refuses an approved one', function (bool $stream, array $questions, ?string $code, array $reads): void {
    $calls = [new ToolCall('a1', 'send', ['to' => 'Cid'], 'r1'), new ToolCall('a1 ', 'send', ['to' => 'Dan'], 'r2')];
    $results = [new ToolResult('a1', 'send', ['to' => 'Cid'], 'OLD 1', 'r2'), new ToolResult('a1 ', 'send', ['to' => 'Dan'], 'OLD 2', 'r1')];
    $asked = $answers = [];

    foreach ($questions as $at => [$id, $yes, $reason]) {
        $asked[] = new ToolApprovalRequest("apr_{$at}", $id, ToolApprovalRequest::ARGUMENTS_AS_SENT);
        $answers[] = new ToolApprovalResponse("apr_{$at}", $yes, $reason);
    }

    $sent = unclearSend('responses', $stream, [
        new UserMessage('GO'), new AssistantMessage('', $calls), new ToolResultMessage($results), new UserMessage('NEXT'),
        new AssistantMessage('', [new ToolCall('c1', 'send', ['to' => 'Ann'], 'call_0')], [], $asked), new ToolResultMessage([], $answers),
    ]);
    unclearWrites('responses', $stream, 'id, after a result that names two calls, '.json_encode($questions), $sent);

    expect($sent['ran'])->toBe([], 'not exactly the calls that may run')
        ->and($sent['code'])->toBe($code)
        ->and($sent['bodies'])->toHaveCount($code === null ? 1 : 0);

    foreach ($reads as $text) {
        expect(substr_count($sent['bodies'][0], (string) $text))->toBe(1, 'the model reads another text');
    }
})->with(['whole' => [false], 'streamed' => [true]])->with([
    'yes twice' => [[['c1', true, null], ['c1 ', true, null]], null, ['Not run: this call has more than one question, so it is not clear which answer belongs to it.']],
    'no with a reason, and yes' => [[['c1', false, 'WRONG PERSON'], ['c1 ', true, null]], null, ['WRONG PERSON']],
    'one question, yes' => [[['c1', true, null]], 'invalid_tool_call_id', []],
]);

it('does not run the call in the next send either', function (string $format, string $id): void {
    $first = unclearSend($format, false, unclearChat($format, $id, 'yes, and no with a reason after a space'));
    $next = unclearSend($format, false, [...$first['stored'], new UserMessage('NEXT')]);
    unclearWrites($format, false, ($id === '' ? 'empty id, ' : 'id, ').'sent again', $next);

    expect([...$first['ran'], ...$next['ran']])->toBe([], 'the call ran')
        ->and($next['code'])->toBeNull('refused')
        ->and($next['bodies'])->toHaveCount(1)
        ->and(substr_count($next['bodies'][0], 'WRONG PERSON'))->toBe(1, 'the model reads another text');
})->with([
    'chat, an id' => ['chat', 'c1'], 'anthropic, an id' => ['anthropic', 'c1'], 'responses, an id' => ['responses', 'c1'], 'gemini, an id' => ['gemini', 'c1'], 'vertex, an id' => ['vertex', 'c1'], 'ollama, an id' => ['ollama', 'c1'],
    'gemini, an empty id' => ['gemini', ''], 'vertex, an empty id' => ['vertex', ''], 'ollama, an empty id' => ['ollama', ''],
]);

it('does not run a call whose stored step holds no question, and does not read the reason of a no', function (string $format, bool $stream): void {
    $sent = unclearSend($format, $stream, [
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('c1', 'send', ['to' => 'Ann'], $format === 'responses' ? 'call_0' : null)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_0', false, 'WRONG PERSON')]),
    ]);
    unclearWrites($format, $stream, 'no question stored', $sent);

    expect($sent['ran'])->toBe([], 'the call ran')
        ->and($sent['code'])->toBeNull('refused')
        ->and($sent['bodies'])->toHaveCount(1)
        ->and([substr_count($sent['bodies'][0], 'No approval response provided'), substr_count($sent['bodies'][0], 'WRONG PERSON')])->toBe([1, 0], 'the model reads another text');
})->with(['chat', 'anthropic', 'responses', 'gemini', 'vertex', 'ollama'])->with(['whole' => [false], 'streamed' => [true]]);
