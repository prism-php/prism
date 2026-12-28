<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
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
 * Anthropic runs its own tools and answers them itself. A stored block of such
 * a tool under the id of a call the application answers is refused before the
 * approved tool runs. Every row counts the tool's runs and the requests.
 */

/**
 * @param  list<object>  $messages
 * @return array{code: ?string, ran: int, sent: int}
 */
function serverIdSend(string $mode, array $messages): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    $text = '{"a":"done"}';
    $reply = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $events = [
        ['type' => 'message_start', 'message' => [...$reply, 'content' => [], 'stop_reason' => null]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ];
    $sent = $ran = 0;
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function () use (&$sent, $mode, $reply, $events) {
        $sent++;

        return $mode === 'stream'
            ? Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($reply);
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return "PAID_{$to}";
    })->requiresApproval();
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using('anthropic', 'm')->withTools([$pay])->withMaxSteps(3)->withMessages($messages);

    try {
        match ($mode) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'sent' => $sent];
}

/**
 * A search the provider ran, stored in one of the two forms, and a payment the
 * person has approved.
 *
 * @param  string  $use  the id of the stored tool use
 * @param  string  $answers  the id the stored result names
 * @return list<object>
 */
function serverIdChat(string $form, string $place, string $use, string $answers): array
{
    $search = ['type' => 'server_tool_use', 'id' => $use, 'name' => 'web_search', 'input' => ['query' => 'q']];
    $found = ['type' => 'web_search_tool_result', 'tool_use_id' => $answers, 'content' => []];
    $store = fn (array $calls): array => $form === 'blocks'
        ? ['content_blocks' => [$search, $found, ...$calls]]
        : ['provider_tool_calls' => [[...$search, 'input' => '{"query":"q"}']], 'provider_tool_results' => [$found]];
    $call = new ToolCall('toolu_1', 'pay', ['to' => 'Bob']);
    $block = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => ['to' => 'Bob']];
    $asked = [new ToolApprovalRequest('apr_1', 'toolu_1')];
    $yes = new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]);

    return $place === 'the same turn'
        ? [new UserMessage('GO'), new AssistantMessage('', [$call], $store([$block]), $asked), $yes]
        : [new UserMessage('LOOK'), new AssistantMessage('', [], $store([])), new UserMessage('GO'), new AssistantMessage('', [$call], [], $asked), $yes];
}

dataset('server tool forms', ['blocks', 'lists']);
dataset('server tool places', ['the same turn', 'an earlier turn']);
dataset('server tool modes', ['text', 'structured', 'stream']);

it('runs no tool and sends nothing when a stored server tool block has the id of the approved call, nor on a second try', function (string $mode, string $form, string $place, string $use, string $answers): void {
    $chat = serverIdChat($form, $place, $use, $answers);

    expect([serverIdSend($mode, $chat), serverIdSend($mode, $chat)])->toBe(array_fill(0, 2, ['code' => 'duplicate_tool_call_id', 'ran' => 0, 'sent' => 0]));
})->with('server tool modes')->with('server tool forms')->with('server tool places')->with([
    'its result' => ['srvtoolu_1', 'toolu_1'],
    'its use' => ['toolu_1', 'srvtoolu_1'],
    'both' => ['toolu_1', 'toolu_1'],
]);

// The neighbour of every row above: only the id differs.
it('runs the approved call once when the server tool has an id of its own', function (string $mode, string $form, string $place): void {
    expect(serverIdSend($mode, serverIdChat($form, $place, 'srvtoolu_1', 'srvtoolu_1')))->toBe(['code' => null, 'ran' => 1, 'sent' => 1]);
})->with('server tool modes')->with('server tool forms')->with('server tool places');

// The same chats when no tool runs: a no, or a yes to a call that has its result.
it('sends a stored server tool block with the id of a call when no tool runs, and again on a second try', function (string $mode, string $form, string $place, string $use, string $answers, object $answer): void {
    $chat = [...array_slice(serverIdChat($form, $place, $use, $answers), 0, -1), $answer];

    expect([serverIdSend($mode, $chat), serverIdSend($mode, $chat)])->toBe(array_fill(0, 2, ['code' => null, 'ran' => 0, 'sent' => 1]));
})->with('server tool modes')->with('server tool forms')->with('server tool places')->with([
    'its result' => ['srvtoolu_1', 'toolu_1'],
    'its use' => ['toolu_1', 'srvtoolu_1'],
    'both' => ['toolu_1', 'toolu_1'],
])->with([
    'a no' => [new ToolResultMessage([], [new ToolApprovalResponse('apr_1', false)])],
    'a yes and its result' => [new ToolResultMessage([new ToolResult('toolu_1', 'pay', ['to' => 'Bob'], 'PAID_Bob')], [new ToolApprovalResponse('apr_1', true)])],
]);
