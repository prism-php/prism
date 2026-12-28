<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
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

/*
 * A stored call whose arguments were not a JSON object can hold them as one
 * string argument, `raw` or `input`, beside the provider's own block or item,
 * which holds that same text. Such a call never runs. Once it has its one
 * result it is sent with no arguments, beside that result, and the conversation
 * goes on. The provider's stored form decides, never the name of the argument.
 * Every row reads what ran and the bodies of the requests.
 */

const UNREADABLE = '{"city": "Par';

/** A reply in text, whole or streamed. */
function unreadableReply(string $format, bool $stream): string
{
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));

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

/**
 * The turn as it was stored: the call holds the text under $key, the
 * provider's block or item holds it as $stored.
 *
 * @param  list<ToolApprovalRequest>  $requests
 */
function unreadableTurn(string $format, string $key = 'input', ?string $stored = null, string $held = UNREADABLE, array $requests = []): AssistantMessage
{
    $stored ??= UNREADABLE;

    return $format === 'responses'
        ? new AssistantMessage('', [new ToolCall('fc_1', 'translate', [$key => $held], 'call_1')], ['output_items' => [['id' => 'fc_1', 'type' => 'function_call', 'call_id' => 'call_1', 'name' => 'translate', 'arguments' => $stored]]], $requests)
        : new AssistantMessage('', [new ToolCall('call_1', 'translate', [$key => $held])], ['content_blocks' => [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'translate', 'input' => json_decode($stored, true) ?? $stored]], 'stop_reason' => 'tool_use'], $requests);
}

function unreadableResult(string $format, string $text, string $name = 'translate'): ToolResult
{
    return new ToolResult($format === 'responses' ? 'fc_1' : 'call_1', $name, [], $text, $format === 'responses' ? 'call_1' : null);
}

/**
 * @param  list<object>  $messages
 * @return array{ran: list<string>, sent: int, code: ?string, message: ?string, wire: list<string>, bodies: string}
 */
function unreadableSend(string $format, string $mode, array $messages, bool $gated = true): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = [];
    $ran = [];
    $error = null;
    Http::fake(function ($request) use (&$bodies, $format, $mode) {
        $bodies[] = $request->body();

        return Http::response(unreadableReply($format, $mode === 'stream'), 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('translate')->for('t')->withStringParameter('input', 't')->using(function (string $input) use (&$ran): string {
        $ran[] = $input;

        return 'RAN';
    });
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$gated ? $tool->requiresApproval() : $tool])->withMessages($messages);

    try {
        match ($mode) {
            'structured' => $pending->asStructured(),
            'stream' => iterator_to_array($pending->asStream(), false),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        $error = $e;
    }

    $wire = [];
    $body = $bodies === [] ? [] : json_decode((string) end($bodies));

    foreach ($body->messages ?? $body->input ?? [] as $item) {
        foreach (isset($item->type) && $item->type !== 'message' ? [$item] : (is_array($item->content) ? $item->content : []) as $part) {
            $line = match ($part->type) {
                'tool_use' => "call {$part->id} ".json_encode($part->input),
                'function_call' => "call {$part->call_id} {$part->arguments}",
                'tool_result' => "result {$part->tool_use_id} {$part->content}",
                'function_call_output' => "result {$part->call_id} {$part->output}",
                default => null,
            };

            if ($line !== null) {
                $wire[] = $line;
            }
        }
    }

    return ['ran' => $ran, 'sent' => count($bodies), 'code' => $error?->code(), 'message' => $error?->getMessage(), 'wire' => $wire, 'bodies' => implode("\n", $bodies)];
}

dataset('unreadable sends', function (): Generator {
    foreach (['anthropic', 'responses'] as $format) {
        foreach (['text', 'structured', 'stream'] as $mode) {
            yield "{$format}, {$mode}" => [$format, $mode];
        }
    }
});

const UNREADABLE_EXPIRED = 'Not run: the approval for tool translate was recorded by an earlier version and has expired. Call the tool again if it is still needed, and the person will be asked to approve it again.';

it('sends the call with no arguments beside its one result', function (string $format, string $mode, string $key, string $result): void {
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format, $key), new ToolResultMessage([unreadableResult($format, $result)]), new AssistantMessage('ok'), new UserMessage('next')], gated: false);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([[], 1, null])
        ->and($run['wire'])->toBe(['call call_1 {}', "result call_1 {$result}"])
        ->and($run['bodies'])->not->toContain('Par');
})->with('unreadable sends')->with(['input', 'raw'])->with(['an expired approval' => [UNREADABLE_EXPIRED], 'a denial' => ['User denied tool execution'], 'a tool that ran' => ['Bonjour']]);

it('goes on for three sends after the person answered', function (string $format, string $mode, bool $approved): void {
    $history = [new UserMessage('go'), unreadableTurn($format, requests: [new ToolApprovalRequest('apr_1', $format === 'responses' ? 'fc_1' : 'call_1')])];
    $text = $approved ? UNREADABLE_EXPIRED : 'Too risky';
    $decision = new ToolApprovalResponse('apr_1', $approved, $approved ? null : 'Too risky');
    $sends = [
        [...$history, new ToolResultMessage([], [$decision])],
        [...$history, new ToolResultMessage([unreadableResult($format, $text)], [$decision]), new AssistantMessage('ok'), new UserMessage('two')],
        [...$history, new ToolResultMessage([unreadableResult($format, $text)], [$decision]), new AssistantMessage('ok'), new UserMessage('two'), new AssistantMessage('ok'), new UserMessage('three')],
    ];

    foreach ($sends as $messages) {
        $run = unreadableSend($format, $mode, $messages);

        expect([$run['ran'], $run['sent'], $run['code'], $run['wire']])->toBe([[], 1, null, ['call call_1 {}', "result call_1 {$text}"]])
            ->and($run['bodies'])->not->toContain('Par');
    }
})->with('unreadable sends')->with(['a yes' => [true], 'a no' => [false]]);

it('never runs the call, also when its approval says the arguments are as sent', function (string $format, string $mode): void {
    $request = ToolApprovalRequest::fromArray(['approval_id' => 'apr_1', 'tool_call_id' => $format === 'responses' ? 'fc_1' : 'call_1', 'arguments_format' => ToolApprovalRequest::ARGUMENTS_AS_SENT]);
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format, requests: [$request]), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])]);

    expect([$run['ran'], $run['sent'], $run['code'], $run['wire']])->toBe([[], 1, null, ['call call_1 {}', 'result call_1 Tool call arguments for tool translate are not valid JSON']])
        ->and($run['bodies'])->not->toContain('Par');
})->with('unreadable sends');

it('goes on with a recorded turn whose call holds unreadable arguments as one text', function (string $mode): void {
    $assistant = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/anthropic/stored/unreadable-arguments-v0.151.1.json'), true)['rows'][1]['payload'];
    $turn = new AssistantMessage($assistant['content'], [new ToolCall($assistant['tool_calls'][0]['id'], $assistant['tool_calls'][0]['name'], $assistant['tool_calls'][0]['arguments'])], $assistant['additional_content'], [ToolApprovalRequest::fromArray($assistant['tool_approval_requests'][0])]);
    $run = unreadableSend('anthropic', $mode, [new UserMessage('Translate it.'), $turn, new ToolResultMessage([], [new ToolApprovalResponse($assistant['tool_approval_requests'][0]['approval_id'], true)])]);

    expect([$run['ran'], $run['sent'], $run['code'], $run['wire']])->toBe([[], 1, null, ['call toolu_1 {}', 'result toolu_1 '.UNREADABLE_EXPIRED]]);
})->with(['text', 'structured', 'stream']);

it('denies the call while its question has no answer', function (string $format, string $mode): void {
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format, requests: [new ToolApprovalRequest('apr_1', $format === 'responses' ? 'fc_1' : 'call_1')]), new UserMessage('next')]);

    expect([$run['ran'], $run['sent'], $run['code'], $run['wire']])->toBe([[], 1, null, ['call call_1 {}', 'result call_1 No approval response provided']])
        ->and($run['bodies'])->not->toContain('Par');
})->with('unreadable sends');

it('refuses the call while it has no result', function (string $format, string $mode): void {
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format), new UserMessage('next')], gated: false);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([[], 0, 'unreplayable_stored_content'])
        ->and($run['message'])->not->toContain('Par');
})->with('unreadable sends');

it('refuses the call when it has two results', function (string $format, string $mode): void {
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format), new ToolResultMessage([unreadableResult($format, 'one'), unreadableResult($format, 'two')])], gated: false);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([[], 0, 'unreplayable_stored_content']);
})->with('unreadable sends');

it('refuses the call when its result names another tool', function (string $format, string $mode): void {
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format), new ToolResultMessage([unreadableResult($format, 'one', 'other')])], gated: false);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([[], 0, 'unreplayable_stored_content']);
})->with('unreadable sends');

it('refuses the call when the stored content holds another text or another key holds it', function (string $format, string $mode, string $key, string $stored): void {
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format, $key, $stored), new ToolResultMessage([unreadableResult($format, 'one')])], gated: false);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([[], 0, 'unreplayable_stored_content']);
})->with('unreadable sends')->with(['another text' => ['input', '{"city": "Lon'], 'another key' => ['text', UNREADABLE]]);

dataset('texts of a complete call', ['plain text' => ['Good morning'], 'text that is not whole JSON' => [UNREADABLE]]);

it('sends a complete call with a parameter of that name as it is', function (string $format, string $mode, string $text): void {
    $arguments = (string) json_encode(['input' => $text]);
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format, 'input', $arguments, $text), new ToolResultMessage([unreadableResult($format, 'Bonjour')]), new UserMessage('next')], gated: false);

    expect([$run['ran'], $run['sent'], $run['code'], $run['wire']])->toBe([[], 1, null, ["call call_1 {$arguments}", 'result call_1 Bonjour']]);
})->with('unreadable sends')->with('texts of a complete call');

it('runs an approved complete call with a parameter of that name once', function (string $format, string $mode, string $text): void {
    $arguments = (string) json_encode(['input' => $text]);
    $request = ToolApprovalRequest::fromArray(['approval_id' => 'apr_1', 'tool_call_id' => $format === 'responses' ? 'fc_1' : 'call_1', 'arguments_format' => ToolApprovalRequest::ARGUMENTS_AS_SENT]);
    $run = unreadableSend($format, $mode, [new UserMessage('go'), unreadableTurn($format, 'input', $arguments, $text, [$request]), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])]);

    expect([$run['ran'], $run['sent'], $run['code'], $run['wire']])->toBe([[$text], 1, null, ["call call_1 {$arguments}", 'result call_1 RAN']]);
})->with('unreadable sends')->with('texts of a complete call');
