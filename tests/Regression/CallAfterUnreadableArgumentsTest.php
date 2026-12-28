<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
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
 * A call whose arguments could not be read has a recorded text as its result.
 * A later call of the same tool without arguments, under the same id, is a
 * call of its own: it is asked for, runs as it was shown, and each of the two
 * keeps its own result.
 */

const UNREAD_NOT_RUN = 'Tool call arguments for tool pay are not a JSON object';

function unreadCall(string $format, string $item, string|array $arguments): ToolCall
{
    return $format === 'responses' ? new ToolCall($item, 'pay', $arguments, 'call_0') : new ToolCall('call_0', 'pay', $arguments);
}

function unreadResult(string $format, string $item, string $text): ToolResultMessage
{
    return new ToolResultMessage([$format === 'responses' ? new ToolResult($item, 'pay', [], $text, 'call_0') : new ToolResult('call_0', 'pay', [], $text)]);
}

/** One reply: a call without arguments, or DONE. */
function unreadReply(string $format, bool $stream, bool $calls): array|string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'chat') {
        $says = $calls ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [[...($stream ? ['index' => 0] : []), 'id' => 'call_0', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{}']]]] : ['role' => 'assistant', 'content' => 'DONE'];
        $reply = ['id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
        $end = $calls ? 'tool_calls' : 'stop';

        return $stream
            ? $sse([[...$reply, 'choices' => [['index' => 0, 'delta' => $says, 'finish_reason' => null]]], [...$reply, 'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => $end]]]])."data: [DONE]\n\n"
            : [...$reply, 'choices' => [['index' => 0, 'message' => $says, 'finish_reason' => $end]]];
    }

    if ($format === 'anthropic') {
        $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage];
        $block = $calls ? ['type' => 'tool_use', 'id' => 'call_0', 'name' => 'pay', 'input' => (object) []] : ['type' => 'text', 'text' => $stream ? '' : 'DONE'];
        $stop = $calls ? 'tool_use' : 'end_turn';

        return $stream ? $sse([
            ['type' => 'message_start', 'message' => [...$message, 'content' => [], 'stop_reason' => null]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $block],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $calls ? ['type' => 'input_json_delta', 'partial_json' => '{}'] : ['type' => 'text_delta', 'text' => 'DONE']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]) : [...$message, 'content' => [$block], 'stop_reason' => $stop];
    }

    $item = $calls
        ? ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_0', 'status' => 'completed', 'name' => 'pay', 'arguments' => '{}']
        : ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]];
    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$item], 'usage' => $usage];

    return $stream ? $sse([
        ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
        ...($calls ? [
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{}'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        ] : [['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE']]),
        ['type' => 'response.completed', 'response' => $response],
    ]) : $response;
}

/**
 * @param  list<object>  $messages
 * @return array{code: ?string, ran: list<?string>, stored: list<object>, wire: list<string>}
 */
function unreadSend(string $format, bool $stream, array $messages, bool $calls = false): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = $ran = $stored = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $stream, $calls) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(unreadReply($format, $stream, $calls && count($bodies) === 1), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (?string $to = null) use (&$ran): string {
        $ran[] = $to;

        return 'PAID';
    })->requiresApproval();

    try {
        $pending = Prism::text()->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$pay])->withMaxSteps(3)->withMessages($messages);
        $stored = array_values($stream
            ? [...$messages, ...StreamedMessages::fromEvents(iterator_to_array($pending->asStream(), false))->all()]
            : $pending->asText()->messages->all());
    } catch (PrismException $e) {
        $code = $e->code();
    }

    // The last request, in its own order: each call, each result and what the user said.
    $wire = [];
    $walk = function (mixed $node) use (&$walk, &$wire): void {
        if (! is_array($node)) {
            return;
        }

        $type = $node['type'] ?? null;
        $result = in_array($type, ['tool_result', 'function_call_output'], true) || ($node['role'] ?? null) === 'tool';

        if ($result) {
            $said = $node['output'] ?? $node['content'];
            $wire[] = 'result '.(is_array($said) ? $said[0]['text'] : $said);

            return;
        }

        if (in_array($type, ['tool_use', 'function_call'], true) || ($type === 'function' && is_string($node['function']['arguments'] ?? null))) {
            $wire[] = 'call '.json_encode((object) (is_array($node['input'] ?? null) ? $node['input'] : json_decode((string) ($node['function']['arguments'] ?? $node['arguments']), true)));

            return;
        }

        foreach ($node as $key => $value) {
            in_array($key, ['text', 'content'], true) && is_string($value) ? $wire[] = $value : $walk($value);
        }
    };
    $last = $bodies === [] ? [] : $bodies[count($bodies) - 1];
    $walk($last['messages'] ?? $last['input'] ?? []);

    return ['code' => $code, 'ran' => $ran, 'stored' => $stored, 'wire' => $wire];
}

dataset('unread formats', ['chat' => ['chat'], 'responses' => ['responses'], 'anthropic' => ['anthropic']]);
dataset('unread sends', ['whole' => [false], 'streamed' => [true]]);
dataset('unread firsts', [
    'cut off, not run' => ['{"to":"Bob"', UNREAD_NOT_RUN],
    'lost, not run' => [[], UNREAD_NOT_RUN],
]);

it('asks for a later call without arguments and answers each call with its own result', function (string $format, bool $stream, string|array $first, string $text, bool $arrives, bool $approved): void {
    $chat = [new UserMessage('GO'), new AssistantMessage('', [unreadCall($format, 'fc_0', $first)]), unreadResult($format, 'fc_0', $text), new UserMessage('AND')];
    $second = unreadCall($format, 'fc_1', []);

    if ($arrives) {
        $asked = unreadSend($format, $stream, $chat, calls: true);
        expect([$asked['code'], $asked['ran']])->toBe([null, []]);
        $chat = $asked['stored'];
    } else {
        $chat[] = new AssistantMessage('', [$second], [], [new ToolApprovalRequest('apr_2', $second->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    }

    $newest = $chat[count($chat) - 1];
    $shown = $newest instanceof AssistantMessage ? $newest : new AssistantMessage('');
    // The person sees one open question, for a call without arguments.
    expect(count($shown->toolApprovalRequests))->toBe(1)
        ->and($shown->toolCalls[0]->arguments())->toBe([]);

    $sent = unreadSend($format, $stream, [...$chat, new ToolResultMessage([], [new ToolApprovalResponse(array_values($shown->toolApprovalRequests)[0]->approvalId, $approved)])]);
    $wire = ['GO', 'call {}', "result {$text}", 'AND', 'call {}', 'result '.($approved ? 'PAID' : 'User denied tool execution')];

    expect([$sent['code'], $sent['ran'], $sent['wire']])->toBe([null, $approved ? [null] : [], $wire]);

    // Sent once more, nothing runs again and each result stays with its call.
    $again = unreadSend($format, $stream, [...$sent['stored'], new UserMessage('LAST')]);

    expect([$again['code'], $again['ran'], $again['wire']])->toBe([null, [], [...$wire, 'DONE', 'LAST']]);
})->with('unread formats')->with('unread sends')->with('unread firsts')->with(['arrives' => [true], 'stored' => [false]])->with(['yes' => [true], 'no' => [false]]);

it('sends the later call with its own result, and the recorded text with the earlier one', function (string $format, bool $stream, string $text): void {
    $sent = unreadSend($format, $stream, [
        new UserMessage('GO'), new AssistantMessage('', [unreadCall($format, 'fc_0', '{"to":"Bob"')]), unreadResult($format, 'fc_0', $text), new UserMessage('AND'),
        new AssistantMessage('', [unreadCall($format, 'fc_1', [])]), unreadResult($format, 'fc_1', 'PAID'), new UserMessage('LAST'),
    ]);

    expect([$sent['code'], $sent['ran'], $sent['wire']])->toBe([null, [], ['GO', 'call {}', "result {$text}", 'AND', 'call {}', 'result PAID', 'LAST']]);
})->with('unread formats')->with('unread sends')->with([UNREAD_NOT_RUN]);
