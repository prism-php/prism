<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A conversation is sent with an approved call that has no result.
 *
 * When a reply of the assistant follows the approval, the conversation goes
 * on: the approved call is not run, and the model reads that it may have run.
 * A message with a question to a person and nothing the model said is no reply. Any other order
 * is resumed.
 *
 * Every row reads what ran and the bodies of the requests.
 */

const APPROVED_CALL_FORMATS = ['anthropic', 'responses', 'chat'];

/** @param list<array<string, mixed>> $events */
function approvedCallEvents(array $events): string
{
    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
}

/** A reply in text, whole or streamed. */
function approvedCallReply(string $format, bool $stream): string
{
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'chat') {
        $chunk = fn (array $choice): string => json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);

        return $stream
            ? "data: {$chunk(['delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null])}\n\ndata: {$chunk(['delta' => (object) [], 'finish_reason' => 'stop'])}\n\ndata: [DONE]\n\n"
            : $chunk(['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']);
    }

    if ($format === 'responses') {
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => $usage];

        return $stream ? approvedCallEvents([
            ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
            ['type' => 'response.completed', 'response' => $response],
        ]) : (string) json_encode($response);
    }

    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage];

    return $stream ? approvedCallEvents([
        ['type' => 'message_start', 'message' => $message],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]) : (string) json_encode([...$message, 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
}

/** @return array<string, mixed> the assistant message that called pay for each name, with its requests */
function approvedCallTurn(string $format, string ...$names): AssistantMessage
{
    $calls = array_map(fn (string $to): ToolCall => new ToolCall("call_{$to}", 'pay', ['to' => $to], $format === 'responses' ? "call_{$to}" : null), $names);

    return new AssistantMessage('', $calls, [], array_map(fn (string $to): ToolApprovalRequest => new ToolApprovalRequest("apr_{$to}", "call_{$to}"), $names));
}

function approvedCallResult(string $format, string $to, string $result): ToolResult
{
    return new ToolResult("call_{$to}", 'pay', ['to' => $to], $result, $format === 'responses' ? "call_{$to}" : null);
}

/**
 * @param  list<Message>  $messages
 * @return array{ran: list<string>, bodies: list<string>, code: ?string, kept: list<Message>, events: list<ToolResultEvent>}
 */
function approvedCallSend(string $format, string $way, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $ran = [];
    $bodies = [];
    $error = null;
    $kept = [];
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $way) {
        $bodies[] = $request->body();

        return Http::response(approvedCallReply($format, $way === 'stream'), 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "paid {$to}";
    })->requiresApproval();
    $pending = ($way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$tool])->withMessages($messages);

    try {
        $kept = match ($way) {
            'structured' => $pending->asStructured()->steps->last()->messages,
            'stream' => iterator_to_array($pending->asStream(), false),
            default => $pending->asText()->messages->all(),
        };
    } catch (PrismException $e) {
        $error = $e;
    }

    return ['ran' => $ran, 'bodies' => $bodies, 'code' => $error?->code(), 'kept' => $way === 'stream' ? [] : $kept, 'events' => $way === 'stream' ? array_values(array_filter($kept, fn (object $event): bool => $event instanceof ToolResultEvent)) : []];
}

/** What the request holds for a call, by its id. */
function approvedCallAnswer(string $body, string $id): ?string
{
    return array_column(approvedCallWire($body), 1, 0)[$id] ?? null;
}

// Structured output on the Chat Completions format runs no tools.
dataset('approved call sends', function (): Generator {
    foreach (APPROVED_CALL_FORMATS as $format) {
        foreach ($format === 'chat' ? ['text', 'stream'] : ['text', 'structured', 'stream'] as $way) {
            yield "{$format}, {$way}" => [$format, $way];
        }
    }
});

function approvedCallYes(string ...$names): array
{
    return array_map(fn (string $to): ToolApprovalResponse => new ToolApprovalResponse("apr_{$to}", true), $names);
}

it('goes on without running an approved call that a reply already followed', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('Done.'), new UserMessage('next')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN]]);
})->with('approved call sends');

it('goes on whether or not a user message follows the reply', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('Done.')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN]]);
})->with('approved call sends');

it('says it only for the approved call that has no result', function (string $format, string $way, string $answered, string $missing): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Ann', 'Bob'), new ToolResultMessage([approvedCallResult($format, $answered, 'PAID')], approvedCallYes('Ann', 'Bob')), new AssistantMessage('Done.')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallAnswer($send['bodies'][0], "call_{$missing}"))->toBe(APPROVED_CALL_MAY_HAVE_RUN)
        ->and(approvedCallAnswer($send['bodies'][0], "call_{$answered}"))->toBe('PAID');
})->with('approved call sends')->with([['Ann', 'Bob'], ['Bob', 'Ann']]);

it('resumes an approved call when the assistant message comes before the approval', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new AssistantMessage('Waiting for your approval.'), new ToolResultMessage([], approvedCallYes('Bob'))]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([['Bob'], 1, null])
        ->and($send['bodies'][0])->toContain('paid Bob');
})->with('approved call sends');

it('resumes an approved call when an empty tool message follows the approval', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new ToolResultMessage([], [])]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([['Bob'], 1, null]);
})->with('approved call sends');

it('resumes an approved call when a user message follows the approval', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new UserMessage('next')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([['Bob'], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', 'paid Bob']]);
})->with('approved call sends');

it('answers a denied call with no result, whatever follows the decision', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], [new ToolApprovalResponse('apr_Bob', false, 'Too much')]), new AssistantMessage('Not paid.'), new UserMessage('next')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and($send['bodies'][0])->toContain('Too much');
})->with('approved call sends');

it('sends the conversation again once the result is added', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([approvedCallResult($format, 'Bob', 'PAID EARLIER')], approvedCallYes('Bob')), new AssistantMessage('Done.'), new UserMessage('next')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and($send['bodies'][0])->toContain('PAID EARLIER', 'Done.', 'next');
})->with('approved call sends');

it('resumes the call once the assistant message is left out', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob'))]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([['Bob'], 1, null])
        ->and($send['bodies'][0])->toContain('paid Bob');
})->with('approved call sends');

it('reads a result that stands after the assistant message', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('Done.'), new ToolResultMessage([approvedCallResult($format, 'Bob', 'PAID LATER')]), new UserMessage('next')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and($send['bodies'][0])->toContain('PAID LATER')
        ->and($send['bodies'][0])->not->toContain(APPROVED_CALL_MAY_HAVE_RUN);
})->with('approved call sends');

it('goes on when the approved call would not run', function (string $format, string $way, Closure $call): void {
    $turn = new AssistantMessage('', [$call($format === 'responses' ? 'call_Bob' : null)], [], [new ToolApprovalRequest('apr_Bob', 'call_Bob')]);
    $send = approvedCallSend($format, $way, [new UserMessage('go'), $turn, new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('Done.'), new UserMessage('next')]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null]);
})->with('approved call sends')->with([
    'arguments the tool does not declare' => [fn (?string $resultId): ToolCall => new ToolCall('call_Bob', 'pay', ['raw' => '{"to":'], $resultId)],
    'a tool that is not there any more' => [fn (?string $resultId): ToolCall => new ToolCall('call_Bob', 'gone', ['to' => 'Bob'], $resultId)],
]);

/**
 * The results a request carries, in order, by the key of their call.
 *
 * @return list<array{0: string, 1: string}>
 */
function approvedCallWire(string $body): array
{
    $results = [];

    foreach (json_decode($body, true)['messages'] ?? json_decode($body, true)['input'] as $item) {
        if (($item['role'] ?? null) === 'tool') {
            $results[] = [$item['tool_call_id'], $item['content']];
        } elseif (($item['type'] ?? null) === 'function_call_output') {
            $results[] = [$item['call_id'], $item['output']];
        } elseif (is_array($item['content'] ?? null)) {
            foreach ($item['content'] as $part) {
                if ($part['type'] === 'tool_result') {
                    $results[] = [$part['tool_use_id'], is_string($part['content']) ? $part['content'] : $part['content'][0]['text']];
                }
            }
        }
    }

    return $results;
}

const APPROVED_CALL_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';
const APPROVED_CALL_REPLACED = 'Tool call was not run because a later step replaced it';

it('goes on when new calls follow the approval, and says that the approved call may have run', function (string $format, string $way, string $text): void {
    $later = approvedCallTurn($format, 'Ann');
    $history = [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage($text, $later->toolCalls), new ToolResultMessage([approvedCallResult($format, 'Ann', 'PAID ANN')]), new UserMessage('next')];
    $send = approvedCallSend($format, $way, $history);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN], ['call_Ann', 'PAID ANN']]);
})->with('approved call sends')->with(['calls alone' => [''], 'text and calls' => ['Then I pay Ann.']]);

it('keeps the text of a call that nobody approved', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [
        new UserMessage('go'),
        approvedCallTurn($format, 'Bob', 'Cid', 'Eve'),
        new ToolResultMessage([], [...approvedCallYes('Bob'), new ToolApprovalResponse('apr_Cid', false, 'Too much')]),
        new AssistantMessage('', approvedCallTurn($format, 'Ann')->toolCalls),
        new ToolResultMessage([approvedCallResult($format, 'Ann', 'PAID ANN')]),
        new UserMessage('next'),
    ]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN], ['call_Cid', APPROVED_CALL_REPLACED], ['call_Eve', APPROVED_CALL_REPLACED], ['call_Ann', 'PAID ANN']]);
})->with('approved call sends');

it('says of a call that was approved after the new calls that it may have run', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [
        new UserMessage('go'),
        approvedCallTurn($format, 'Bob'),
        new AssistantMessage('', approvedCallTurn($format, 'Ann')->toolCalls),
        new ToolResultMessage([approvedCallResult($format, 'Ann', 'PAID ANN')], approvedCallYes('Bob')),
        new UserMessage('next'),
    ]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN], ['call_Ann', 'PAID ANN']]);
})->with('approved call sends');

it('says of every call a repeated approval id names that it may have run', function (string $format, string $way): void {
    $turn = approvedCallTurn($format, 'Bob', 'Cid');
    $send = approvedCallSend($format, $way, [
        new UserMessage('go'),
        new AssistantMessage('', $turn->toolCalls, [], [new ToolApprovalRequest('apr_Bob', 'call_Bob'), new ToolApprovalRequest('apr_Bob', 'call_Cid')]),
        new ToolResultMessage([], approvedCallYes('Bob')),
        new AssistantMessage('', approvedCallTurn($format, 'Ann')->toolCalls),
        new ToolResultMessage([approvedCallResult($format, 'Ann', 'PAID ANN')]),
        new UserMessage('next'),
    ]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN], ['call_Cid', APPROVED_CALL_MAY_HAVE_RUN], ['call_Ann', 'PAID ANN']]);
})->with('approved call sends');

it('runs the new calls once over three sends, and the earlier call not at all', function (string $format, string $way): void {
    $history = [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), approvedCallTurn($format, 'Ann'), new ToolResultMessage([], approvedCallYes('Ann'))];
    $stored = serialize($history);
    $first = approvedCallSend($format, $way, $history);

    // A stream hands its results over in events: the app stores them itself.
    $kept = $way === 'stream'
        ? [...array_slice($history, 0, 4), new ToolResultMessage([approvedCallResult($format, 'Ann', 'paid Ann')], approvedCallYes('Ann')), new AssistantMessage('Done.')]
        : [...$first['kept'], ...($way === 'structured' ? [new AssistantMessage('Done.')] : [])];
    $second = approvedCallSend($format, $way, [...$kept, new UserMessage('next')]);
    $third = approvedCallSend($format, $way, [...$kept, new UserMessage('next'), new AssistantMessage('Done.'), new UserMessage('last')]);
    $results = [['call_Bob', APPROVED_CALL_MAY_HAVE_RUN], ['call_Ann', 'paid Ann']];

    expect([$first['ran'], $first['code'], $second['ran'], $second['code'], $third['ran'], $third['code']])->toBe([['Ann'], null, [], null, [], null])
        ->and(approvedCallWire($first['bodies'][0]))->toBe($results)
        ->and(approvedCallWire($second['bodies'][0]))->toBe($results)
        ->and(approvedCallWire($third['bodies'][0]))->toBe($results)
        // The stored decisions stay as they were.
        ->and(serialize($history))->toBe($stored)
        ->and(array_merge(...array_map(fn (Message $message): array => $message instanceof ToolResultMessage ? array_map(fn (ToolApprovalResponse $response): array => [$response->approvalId, $response->approved], $message->toolApprovalResponses) : [], $kept)))->toBe([['apr_Bob', true], ['apr_Ann', true]]);
})->with('approved call sends');

it('hands the application what it says about the approved call', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('Done.'), new UserMessage('next')]);
    $told = $way === 'stream'
        ? array_map(fn (ToolResultEvent $event): array => [$event->toolResult->toolCallId, $event->toolResult->result, $event->success, $event->error], $send['events'])
        : array_merge(...array_map(fn (Message $message): array => $message instanceof ToolResultMessage ? array_map(fn (ToolResult $result): array => [$result->toolCallId, $result->result], $message->toolResults) : [], $send['kept']));

    expect($told)->toBe([$way === 'stream' ? ['call_Bob', APPROVED_CALL_MAY_HAVE_RUN, false, APPROVED_CALL_MAY_HAVE_RUN] : ['call_Bob', APPROVED_CALL_MAY_HAVE_RUN]]);
})->with('approved call sends');

it('says the same over three sends, whatever the application stores', function (string $format, string $way, bool $storesMessages): void {
    $chat = [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('Done.')];
    $seen = [];

    foreach (['one', 'two', 'three'] as $text) {
        $send = approvedCallSend($format, $way, [...$chat, new UserMessage($text)]);
        $seen[] = [$send['ran'], count($send['bodies']), $send['code'], approvedCallWire($send['bodies'][0] ?? '{"messages":[]}')];
        $chat = $storesMessages && $way !== 'stream'
            ? [...$send['kept'], ...($way === 'structured' ? [new AssistantMessage('Done.')] : [])]
            : [...$chat, new UserMessage($text), new AssistantMessage('Done.')];
    }

    expect($seen)->toBe(array_fill(0, 3, [[], 1, null, [['call_Bob', APPROVED_CALL_MAY_HAVE_RUN]]]));
})->with('approved call sends')->with(['the messages' => [true], 'only the text' => [false]]);

it('does not run an approved call when a question that names no call follows the approval', function (string $format, string $way, array $kept): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('', [], $kept, [new ToolApprovalRequest('apr_Eve', 'call_Eve')])]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', 'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.']]);
})->with('approved call sends')->with([
    'nothing beside it' => [[]], 'a finish reason beside it' => [['stop_reason' => 'tool_use']], 'a note of the application beside it' => [['note' => 'kept']],
    'an empty list of blocks beside it' => [['content_blocks' => [], 'output_items' => []]],
]);

it('runs an approved call when the question of the call beside it is shown again', function (string $format, string $way): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob', 'Eve'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage('', [], [], [new ToolApprovalRequest('apr_Eve', 'call_Eve')])]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([['Bob'], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', 'paid Bob'], ['call_Eve', 'No approval response provided']]);
})->with('approved call sends');

it('does not run it when the question stands beside a text or other content', function (string $format, string $way, string $text, array $content): void {
    $send = approvedCallSend($format, $way, [new UserMessage('go'), approvedCallTurn($format, 'Bob'), new ToolResultMessage([], approvedCallYes('Bob')), new AssistantMessage($text, [], $content, [new ToolApprovalRequest('apr_Eve', 'call_Eve')])]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN]]);
})->with('approved call sends')->with(['a text' => ['Done, and this one?', []], 'a text among the kept content' => ['', [
    'content_blocks' => [['type' => 'text', 'text' => 'Done, and this one?']],
    'output_items' => [['type' => 'message', 'id' => 'msg_kept', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Done, and this one?', 'annotations' => []]]]],
]]]);

it('tells calls apart no better after a reply, and says that they may have run', function (string $format, string $way, bool $replied, string $text): void {
    $turn = approvedCallTurn($format, 'Bob', 'Cid');
    $send = approvedCallSend($format, $way, [
        new UserMessage('go'),
        new AssistantMessage('', $turn->toolCalls, [], [new ToolApprovalRequest('apr_Bob', 'call_Bob'), new ToolApprovalRequest('apr_Bob', 'call_Cid')]),
        new ToolResultMessage([], approvedCallYes('Bob')),
        ...($replied ? [new AssistantMessage('Done.')] : []),
        new UserMessage('next'),
    ]);

    expect([$send['ran'], count($send['bodies']), $send['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($send['bodies'][0]))->toBe([['call_Bob', $text], ['call_Cid', $text]]);
})->with('approved call sends')->with([
    'a reply' => [true, APPROVED_CALL_MAY_HAVE_RUN],
    'no reply' => [false, 'Tool call was not run because another call in this step has the same id'],
]);

it('goes on after a structured reply that ran no tools', function (string $way): void {
    $chat = [new UserMessage('go'), approvedCallTurn('chat', 'Bob'), new ToolResultMessage([], approvedCallYes('Bob'))];
    $structured = approvedCallSend('chat', 'structured', $chat);
    $next = approvedCallSend('chat', $way, [...$chat, new AssistantMessage('{"a":"done"}'), new UserMessage('next')]);

    expect([$structured['ran'], count($structured['bodies'])])->toBe([[], 1])
        ->and([$next['ran'], count($next['bodies']), $next['code']])->toBe([[], 1, null])
        ->and(approvedCallWire($next['bodies'][0]))->toBe([['call_Bob', APPROVED_CALL_MAY_HAVE_RUN]]);
})->with(['text', 'stream']);
