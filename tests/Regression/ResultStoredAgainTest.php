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
 * A stored result names two calls, so the model is told that each may have
 * run. The conversation goes on after that, and when the application stores
 * the result again with the ids of its own call, the model reads it in place
 * of that text. Read: which tools ran, and what each request holds in order.
 */

const AGAIN_MAY_HAVE_RUN = 'Tool call was interrupted, it may have run';

/** @return array{ran: list<string>, code: ?string, wire: list<list<string>>, stored: list<object>} */
function storedAgainSend(string $format, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $reply = $format === 'anthropic'
        ? ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => $usage]
        : ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]]], 'usage' => $usage];
    $bodies = $ran = $stored = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $reply) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response($reply);
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });

    try {
        $stored = Prism::text()->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$pay])->withMaxSteps(2)->withMessages($messages)->asText()->messages->values()->all();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return ['ran' => $ran, 'code' => $code, 'wire' => array_map(storedAgainWire(...), $bodies), 'stored' => $stored];
}

/** What the person said, the calls and their results, in the order of the request. @return list<string> */
function storedAgainWire(array $body): array
{
    $wire = [];

    foreach ($body['messages'] ?? $body['input'] as $item) {
        $isCallItem = str_starts_with($item['type'] ?? '', 'function_call');
        $content = $item['content'] ?? [];

        foreach ($isCallItem ? [$item] : (is_array($content) ? $content : [['type' => 'text', 'text' => $content]]) as $part) {
            $line = match ($part['type']) {
                'function_call' => "call {$part['call_id']}",
                'function_call_output' => "{$part['output']} {$part['call_id']}",
                'tool_use' => "call {$part['id']}",
                'tool_result' => (is_array($part['content']) ? $part['content'][0]['text'] : $part['content'])." {$part['tool_use_id']}",
                default => $item['role'] === 'user' ? $part['text'] : null,
            };

            if ($line !== null) {
                $wire[] = $line;
            }
        }
    }

    return $wire;
}

/** A result of the call with this number, or one whose second id is that of another call. */
function storedAgainResult(string $format, int $call, ?int $second = null): ToolResult
{
    $to = $call === 1 ? 'Ann' : 'Bob';

    return $format === 'anthropic'
        ? new ToolResult("call_{$call}", 'pay', ['to' => $to], 'ONE', $second === null ? null : "call_{$second}")
        : new ToolResult("fc_{$call}", 'pay', ['to' => $to], 'ONE', 'call_'.($second ?? $call));
}

function storedAgainCall(string $format, int $call, string $to): ToolCall
{
    return $format === 'anthropic' ? new ToolCall("call_{$call}", 'pay', ['to' => $to]) : new ToolCall("fc_{$call}", 'pay', ['to' => $to], "call_{$call}");
}

function storedAgainStep(string $format, array $calls): AssistantMessage
{
    $calls = array_map(fn (int $call, string $to): ToolCall => storedAgainCall($format, $call, $to), array_keys($calls), $calls);

    return new AssistantMessage('', $calls, [], array_map(fn (ToolCall $call): ToolApprovalRequest => new ToolApprovalRequest("apr_{$call->arguments()['to']}", $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT), $calls));
}

it('sends the result that is stored again for its own call in place of the text that the call may have run', function (string $format, array $decisions, int $call, string $place): void {
    $crossed = storedAgainResult($format, 1, 2);
    $right = storedAgainResult($format, $call);
    $calls = ['GO', 'call call_1', 'call call_2'];
    $unknown = [...$calls, AGAIN_MAY_HAVE_RUN.' call_1', AGAIN_MAY_HAVE_RUN.' call_2', 'NEXT'];
    $known = [...$calls, ($call === 1 ? 'ONE' : AGAIN_MAY_HAVE_RUN).' call_1', ($call === 2 ? 'ONE' : AGAIN_MAY_HAVE_RUN).' call_2', 'NEXT', 'LAST'];

    $first = storedAgainSend($format, [new UserMessage('GO'), storedAgainStep($format, [1 => 'Ann', 2 => 'Bob']), new ToolResultMessage([$crossed], $decisions), new UserMessage('NEXT')]);
    expect([$first['ran'], $first['code'], $first['wire']])->toBe([[], null, [$unknown]], 'the first request');

    // The application hands back what it was given.
    $next = storedAgainSend($format, [...$first['stored'], new UserMessage('LAST')]);
    expect([$next['ran'], $next['code'], $next['wire']])->toBe([[], null, [[...$unknown, 'LAST']]], 'the next request');

    // It stores the result again.
    $chat = array_map(fn (object $message): object => $message instanceof ToolResultMessage && $place !== 'after the reply' ? new ToolResultMessage(
        array_merge(...array_map(fn (ToolResult $result): array => match (true) {
            $result->result !== 'ONE' => [$result],
            $place === 'in its place' => [$right],
            default => [$result, $right],
        }, array_values($message->toolResults))),
        $message->toolApprovalResponses,
    ) : $message, $first['stored']);
    $chat = [...$chat, ...($place === 'after the reply' ? [new ToolResultMessage([$right])] : []), new UserMessage('LAST')];

    $sent = storedAgainSend($format, $chat);
    expect([$sent['ran'], $sent['code'], $sent['wire']])->toBe([[], null, [$known]], 'the request after the result is stored again');

    // A later approved call runs once behind it, and the conversation goes on.
    $later = storedAgainSend($format, [...$chat, storedAgainStep($format, [3 => 'Cid']), new ToolResultMessage([], [new ToolApprovalResponse('apr_Cid', true)])]);
    expect([$later['ran'], $later['code'], $later['wire']])->toBe([['Cid'], null, [[...$known, 'call call_3', 'PAID Cid call_3']]], 'a later approved call');

    $end = storedAgainSend($format, [...$later['stored'], new UserMessage('END')]);
    expect([$end['ran'], $end['code'], $end['wire']])->toBe([[], null, [[...$known, 'call call_3', 'PAID Cid call_3', 'END']]], 'the request after that');
})->with(['responses', 'anthropic'])->with([
    'nobody answered, it is the result of the first call' => [[], 1],
    'the first call was denied, it is the result of the second' => [[new ToolApprovalResponse('apr_Ann', false), new ToolApprovalResponse('apr_Bob', true)], 2],
])->with(['in its place', 'beside it', 'after the reply']);
