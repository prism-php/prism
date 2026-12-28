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

// A stored denial under the id of a call, in place of the approval id, counts
// for the newest question about that call.

const ITS_CALL_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run. TOO_MUCH';

function itsCallReply(string $format, bool $stream): string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'gemini') {
        return (string) json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'DONE']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]);
    }

    if ($format === 'chat') {
        return (string) json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'DONE'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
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
function itsCallRead(array $body): array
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

/** @param  array<string, ?string>  $asks  by tool the approval id of its question, or null for a call without one */
function itsCallStep(string $format, array $asks): AssistantMessage
{
    $asked = array_filter($asks, is_string(...));

    return new AssistantMessage(
        '',
        array_map(fn (string $tool): ToolCall => new ToolCall("id_{$tool}", $tool, ['to' => 'Bob'], $format === 'responses' ? "call_{$tool}" : null), array_keys($asks)),
        [],
        array_map(fn (string $tool, string $id): ToolApprovalRequest => new ToolApprovalRequest($id, "id_{$tool}"), array_keys($asked), $asked),
    );
}

/** Called from inside PHP, so a value gets here as from a file without strict types. */
function itsCallAnswer(string $id, mixed $value): ToolResultMessage
{
    return new ToolResultMessage([], [(new ReflectionClass(ToolApprovalResponse::class))->newInstance($id, $value, $value === false ? 'TOO_MUCH' : null)]);
}

function itsCallResult(string $format, string $tool, string $text): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult("id_{$tool}", $tool, ['to' => 'Bob'], $text, $format === 'responses' ? "call_{$tool}" : null)]);
}

it('counts a denial under the id of a call for the newest question about it', function (string $format, bool $stream, Closure $stored, array $runs, array $reads): void {
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = new ArrayObject;
    $ran = new ArrayObject;
    Http::swap(new Factory);
    Http::fake(function ($request) use ($bodies, $format, $stream) {
        $bodies[] = $request->body();

        return Http::response(itsCallReply($format, $stream), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tools = array_map(function (string $name) use ($ran) {
        $tool = Tool::as($name)->for('p')->withStringParameter('to', 'to')->using(function (string $to) use ($ran, $name): string {
            $ran[] = $name;

            return "RAN_{$name}";
        });

        return $name === 'look' ? $tool : $tool->requiresApproval();
    }, ['pay', 'fee', 'look']);
    $request = Prism::text()->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withTools($tools)->withMessages([new UserMessage('GO'), ...$stored($format)]);
    $error = '';

    try {
        $stream ? iterator_to_array($request->asStream(), false) : $request->asText();
    } catch (Throwable $thrown) {
        $error = $thrown::class;
    }

    $seen = ['ran' => [...$ran], 'sent' => count($bodies), 'error' => $error, 'read' => array_merge([], ...array_map(fn (string $body): array => itsCallRead(json_decode($body, true)), [...$bodies]))];

    expect($seen)->toBe(['ran' => $runs, 'sent' => 1, 'error' => '', 'read' => $reads], (string) json_encode($seen));
})->with((function (): array {
    $paid = fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1']), itsCallAnswer('apr_1', true), itsCallResult($format, 'pay', 'PAID_1')];
    $states = [
        'behind the yes' => [fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1']), itsCallAnswer('apr_1', true), itsCallAnswer('id_pay', false)], [], [ITS_CALL_MAY_HAVE_RUN]],
        'before the yes' => [fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1']), itsCallAnswer('id_pay', false), itsCallAnswer('apr_1', true)], [], ['TOO_MUCH']],
        'an id used again, behind the newest question' => [fn (string $format): array => [...$paid($format), new UserMessage('NEXT'), itsCallStep($format, ['pay' => 'apr_2']), itsCallAnswer('apr_2', true), itsCallAnswer('id_pay', false)], [], ['PAID_1', ITS_CALL_MAY_HAVE_RUN]],
        'an id used again, before the newest question' => [fn (string $format): array => [...$paid($format), itsCallAnswer('id_pay', false), new UserMessage('NEXT'), itsCallStep($format, ['pay' => 'apr_2']), itsCallAnswer('apr_2', true)], ['pay'], ['PAID_1', 'RAN_pay']],
        'an answer that is not clear stops only that call' => [fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1', 'fee' => 'apr_2']), itsCallAnswer('apr_1', true), itsCallAnswer('apr_2', true), itsCallAnswer('id_pay', 'no')], ['fee'], ['Not approved: the stored answer was not a clear yes.', 'RAN_fee']],
        'a call nobody asked about' => [fn (string $format): array => [itsCallStep($format, ['look' => null, 'pay' => 'apr_1']), itsCallResult($format, 'look', 'SEEN'), itsCallAnswer('apr_1', true), itsCallAnswer('id_look', false)], ['pay'], ['SEEN', 'RAN_pay']],
        'the exact approval id of another question' => [fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1', 'fee' => 'id_pay']), itsCallAnswer('apr_1', true), itsCallAnswer('id_pay', false)], ['pay'], ['RAN_pay', 'TOO_MUCH']],
    ];
    $byCallId = [
        'its call_id, behind the yes' => [fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1']), itsCallAnswer('apr_1', true), itsCallAnswer('call_pay', false)], [], [ITS_CALL_MAY_HAVE_RUN]],
        'its call_id, before the yes' => [fn (string $format): array => [itsCallStep($format, ['pay' => 'apr_1']), itsCallAnswer('call_pay', false), itsCallAnswer('apr_1', true)], [], ['TOO_MUCH']],
    ];
    $rows = [];

    foreach ([['anthropic', false], ['anthropic', true], ['responses', false], ['responses', true], ['chat', false], ['gemini', false]] as [$format, $stream]) {
        foreach ([...$states, ...($format === 'responses' ? $byCallId : [])] as $name => $state) {
            $rows[$format.($stream ? ', streamed, ' : ', whole, ').$name] = [$format, $stream, ...$state];
        }
    }

    return $rows;
})());
