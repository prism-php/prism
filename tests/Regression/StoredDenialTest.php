<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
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
 * A stored denial stops a call that has no result, also when an approval for
 * the call is stored. Every row reads what ran, the number of requests and the
 * text under each call.
 */

const DENIAL_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';
const DENIAL_PLAIN = 'User denied tool execution';

/** A reply in text, whole or streamed. */
function denialReply(string $format, bool $stream): string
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

/**
 * The text under each call of a request. The tools have names of their own, so
 * one reading does for every format.
 *
 * @param  array<string, mixed>  $body
 * @return array<string, string>
 */
function denialRead(array $body): array
{
    $names = $read = [];

    foreach ($body['messages'] ?? $body['input'] ?? $body['contents'] as $message) {
        $parts = [$message, ...($message['parts'] ?? []), ...(is_array($message['content'] ?? null) ? $message['content'] : []), ...($message['tool_calls'] ?? [])];

        foreach ($parts as $part) {
            $type = $part['type'] ?? null;

            if (in_array($type, ['tool_use', 'function_call', 'function'], true)) {
                $names[$part['call_id'] ?? $part['id']] = $part['name'] ?? $part['function']['name'];
            }

            [$id, $text] = match (true) {
                isset($part['functionResponse']) => [$part['functionResponse']['name'], json_decode((string) $part['functionResponse']['response']['content'], true)],
                $type === 'tool_result' => [$part['tool_use_id'], $part['content']],
                $type === 'function_call_output' => [$part['call_id'], $part['output']],
                ($part['role'] ?? null) === 'tool' => [$part['tool_call_id'], $part['content']],
                default => [null, null],
            };

            if ($id !== null) {
                $name = $names[$id] ?? $id;
                $read[$name] = isset($read[$name]) ? "{$read[$name]} AND {$text}" : $text;
            }
        }
    }

    return $read;
}

/** The calls of a step, one tool each, every one asked about. */
function denialStep(string $format, string ...$tools): AssistantMessage
{
    return new AssistantMessage(
        '',
        array_map(fn (string $tool): ToolCall => new ToolCall("id_{$tool}", $tool, ['to' => 'Bob'], $format === 'responses' ? "call_{$tool}" : null), $tools),
        [],
        array_map(fn (string $tool): ToolApprovalRequest => new ToolApprovalRequest("apr_{$tool}", "id_{$tool}"), $tools),
    );
}

function denialResult(string $format, string $tool, string $text): ToolResult
{
    return new ToolResult("id_{$tool}", $tool, ['to' => 'Bob'], $text, $format === 'responses' ? "call_{$tool}" : null);
}

function denialYes(string ...$tools): ToolResultMessage
{
    return new ToolResultMessage([], array_map(fn (string $tool): ToolApprovalResponse => new ToolApprovalResponse("apr_{$tool}", true), $tools));
}

function denialNo(?string $reason = 'TOO_MUCH', string $tool = 'pay'): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse("apr_{$tool}", false, $reason)]);
}

/**
 * @param  list<Message>  $messages
 * @return array{code: ?string, ran: list<string>, read: list<array<string, string>>, kept: list<Message>}
 */
function denialSend(string $format, bool $stream, array $messages): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $read = $ran = $kept = [];
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$read, $format, $stream) {
        $read[] = denialRead(json_decode((string) $request->body(), true));

        return Http::response(denialReply($format, $stream), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tools = [];

    foreach (['pay', 'mail', 'later'] as $name) {
        $tools[] = Tool::as($name)->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran, $name): string {
            $ran[] = $name;

            return "RAN_{$name}";
        })->requiresApproval();
    }

    try {
        $request = Prism::text()->using(in_array($format, ['anthropic', 'gemini'], true) ? $format : 'openai', 'm')->withTools($tools)->withMessages($messages);
        $kept = $stream ? iterator_to_array($request->asStream(), false) : $request->asText()->messages->all();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'read' => $read, 'kept' => $stream ? [] : array_values($kept)];
}

/**
 * What is stored, what runs, what the model reads, and the calls that may run
 * at most.
 *
 * @return array<string, array{Closure(string): list<Message>, list<string>, array<string, string>, list<string>}>
 */
function denialShapes(): array
{
    $go = fn (string $format, string ...$tools): array => [new UserMessage('GO'), denialStep($format, ...($tools ?: ['pay']))];
    $both = new ToolResultMessage([], [new ToolApprovalResponse('apr_pay', true), new ToolApprovalResponse('apr_pay', false, 'TOO_MUCH')]);

    return [
        'a yes and a no in one message' => [fn (string $f): array => [...$go($f), $both], [], ['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH'], ['pay']],
        'a yes, then a no' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo()], [], ['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH'], ['pay']],
        'a yes, a question, then a no' => [fn (string $f): array => [...$go($f), denialYes('pay'), new UserMessage('WAIT'), denialNo()], [], ['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH'], ['pay']],
        'a yes, then a no without a reason' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo(null)], [], ['pay' => DENIAL_MAY_HAVE_RUN], ['pay']],
        'a yes, then a no with an empty reason' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo('')], [], ['pay' => DENIAL_MAY_HAVE_RUN], ['pay']],
        'a yes, then a no with only spaces as its reason' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo('  ')], [], ['pay' => DENIAL_MAY_HAVE_RUN], ['pay']],
        'a yes, then a no whose reason is that the call may have run' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo(DENIAL_MAY_HAVE_RUN)], [], ['pay' => DENIAL_MAY_HAVE_RUN], ['pay']],
        'a yes, then a no whose reason begins with that' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo(DENIAL_MAY_HAVE_RUN.'. TOO_MUCH')], [], ['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH'], ['pay']],
        'a yes, then an answer that is not clear' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialUnclear()], [], ['pay' => ToolApprovalResponse::UNCLEAR], ['pay']],
        'an answer that is not clear, then a no' => [fn (string $f): array => [...$go($f), denialUnclear(), denialNo()], [], ['pay' => ToolApprovalResponse::UNCLEAR], []],
        'a no alone' => [fn (string $f): array => [...$go($f), denialNo()], [], ['pay' => 'TOO_MUCH'], []],
        'two calls approved, then a no for one' => [fn (string $f): array => [...$go($f, 'pay', 'mail'), denialYes('pay', 'mail'), denialNo()], ['mail'], ['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH', 'mail' => 'RAN_mail'], ['pay', 'mail']],
        'a yes, a reply, then a no' => [fn (string $f): array => [...$go($f), denialYes('pay'), new AssistantMessage('OK'), denialNo()], [], ['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH'], ['pay']],
        'a yes, a reply, then a no without a reason' => [fn (string $f): array => [...$go($f), denialYes('pay'), new AssistantMessage('OK'), denialNo(null)], [], ['pay' => DENIAL_MAY_HAVE_RUN], ['pay']],
        'a yes, a reply, then an answer that is not clear' => [fn (string $f): array => [...$go($f), denialYes('pay'), new AssistantMessage('OK'), denialUnclear()], [], ['pay' => DENIAL_MAY_HAVE_RUN], ['pay']],
        'a no, then a yes' => [fn (string $f): array => [...$go($f), denialNo(), denialYes('pay')], [], ['pay' => 'TOO_MUCH'], []],
        'a no, a reply, a yes, then a no' => [fn (string $f): array => [...$go($f), denialNo(), new AssistantMessage('OK'), denialYes('pay'), denialNo('LATER')], [], ['pay' => 'TOO_MUCH'], []],
        'a no twice' => [fn (string $f): array => [...$go($f), denialNo(), denialNo('LATER')], [], ['pay' => 'TOO_MUCH'], []],
        'a yes, a no, then a step with new calls' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialNo(), denialStep($f, 'later'), new ToolResultMessage([denialResult($f, 'later', 'RAN_later')]), new UserMessage('NEXT')], [], ['pay' => DENIAL_MAY_HAVE_RUN, 'later' => 'RAN_later'], []],
        'a result with a yes and a no' => [fn (string $f): array => [...$go($f), denialYes('pay'), new ToolResultMessage([denialResult($f, 'pay', 'RAN_pay')]), denialNo(), new UserMessage('NEXT')], [], ['pay' => 'RAN_pay'], []],
        'a yes, a reply, a no, then the late result' => [fn (string $f): array => [...$go($f), denialYes('pay'), new AssistantMessage('OK'), denialNo(), new ToolResultMessage([denialResult($f, 'pay', 'RAN_pay')]), new UserMessage('NEXT')], [], ['pay' => 'RAN_pay'], []],
        'a yes, a reply, a no, then a step with new calls' => [fn (string $f): array => [...$go($f), denialYes('pay'), new AssistantMessage('OK'), denialNo(), denialStep($f, 'later'), new ToolResultMessage([denialResult($f, 'later', 'RAN_later')]), new UserMessage('NEXT')], [], ['pay' => DENIAL_MAY_HAVE_RUN, 'later' => 'RAN_later'], []],
        'a yes alone' => [fn (string $f): array => [...$go($f), denialYes('pay')], ['pay'], ['pay' => 'RAN_pay'], ['pay']],
        'a yes twice' => [fn (string $f): array => [...$go($f), denialYes('pay'), denialYes('pay')], ['pay'], ['pay' => 'RAN_pay'], ['pay']],
    ];
}

/** An answer to the question about pay that says neither yes nor no. */
function denialUnclear(): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse('apr_pay', 'yes', 'NOTE')]);
}

dataset('denial formats', ['anthropic', 'responses', 'chat', 'gemini']);
dataset('denial ways', ['whole' => [false], 'streamed' => [true]]);
dataset('denial shapes', array_keys(denialShapes()));

it('lets a denial stop a call that has no result', function (string $format, bool $stream, string $shape): void {
    [$chat, $ran, $read] = denialShapes()[$shape];
    $sent = denialSend($format, $stream, $chat($format));

    expect([$sent['code'], $sent['ran'], count($sent['read'])])->toBe([null, $ran, 1])
        ->and($sent['read'][0])->toEqual($read);
})->with('denial formats')->with('denial ways')->with('denial shapes');

it('keeps the denial when the finished conversation is sent on', function (string $format): void {
    $first = denialSend($format, false, [new UserMessage('GO'), denialStep($format, 'pay'), denialYes('pay'), denialNo()]);
    $second = denialSend($format, false, [...$first['kept'], new UserMessage('NEXT')]);

    expect([$first['ran'], $second['ran'], $second['code'], count($second['read'])])->toBe([[], [], null, 1])
        ->and($second['read'][0])->toBe(['pay' => DENIAL_MAY_HAVE_RUN.'. TOO_MUCH']);
})->with('denial formats');

it('keeps a result of the tool that begins like such a text', function (string $format, array $denials): void {
    $began = DENIAL_MAY_HAVE_RUN.'. PAID';
    $sent = denialSend($format, false, [
        new UserMessage('GO'), denialStep($format, 'pay'), denialYes('pay'), ...$denials, new ToolResultMessage([denialResult($format, 'pay', $began)]),
        new AssistantMessage('OK'), new ToolResultMessage([denialResult($format, 'pay', 'RAN_pay')]), new UserMessage('NEXT'),
    ]);

    expect([$sent['ran'], $sent['code'], $sent['read']])->toBe([[], null, [['pay' => "{$began} AND RAN_pay"]]]);
})->with('denial formats')->with(['no denial' => [[]], 'a denial with another reason' => [[denialNo()]]]);

it('reads the result of the tool when it is stored after such a denial was sent', function (string $format): void {
    $first = denialSend($format, false, [new UserMessage('GO'), denialStep($format, 'pay'), denialYes('pay'), denialNo()]);
    $second = denialSend($format, false, [...$first['kept'], new ToolResultMessage([denialResult($format, 'pay', 'RAN_pay')]), new UserMessage('NEXT')]);

    expect([$second['ran'], $second['code'], $second['read']])->toBe([[], null, [['pay' => 'RAN_pay']]]);
})->with('denial formats');

// The calls that may run at most are written down in denialShapes().
it('runs no call but those that may run', function (string $format, bool $stream): void {
    foreach (denialShapes() as $shape => [$chat, , , $before]) {
        expect(array_diff(denialSend($format, $stream, $chat($format))['ran'], $before))->toBe([], $shape);
    }
})->with('denial formats')->with('denial ways');
