<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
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

/*
 * A Responses call that has no call_id is paired by its item id: on arrival,
 * whole and streamed, and when it is read from a stored conversation. An
 * empty call_id is refused.
 *
 * Every row reads what ran and the ids in the bodies of the requests.
 */

/** @return array<string, mixed> a function_call item; `$callId` false leaves the field out */
function ownIdItem(mixed $callId, string $id = 'fc_1', string $to = 'Bob'): array
{
    $item = ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'name' => 'pay', 'arguments' => json_encode(['to' => $to]), 'status' => 'completed'];

    if ($callId === false) {
        unset($item['call_id']);
    }

    return $item;
}

/** @param array<string, mixed> $data */
function ownIdEvent(string $type, array $data): string
{
    return "event: {$type}\ndata: ".json_encode(['type' => $type, ...$data])."\n\n";
}

/**
 * A reply that holds the items, whole or streamed. `$listed` replaces the
 * items of the completed response.
 *
 * @param  list<array<string, mixed>>  $items
 */
function ownIdReply(array $items, bool $stream, ?array $finished = null, ?array $listed = null): string
{
    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $listed ?? $items, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

    if (! $stream) {
        return (string) json_encode($response);
    }

    $body = ownIdEvent('response.created', ['response' => [...$response, 'status' => 'in_progress', 'output' => []]]);

    foreach ($items as $index => $item) {
        if ($item['type'] !== 'function_call') {
            $body .= ownIdEvent('response.output_text.delta', ['item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'delta' => $item['content'][0]['text']]);

            continue;
        }

        $body .= ownIdEvent('response.output_item.added', ['output_index' => $index, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']])
            .ownIdEvent('response.function_call_arguments.delta', ['item_id' => $item['id'], 'output_index' => $index, 'delta' => $item['arguments']])
            .ownIdEvent('response.function_call_arguments.done', ['item_id' => $item['id'], 'output_index' => $index, 'arguments' => $item['arguments']])
            .ownIdEvent('response.output_item.done', ['output_index' => $index, 'item' => $finished[$index] ?? $item]);
    }

    return $body.ownIdEvent('response.completed', ['response' => $response]);
}

/**
 * One send. The provider gives the replies in order, then a reply in text.
 *
 * @param  list<Message>  $messages
 * @param  list<string>  $replies
 * @return array{messages: list<Message>, ran: list<string>, pairs: list<list<string>>, code: ?string, error: ?Throwable}
 */
function ownIdSend(array $messages, bool $stream, array $replies = [], bool $asks = false): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::swap(new Factory);
    $text = ownIdReply([['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]], $stream);
    $bodies = $ran = $events = [];
    Http::fake(function ($request) use (&$bodies, $replies, $text, $stream) {
        $bodies[] = $request->body();

        return Http::response($replies[count($bodies) - 1] ?? $text, 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('Pay')->withStringParameter('to', 'to')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });
    $request = Prism::text()->using('openai', 'm')->withTools([$asks ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withMessages($messages);
    $error = null;

    try {
        if ($stream) {
            foreach ($request->asStream() as $event) {
                $events[] = $event;
            }

            $messages = [...$messages, ...StreamedMessages::fromEvents($events)->all()];
        } else {
            $messages = $request->asText()->messages->all();
        }
    } catch (Throwable $e) {
        $error = $e;
    }

    $pairs = array_map(fn (string $body): array => array_values(array_map(
        fn (array $item): string => $item['type'].' '.json_encode($item['call_id'] ?? null),
        array_filter(json_decode($body, true)['input'], fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call')),
    )), $bodies);

    return ['messages' => $messages, 'ran' => $ran, 'pairs' => $pairs, 'code' => $error instanceof PrismException && method_exists($error, 'code') ? $error->code() : null, 'error' => $error];
}

/** @param list<Message> $messages */
function ownIdAnswer(array $messages, bool $approved): ToolResultMessage
{
    $asked = array_merge(...array_map(fn (Message $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $messages));
    expect($asked)->toHaveCount(1);

    return new ToolResultMessage([], [new ToolApprovalResponse($asked[0]->approvalId, $approved)]);
}

const OWN_ID_PAIR = ['function_call "fc_1"', 'function_call_output "fc_1"'];

dataset('own id ways', ['whole' => [false], 'streamed' => [true]]);
dataset('own id missing', ['absent' => [false], 'null' => [null]]);

it('pairs a call that has no call_id by its item id', function (bool $stream, mixed $callId): void {
    $first = ownIdSend([new UserMessage('go')], $stream, [ownIdReply([ownIdItem($callId)], $stream)]);
    $next = ownIdSend([...$first['messages'], new UserMessage('next')], $stream);

    expect($first['error'])->toBeNull()
        ->and($first['ran'])->toBe(['Bob'])
        ->and($first['pairs'])->toBe([[], OWN_ID_PAIR])
        ->and($next['error'])->toBeNull()
        ->and($next['ran'])->toBe([])
        ->and($next['pairs'])->toBe([OWN_ID_PAIR]);
})->with('own id ways')->with('own id missing');

it('pairs two calls of one reply when one has no call_id', function (bool $stream): void {
    $first = ownIdSend([new UserMessage('go')], $stream, [ownIdReply([ownIdItem(false), ownIdItem('call_2', 'fc_2', 'Eve')], $stream)]);

    expect($first['error'])->toBeNull()
        ->and($first['ran'])->toBe(['Bob', 'Eve'])
        ->and($first['pairs'][1])->toBe(['function_call "fc_1"', 'function_call "call_2"', 'function_call_output "fc_1"', 'function_call_output "call_2"']);
})->with('own id ways');

it('uses a decision about a call that has no call_id', function (bool $stream, mixed $callId, bool $approved): void {
    $asked = ownIdSend([new UserMessage('go')], $stream, [ownIdReply([ownIdItem($callId)], $stream)], asks: true);
    $resumed = ownIdSend([...$asked['messages'], ownIdAnswer($asked['messages'], $approved)], $stream, asks: true);
    $next = ownIdSend([...$resumed['messages'], new UserMessage('next')], $stream, asks: true);

    expect($asked['ran'])->toBe([])
        ->and($resumed['error'])->toBeNull()
        ->and($resumed['ran'])->toBe($approved ? ['Bob'] : [])
        ->and($resumed['pairs'])->toBe([OWN_ID_PAIR])
        ->and($next['error'])->toBeNull()
        ->and($next['ran'])->toBe([])
        ->and($next['pairs'])->toBe([OWN_ID_PAIR]);
})->with('own id ways')->with('own id missing')->with(['yes' => [true], 'no' => [false]]);

it('refuses a call whose call_id is empty', function (bool $stream): void {
    $first = ownIdSend([new UserMessage('go')], $stream, [ownIdReply([ownIdItem('')], $stream)]);

    expect($first['error'])->toBeInstanceOf(PrismException::class)
        ->and($first['ran'])->toBe([])
        ->and($first['pairs'])->toBe([[]]);
})->with('own id ways');

it('keeps the id a streamed call was opened with', function (string $later): void {
    [$opened, $finished, $listed] = match ($later) {
        'the finished item has no call_id' => ['call_1', false, 'call_1'],
        'the listed item has no call_id' => ['call_1', 'call_1', false],
        'neither has a call_id' => ['call_1', false, false],
    };
    $first = ownIdSend([new UserMessage('go')], true, [ownIdReply([ownIdItem($opened)], true, [ownIdItem($finished)], [ownIdItem($listed)])]);

    expect($first['error'])->toBeNull()
        ->and($first['ran'])->toBe(['Bob'])
        ->and($first['pairs'][1])->toBe(['function_call "call_1"', 'function_call_output "call_1"']);
})->with(['the finished item has no call_id', 'the listed item has no call_id', 'neither has a call_id']);

it('refuses a streamed call that is given another id later', function (string $where): void {
    $items = [ownIdItem(false)];
    $other = [ownIdItem('call_1')];
    $first = ownIdSend([new UserMessage('go')], true, [$where === 'finished'
        ? ownIdReply($items, true, $other, $other)
        : ownIdReply($items, true, $items, $other)]);

    expect($first['code'])->toBe('stream_decode_error')
        ->and($first['ran'])->toBe([])
        ->and($first['pairs'])->toBe([[]]);
})->with(['finished', 'listed']);

it('reads a stored call and result that have no call_id', function (bool $stream, string $shape, ?string $code, array $pairs): void {
    $call = fn (?string $callId): ToolCall => new ToolCall('fc_1', 'pay', ['to' => 'Bob'], $callId);
    $result = fn (?string $callId): ToolResultMessage => new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Bob'], 'paid Bob', $callId)]);
    $turn = match ($shape) {
        'both missing' => [new AssistantMessage('', [$call(null)]), $result(null)],
        'both missing, stored item too' => [new AssistantMessage('', [$call(null)], ['output_items' => [ownIdItem(false)]]), $result(null)],
        'the result names the id of the call' => [new AssistantMessage('', [$call(null)]), $result('fc_1')],
        'the result alone has none' => [new AssistantMessage('', [$call('call_1')]), $result(null)],
        'the stored item has another' => [new AssistantMessage('', [$call(null)], ['output_items' => [ownIdItem('call_1')]]), $result(null)],
        'the stored item has an empty one' => [new AssistantMessage('', [$call(null)], ['output_items' => [ownIdItem('')]]), $result(null)],
        'the result has an empty one' => [new AssistantMessage('', [$call(null)]), $result('')],
    };
    $sent = ownIdSend([new UserMessage('go'), ...$turn, new UserMessage('next')], $stream);

    expect($sent['code'])->toBe($code)
        ->and($sent['ran'])->toBe([])
        ->and($sent['pairs'])->toBe($pairs);
})->with('own id ways')->with([
    'both missing' => ['both missing', null, [OWN_ID_PAIR]],
    'both missing, stored item too' => ['both missing, stored item too', null, [OWN_ID_PAIR]],
    'the result names the id of the call' => ['the result names the id of the call', null, [OWN_ID_PAIR]],
    'the result alone has none' => ['the result alone has none', null, [['function_call "call_1"', 'function_call_output "call_1"']]],
    'the stored item has another' => ['the stored item has another', 'unreplayable_stored_content', []],
    'the stored item has an empty one' => ['the stored item has an empty one', 'unreplayable_stored_content', []],
    'the result has an empty one' => ['the result has an empty one', 'invalid_tool_call_id', []],
]);

it('sends no item id that was made for a streamed call', function (bool $stream): void {
    $sent = ownIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('openai_01MAECDCA68EZEDEE9C94NC03P', 'pay', ['to' => 'Bob'], 'call_1')]),
        new ToolResultMessage([new ToolResult('openai_01MAECDCA68EZEDEE9C94NC03P', 'pay', ['to' => 'Bob'], 'paid Bob', 'call_1')]),
        new UserMessage('next'),
    ], $stream);
    $body = (string) Http::recorded()[0][0]->body();

    expect($sent['error'])->toBeNull()
        ->and($sent['pairs'])->toBe([['function_call "call_1"', 'function_call_output "call_1"']])
        ->and($body)->not->toContain('openai_01');
})->with('own id ways');

it('sends a decision about a streamed call that arrived without an item id under its call_id', function (bool $approved): void {
    $item = ownIdItem('call_1');
    unset($item['id']);
    $body = ownIdEvent('response.output_item.added', ['output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']])
        .ownIdEvent('response.output_item.done', ['output_index' => 0, 'item' => $item])
        .ownIdEvent('response.completed', ['response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$item], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]]);
    $asked = ownIdSend([new UserMessage('go')], true, [$body], asks: true);
    $resumed = ownIdSend([...$asked['messages'], ownIdAnswer($asked['messages'], $approved)], true, asks: true);

    expect($resumed['error'])->toBeNull()
        ->and($resumed['ran'])->toBe($approved ? ['Bob'] : [])
        ->and($resumed['pairs'])->toBe([['function_call "call_1"', 'function_call_output "call_1"']])
        ->and((string) Http::recorded()[0][0]->body())->not->toContain('openai_');
})->with(['yes' => [true], 'no' => [false]]);

it('sends a call held under its call_id alone without an item id', function (bool $stream, string $state): void {
    $call = new ToolCall('call_1', 'pay', ['to' => 'Bob']);
    $messages = $state === 'answered'
        ? [new AssistantMessage('', [$call]), new ToolResultMessage([new ToolResult('call_1', 'pay', ['to' => 'Bob'], 'paid Bob')]), new UserMessage('next')]
        : [new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', 'call_1')]), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $state === 'yes')])];
    $sent = ownIdSend([new UserMessage('go'), ...$messages], $stream, asks: true);

    expect($sent['error'])->toBeNull()
        ->and($sent['ran'])->toBe($state === 'yes' ? ['Bob'] : [])
        ->and(Http::recorded())->toHaveCount(1);

    $input = json_decode((string) Http::recorded()[0][0]->body(), true)['input'];

    expect(array_values(array_filter($input, fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call'))))->toBe([
        ['call_id' => 'call_1', 'type' => 'function_call', 'name' => 'pay', 'arguments' => '{"to":"Bob"}'],
        ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => $state === 'no' ? 'User denied tool execution' : 'paid Bob'],
    ]);
})->with('own id ways')->with(['answered', 'yes', 'no']);
