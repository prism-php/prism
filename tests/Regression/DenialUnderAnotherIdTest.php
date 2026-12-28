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

// A stored denial counts for the question whose id its own id looks like: the
// same apart from ASCII case, spaces and characters nobody sees. An approval
// names its question exactly.

const OTHER_ID_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

/** A reply in text, whole or streamed. */
function otherIdReply(string $format, bool $stream): string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'gemini') {
        $body = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];

        return $stream ? $sse([$body]) : (string) json_encode($body);
    }

    if ($format === 'chat') {
        $chunk = fn (array $choice): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
        $said = ['role' => 'assistant', 'content' => $text];

        return $stream
            ? $sse([$chunk(['delta' => $said, 'finish_reason' => null]), $chunk(['delta' => (object) [], 'finish_reason' => 'stop'])])."data: [DONE]\n\n"
            : (string) json_encode($chunk(['message' => $said, 'finish_reason' => 'stop']));
    }

    if ($format === 'responses') {
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => $usage];

        return $stream ? $sse([
            ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
            ['type' => 'response.completed', 'response' => $response],
        ]) : (string) json_encode($response);
    }

    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage];

    return $stream ? $sse([
        ['type' => 'message_start', 'message' => $message],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]) : (string) json_encode([...$message, 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
}

/** @return list<string> every text the model reads as the result of a call */
function otherIdRead(array $body): array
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

function otherIdCall(string $format, string $tool): ToolCall
{
    return new ToolCall("id_{$tool}", $tool, ['to' => 'Bob'], $format === 'responses' ? "call_{$tool}" : null);
}

/** @param  array<string, string>  $asks  by tool the approval id of its question */
function otherIdStep(string $format, array $asks): AssistantMessage
{
    return new AssistantMessage(
        '',
        array_map(fn (string $tool): ToolCall => otherIdCall($format, $tool), array_keys($asks)),
        [],
        array_map(fn (string $tool, string $id): ToolApprovalRequest => new ToolApprovalRequest($id, "id_{$tool}"), array_keys($asks), $asks),
    );
}

/** A step whose one call is answered. @return list<object> */
function otherIdFinished(string $format, string $approvalId): array
{
    $call = otherIdCall($format, 'fee');

    return [otherIdStep($format, ['fee' => $approvalId]), new ToolResultMessage([new ToolResult($call->id, 'fee', $call->arguments(), 'PAID_fee', $call->resultId)]), new UserMessage('NEXT')];
}

function otherIdYes(string $id = 'apr_pay'): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse($id, true)]);
}

function otherIdNo(string $id): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse($id, false, 'TOO_MUCH')]);
}

/**
 * Sends the conversation once.
 *
 * @param  list<object>  $stored
 * @return array{array{ran: int, sent: int, error: bool, read: list<string>}, mixed} what happened, and the response
 */
function otherIdSend(string $format, string $way, array $stored): array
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

        return Http::response(otherIdReply($format, $way === 'streamed'), 200, ['Content-Type' => $way === 'streamed' ? 'text/event-stream' : 'application/json']);
    });
    $tools = array_map(fn (string $name) => Tool::as($name)->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($ran, $name): string {
        $ran[] = $to;

        return "RAN_{$name}";
    }), ['pay', 'fee']);
    $request = $way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text();
    $request->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withTools($tools)->withMessages([new UserMessage('GO'), ...$stored]);
    $error = false;
    $response = null;

    try {
        $response = match ($way) {
            'whole' => $request->asText(),
            'streamed' => iterator_to_array($request->asStream(), false),
            'structured' => $request->asStructured(),
        };
    } catch (Throwable) {
        $error = true;
    }

    return [['ran' => count($ran), 'sent' => count($bodies), 'error' => $error, 'read' => array_merge([], ...array_map(fn (string $body): array => otherIdRead(json_decode($body, true)), [...$bodies]))], $response];
}

/** One request goes out, this many calls run, and the model reads exactly these texts, one for each call. @param  list<string>  $read */
function otherIdIs(array $seen, int $ran, array $read): void
{
    expect($seen)->toBe(['ran' => $ran, 'sent' => 1, 'error' => false, 'read' => $read], (string) json_encode($seen));
}

/** @param  array<string, array<int, mixed>>  $states  @return array<string, array<int, mixed>> each state in every format, whole and streamed */
function otherIdRows(array $states): array
{
    $rows = [];

    foreach (['anthropic', 'responses', 'chat', 'gemini'] as $format) {
        foreach (['whole', 'streamed'] as $way) {
            foreach ($states as $name => $state) {
                $rows["{$format}, {$way}, {$name}"] = [$format, $way, ...$state];
            }
        }
    }

    return $rows;
}

it('runs no call whose denial is stored under an id that looks like its own', function (string $format, string $way, string $id, bool $behind): void {
    $answers = $behind ? [otherIdYes(), otherIdNo($id)] : [otherIdNo($id), otherIdYes()];
    [$seen] = otherIdSend($format, $way, [otherIdStep($format, ['pay' => 'apr_pay']), ...$answers]);

    // After the approval the call may have run before it was denied.
    otherIdIs($seen, 0, [$behind ? OTHER_ID_MAY_HAVE_RUN.'. TOO_MUCH' : 'TOO_MUCH']);
})->with(otherIdRows([
    'a leading space, behind' => [' apr_pay', true],
    'a leading space, before' => [' apr_pay', false],
    'a trailing space, behind' => ['apr_pay ', true],
    'a trailing space, before' => ['apr_pay ', false],
    'a character inside, behind' => ["apr_\u{200B}pay", true],
    'a character inside, before' => ["apr_\u{200B}pay", false],
    'other case, behind' => ['APR_Pay', true],
    'other case, before' => ['APR_Pay', false],
]));

it('runs no call of a structured request whose denial is stored under an id that looks like its own', function (string $format): void {
    [$seen] = otherIdSend($format, 'structured', [otherIdStep($format, ['pay' => 'apr_pay']), otherIdYes(), otherIdNo('APR_Pay ')]);

    otherIdIs($seen, 0, [OTHER_ID_MAY_HAVE_RUN.'. TOO_MUCH']);
})->with(['anthropic' => ['anthropic'], 'responses' => ['responses'], 'gemini' => ['gemini']]);

it('runs no call whose unclear answer is stored under an id that looks like its own', function (string $format, string $way): void {
    [$seen] = otherIdSend($format, $way, [otherIdStep($format, ['pay' => 'apr_pay']), otherIdYes(), new ToolResultMessage([], [new ToolApprovalResponse('APR_Pay', null)])]);

    otherIdIs($seen, 0, ['Not approved: the stored answer was not a clear yes.']);
})->with(otherIdRows(['after a yes' => []]));

it('takes a denial for each question its id looks like', function (string $format, string $way): void {
    [$seen] = otherIdSend($format, $way, [otherIdStep($format, ['pay' => 'apr_pay', 'fee' => 'APR_PAY']), otherIdYes(), otherIdYes('APR_PAY'), otherIdNo('Apr_Pay')]);

    otherIdIs($seen, 0, [OTHER_ID_MAY_HAVE_RUN.'. TOO_MUCH', OTHER_ID_MAY_HAVE_RUN.'. TOO_MUCH']);
})->with(otherIdRows(['two questions' => []]));

it('takes a denial for the one question whose very id it has', function (string $format, string $way): void {
    [$seen] = otherIdSend($format, $way, [otherIdStep($format, ['pay' => 'apr_pay', 'fee' => 'APR_PAY']), otherIdYes(), otherIdNo('APR_PAY')]);

    otherIdIs($seen, 1, ['RAN_pay', 'TOO_MUCH']);
})->with(otherIdRows(['two questions' => []]));

it('leaves a denial with the earlier question its id looks like', function (string $format, string $way): void {
    [$seen] = otherIdSend($format, $way, [...otherIdFinished($format, 'apr_fee'), otherIdStep($format, ['pay' => 'apr_pay']), otherIdYes(), otherIdNo('APR_Fee ')]);

    otherIdIs($seen, 1, ['PAID_fee', 'RAN_pay']);
})->with(otherIdRows(['a later approved call' => []]));

it('hands back such a denial as it was stored', function (string $format): void {
    $no = otherIdNo('APR_Pay ');
    [$seen, $response] = otherIdSend($format, 'whole', [otherIdStep($format, ['pay' => 'apr_pay']), $no]);
    $held = array_merge([], ...$response->messages->map(fn (object $message): array => $message instanceof ToolResultMessage ? $message->toolApprovalResponses : [])->all());

    expect([$seen['ran'], $seen['sent'], count($held), $held[0] === $no->toolApprovalResponses[0]])->toBe([0, 1, 1, true], (string) json_encode($seen));
})->with(['anthropic' => ['anthropic'], 'responses' => ['responses'], 'chat' => ['chat'], 'gemini' => ['gemini']]);

it('runs an approved call once beside a denial of another question', function (string $format, string $way, Closure $stored, array $read = ['RAN_pay']): void {
    [$seen] = otherIdSend($format, $way, $stored($format));

    otherIdIs($seen, 1, $read);
})->with(otherIdRows([
    'a question that is no longer in the conversation' => [fn (string $format): array => [otherIdStep($format, ['pay' => 'apr_pay']), otherIdYes(), otherIdNo('apr_gone')]],
    'the answers of two agents in one list' => [fn (string $format): array => [otherIdStep($format, ['pay' => 'apr_pay']), new ToolResultMessage([], [new ToolApprovalResponse('agent_b_1', false, 'TOO_MUCH'), new ToolApprovalResponse('apr_pay', true)])]],
    'an earlier question stored without its approval id' => [fn (string $format): array => [...otherIdFinished($format, ''), otherIdStep($format, ['pay' => 'apr_pay']), otherIdYes(), otherIdNo('apr_fee')], ['PAID_fee', 'RAN_pay']],
]));

// The id of a question is to be stored as the request gave it.
it('takes no denial for a question whose id is not the same', function (string $format, string $way, string $id): void {
    [$seen] = otherIdSend($format, $way, [otherIdStep($format, ['pay' => 'apr_pay']), otherIdYes(), otherIdNo($id)]);

    otherIdIs($seen, 1, ['RAN_pay']);
})->with(otherIdRows([
    'cut off' => ['apr_pa'],
    'an entirely different one' => ['7f3a'],
    'not valid UTF-8' => ["apr_pay\xFF"],
]));
