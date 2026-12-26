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

/*
 * On OpenAI Responses a stored result without a call_id is sent under that of
 * the one call before it that its id names. Read: which tools ran, and the
 * calls and results of the request, each with its call_id.
 */

/** @return array{code: ?string, ran: list<string>, sent: list<list<string>>} */
function noCallIdSend(bool $stream, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $ran = [];
    $code = null;
    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $sse = implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", [
        ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE'],
        ['type' => 'response.completed', 'response' => $response],
    ]));

    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $stream, $response, $sse) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response($stream ? $sse : $response, 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    })->requiresApproval();

    try {
        $request = Prism::text()->using('openai', 'm')->withMaxSteps(3)->withMessages([new UserMessage('GO'), ...$messages])->withTools([$tool]);
        $stream ? iterator_count($request->asStream()) : $request->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'sent' => array_map(fn (array $body): array => array_values(array_map(
        fn (array $item): string => ($item['type'] === 'function_call' ? 'call ' : "{$item['output']} ").json_encode($item['call_id'] ?? null),
        array_filter($body['input'], fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call')),
    )), $bodies)];
}

$call = fn (string $id, ?string $callId, string $to = 'Bob'): AssistantMessage => new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => $to], $callId)]);
$asked = fn (string $id, ?string $callId): AssistantMessage => new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => 'Bob'], $callId)], [], [new ToolApprovalRequest('apr_1', $id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
$result = fn (string $id, ?string $callId, string $text, string $to = 'Bob', string $tool = 'pay'): ToolResultMessage => new ToolResultMessage([new ToolResult($id, $tool, ['to' => $to], $text, $callId)]);
$decided = fn (bool $yes): ToolResultMessage => new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $yes)]);
$next = new UserMessage('NEXT');

dataset('no call id ways', ['whole' => [false], 'streamed' => [true]]);

it('sends a stored result without a call id under that of the one call it names', function (bool $stream, array $messages, array $sent): void {
    expect(noCallIdSend($stream, $messages))->toBe(['code' => null, 'ran' => [], 'sent' => [$sent]]);
})->with('no call id ways')->with([
    'one turn' => [[$call('fc_2', 'call_2'), $result('fc_2', null, 'ONE'), $next], ['call "call_2"', 'ONE "call_2"']],
    'two turns, neither result has one' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', null, 'ONE', 'Ann'), $next, $call('fc_2', 'call_2'), $result('fc_2', null, 'TWO'), $next], ['call "call_1"', 'ONE "call_1"', 'call "call_2"', 'TWO "call_2"']],
    'two turns, the second result has none' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $call('fc_2', 'call_2'), $result('fc_2', null, 'TWO'), $next], ['call "call_1"', 'ONE "call_1"', 'call "call_2"', 'TWO "call_2"']],
    'two turns, both results have one' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $call('fc_2', 'call_2'), $result('fc_2', 'call_2', 'TWO'), $next], ['call "call_1"', 'ONE "call_1"', 'call "call_2"', 'TWO "call_2"']],
    'the result is stored under the call id' => [[$call('fc_2', 'call_2'), $result('call_2', null, 'ONE'), $next], ['call "call_2"', 'ONE "call_2"']],
    'two calls in one turn' => [[new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Ann'], 'call_1'), new ToolCall('fc_2', 'pay', ['to' => 'Bob'], 'call_2')]), new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Ann'], 'ONE'), new ToolResult('fc_2', 'pay', ['to' => 'Bob'], 'TWO')]), $next], ['call "call_1"', 'call "call_2"', 'ONE "call_1"', 'TWO "call_2"']],
    'the turn is stored twice' => [[$call('fc_2', 'call_2'), $result('fc_2', null, 'ONE'), $next, $call('fc_2', 'call_2'), $result('fc_2', null, 'ONE'), $next], ['call "call_2"', 'ONE "call_2"', 'call "call_2"', 'ONE "call_2"']],
    'the id names another call only later' => [[$call('call_1', 'call_7', 'Ann'), $result('call_1', null, 'ONE', 'Ann'), $next, $call('fc_2', 'call_1'), $result('fc_2', null, 'TWO'), $next], ['call "call_7"', 'ONE "call_7"', 'call "call_1"', 'TWO "call_1"']],
    'the result comes after another turn' => [[$call('fc_2', 'call_2'), $next, $call('fc_3', 'call_3', 'Ann'), $result('fc_3', 'call_3', 'TWO', 'Ann'), $next, $result('fc_2', null, 'ONE'), $next], ['call "call_2"', 'ONE "call_2"', 'call "call_3"', 'TWO "call_3"']],
    'the result names another tool' => [[$call('fc_2', 'call_2'), $result('fc_2', null, 'ONE', 'Bob', 'look'), $next], ['call "call_2"', 'ONE "call_2"']],
    'the result has other arguments' => [[$call('fc_2', 'call_2'), $result('fc_2', null, 'ONE', 'Eve'), $next], ['call "call_2"', 'ONE "call_2"']],
]);

it('refuses a stored result without a call id whose id names no call before it, or two', function (bool $stream, array $messages): void {
    expect(noCallIdSend($stream, $messages))->toBe(['code' => 'invalid_tool_call_id', 'ran' => [], 'sent' => []]);
})->with('no call id ways')->with([
    'the call id of one call and the id of another' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $call('call_1', 'call_2'), $result('call_1', null, 'TWO'), $next]],
    'the same, the first call has no result' => [[$call('fc_1', 'call_1', 'Ann'), $next, $call('call_1', 'call_2'), $result('call_1', null, 'TWO'), $next]],
    'the same, the first call has an empty id' => [[$call('', 'call_1', 'Ann'), $result('', 'call_1', 'ONE', 'Ann'), $next, $call('call_1', 'call_2'), $result('call_1', null, 'TWO'), $next]],
    'one id, two call ids' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $call('fc_1', 'call_2'), $result('fc_1', null, 'TWO'), $next]],
    'one id, the second call has no call id' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $call('fc_1', null), $result('fc_1', null, 'TWO'), $next]],
    'the result comes before its call' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $result('fc_2', null, 'TWO'), $next, $call('fc_2', 'call_2'), $next]],
    'no such call' => [[$call('fc_1', 'call_1', 'Ann'), $result('fc_1', 'call_1', 'ONE', 'Ann'), $next, $result('fc_9', null, 'TWO'), $next]],
    'an empty call id' => [[$call('fc_2', 'call_2'), $result('fc_2', '', 'ONE'), $next]],
]);

it('runs no approved call that such a result answers', function (bool $stream, string $id, bool $yes, ?string $code, array $sent): void {
    $messages = [new AssistantMessage('', [new ToolCall('fc_2', 'pay', ['to' => 'Bob'], 'call_2')], [], [new ToolApprovalRequest('apr_1', 'fc_2', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'Bob'], 'ONE')]), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $yes)])];

    expect(noCallIdSend($stream, $messages))->toBe(['code' => $code, 'ran' => [], 'sent' => $sent]);
})->with('no call id ways')->with([
    'under its id, a yes' => ['fc_2', true, null, [['call "call_2"', 'ONE "call_2"']]],
    'under its id, a no' => ['fc_2', false, null, [['call "call_2"', 'ONE "call_2"']]],
    'under its call id, a yes' => ['call_2', true, null, [['call "call_2"', 'ONE "call_2"']]],
]);

it('runs an approved call once beside a result without a call id', function (bool $stream) use ($call, $result, $next, $asked, $decided): void {
    $sent = noCallIdSend($stream, [$call('fc_1', 'call_1', 'Ann'), $result('fc_1', null, 'ONE', 'Ann'), $next, $asked('fc_2', 'call_2'), $decided(true)]);

    expect($sent)->toBe(['code' => null, 'ran' => ['Bob'], 'sent' => [['call "call_1"', 'ONE "call_1"', 'call "call_2"', 'PAID Bob "call_2"']]]);
})->with('no call id ways');
