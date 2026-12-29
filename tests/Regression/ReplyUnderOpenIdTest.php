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
 * A new reply brings a call under an id the conversation holds already. It
 * runs once every earlier call with that id has a result of its own. Read:
 * which tools ran, and what was sent.
 */

/** @return array{code: ?string, ran: list<string>, bodies: list<string>} */
function openIdSend(string $format, bool $stream, array $messages, ?string $calls, bool $offersSend = true, ?string $body = null): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $bodies = $ran = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $stream, $calls, $body) {
        $bodies[] = (string) $request->body();

        return Http::response($body !== null && count($bodies) === 1 ? $body : openIdReply($format, $stream, count($bodies) === 1 ? $calls : null), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tool = function (string $name) use (&$ran): \Prism\Prism\Tool {
        return Tool::as($name)->for('t')->withStringParameter('to', 't')->using(function (string $to = '') use (&$ran, $name): string {
            $ran[] = "{$name}:{$to}";

            return "{$name} did {$to}";
        });
    };
    $bare = function (string $name) use (&$ran): \Prism\Prism\Tool {
        return Tool::as($name)->for('t')->using(function () use (&$ran, $name): string {
            $ran[] = $name;

            return "{$name} answered";
        });
    };

    try {
        $request = Prism::text()->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withMaxSteps(3)->withMessages($messages)
            ->withTools([$tool('pay'), $tool('look'), $bare('ping'), $bare('pong'), ...($offersSend ? [$tool('send')->requiresApproval()] : [])]);
        $stream ? iterator_count($request->asStream()) : $request->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies];
}

function openIdReply(string $format, bool $stream, ?string $calls): array|string
{
    $arguments = '{"to":"NEW"}';

    // These three only ever end the conversation here.
    if ($format === 'ollama') {
        return json_encode(['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => 'DONE'], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
    }

    if ($format === 'gemini' || $format === 'vertex') {
        $data = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'DONE']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];

        return $stream ? 'data: '.json_encode($data)."\n\n" : $data;
    }

    if ($format === 'chat') {
        $call = ['id' => 'call_0', 'type' => 'function', 'function' => ['name' => $calls, 'arguments' => $arguments]];
        $says = $calls !== null ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [$stream ? ['index' => 0, ...$call] : $call]] : ['role' => 'assistant', 'content' => 'DONE'];
        $end = $calls !== null ? 'tool_calls' : 'stop';
        $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];

        return $stream
            ? 'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $says, 'finish_reason' => null]]])."\n\ndata: ".json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => $end]], 'usage' => $usage])."\n\ndata: [DONE]\n\n"
            : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => $says, 'finish_reason' => $end]], 'usage' => $usage];
    }

    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($format === 'anthropic' && ! $stream) {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [$calls !== null ? ['type' => 'tool_use', 'id' => 'call_0', 'name' => $calls, 'input' => ['to' => 'NEW']] : ['type' => 'text', 'text' => 'DONE']], 'stop_reason' => $calls !== null ? 'tool_use' : 'end_turn', 'usage' => $usage];
    }

    if ($format === 'anthropic') {
        return $sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $calls !== null ? ['type' => 'tool_use', 'id' => 'call_0', 'name' => $calls, 'input' => (object) []] : ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $calls !== null ? ['type' => 'input_json_delta', 'partial_json' => $arguments] : ['type' => 'text_delta', 'text' => 'DONE']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $calls !== null ? 'tool_use' : 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]);
    }

    $item = $calls
        ? ['type' => 'function_call', 'id' => 'fc_new', 'call_id' => 'call_0', 'status' => 'completed', 'name' => $calls, 'arguments' => $arguments]
        : ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]];
    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$item], 'usage' => $usage];

    return $stream ? $sse([
        ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
        ...($calls !== null ? [
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_new', 'arguments' => $arguments],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        ] : [['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE']]),
        ['type' => 'response.completed', 'response' => $response],
    ]) : $response;
}

/**
 * The stored conversations, by name. On Responses each call has an item id of
 * its own; the id a result pairs by is the same in the calls named alike.
 *
 * @return list<object>
 */
function openIdChat(string $format, string $row): array
{
    $call = fn (array|string $arguments, int $n, string $id = 'call_0', string $tool = 'pay'): ToolCall => $format === 'responses' ? new ToolCall("fc_{$n}", $tool, $arguments, $id) : new ToolCall($id, $tool, $arguments);
    $to = fn (string $who, int $n, string $id = 'call_0', string $tool = 'pay'): ToolCall => $call(['to' => $who], $n, $id, $tool);
    $says = fn (ToolCall ...$calls): AssistantMessage => new AssistantMessage('', array_values($calls));
    $asks = fn (ToolCall $one): AssistantMessage => new AssistantMessage('', [$one], [], [new ToolApprovalRequest('apr_1', $one->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $result = fn (ToolCall $one, string $text, ?array $arguments = null): ToolResult => new ToolResult($one->id, $one->name, $arguments ?? $one->argumentsForResult(), $text, $one->resultId);
    $gives = fn (ToolResult ...$results): ToolResultMessage => new ToolResultMessage(array_values($results));
    $done = fn (ToolCall ...$calls): ToolResultMessage => $gives(...array_map(fn (ToolCall $one): ToolResult => $result($one, 'RESULT_'.($one->argumentsForResult()['to'] ?? 'NONE')), array_values($calls)));
    $decides = fn (bool $approved): ToolResultMessage => new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $approved)]);
    $next = new UserMessage('NEXT');
    [$ann, $bob, $annAgain] = [$to('Ann', 1), $to('Bob', 2), $to('Ann', 3)];
    [$none, $noneAgain, $unreadable] = [$call([], 1), $call([], 2), $call('{"to":', 1)];
    $cid = $to('Cid', 4, 'call_9', 'look');
    $other = [$says($cid), $done($cid), $next];
    $waiting = $to('Eve', 5, 'call_0', 'send');
    $answered = $gives($result($waiting, 'send did Eve'));

    return [new UserMessage('GO'), ...match ($row) {
        // The id is open.
        'one call, no result' => [$says($ann), $next],
        'two in one turn, one result' => [$says($ann, $bob), $done($ann), $next],
        'first open, second answered' => [$says($ann), $next, $says($bob), $done($bob), $next],
        'two open, one result later' => [$says($ann), $next, $says($annAgain), $next, $done($ann), $next],
        'first open, second answered, a late result that fits the second' => [$says($ann), $next, $says($bob), $done($bob), $next, ...$other, $gives($result($bob, 'LATE')), $next],
        'first open, second answered, a late result without arguments' => [$says($ann), $next, $says($bob), $done($bob), $next, ...$other, $gives($result($ann, 'LATE', [])), $next],
        'the same, one item id for both calls' => [$says($ann), $next, $says($to('Bob', 1)), $done($to('Bob', 1)), $next, ...$other, $gives($result($ann, 'LATE', [])), $next],
        'first open, second answered, a late result of the first with the arguments of the second' => [$says($ann), $next, $says($bob), $done($bob), $next, ...$other, $gives($result($ann, 'LATE', ['to' => 'Bob'])), $next],
        'first open, second answered, a late result of the first for another tool' => [$says($ann), $next, $says($bob), $done($bob), $next, ...$other, $gives(new ToolResult($ann->id, 'look', ['to' => 'Ann'], 'LATE', $ann->resultId)), $next],
        'two in one turn, two results without arguments' => [$says($ann, $annAgain), $gives($result($ann, 'ONE', []), $result($annAgain, 'TWO', [])), $next],
        'two answered, a third open' => [$says($ann), $done($ann), $next, $says($bob), $done($bob), $next, $says($annAgain), $next],
        // The id is free.
        'both answered' => [$says($ann), $done($ann), $next, $says($bob), $done($bob), $next],
        'three answered' => [$says($ann), $done($ann), $next, $says($bob), $done($bob), $next, $says($annAgain), $done($annAgain), $next],
        'two in one turn, own ids' => [$says($ann, $to('Bob', 2, 'call_1')), $done($ann, $to('Bob', 2, 'call_1')), $next],
        'one call, its result after a user message' => [$says($ann), $next, $done($ann), $next],
        'one open, its result after another step' => [$says($ann), $next, ...$other, $done($ann), $next],
        'one call, two results' => [$says($ann), $gives($result($ann, 'ONE'), $result($ann, 'TWO')), $next],
        'two in one turn, equal arguments, two results' => [$says($ann, $annAgain), $gives($result($ann, 'ONE'), $result($annAgain, 'TWO')), $next],
        'two in one turn, a fitting result for each' => [$says($ann, $bob), $done($ann, $bob), $next],
        'two in one turn without arguments, two results without' => [$says($none, $noneAgain), $gives($result($none, 'ONE'), $result($noneAgain, 'TWO')), $next],
        'two in one turn, one unreadable, a fitting result for each' => [$says($unreadable, $bob), $gives($result($unreadable, 'ONE'), $result($bob, 'TWO')), $next],
        'first open, second answered, a late result that fits the first' => [$says($ann), $next, $says($bob), $done($bob), $next, ...$other, $gives($result($ann, 'LATE')), $next],
        'first open, second answered, a late result that fits both' => [$says($ann), $next, $says($annAgain), $done($annAgain), $next, ...$other, $gives($result($ann, 'LATE')), $next],
        'first open, second answered, the result of the first directly after' => [$says($ann), $next, $says($bob), $done($bob), $gives($result($ann, 'LATE')), $next],
        'first open, second answered, a result that fits the second directly after' => [$says($ann), $next, $says($bob), $done($bob), $gives($result($bob, 'LATE')), $next],
        'twice a call and a result without arguments' => [$says($ann), $gives($result($ann, 'ONE', [])), $next, $says($bob), $gives($result($bob, 'TWO', [])), $next],
        'twice a call, a user message and a result without arguments' => [$says($ann), $next, $gives($result($ann, 'ONE', [])), $next, $says($bob), $next, $gives($result($bob, 'TWO', [])), $next],
        'only a result, its call cut away' => [$done($ann), $next],
        'a result without its call, then answered again' => [$done($ann), $next, $says($bob), $done($bob), $next],
        // A person was asked.
        'first waits' => [$asks($waiting), $next],
        'first waits, second answered' => [$asks($waiting), $next, $says($bob), $done($bob), $next],
        'closed by Prism' => [$asks($waiting), $gives($result($waiting, 'No approval response provided')), $next],
        'closed by a later step' => [$asks($waiting), $gives($result($waiting, 'Tool call was not run because a later step replaced it')), $next, $says($bob), $done($bob), $next],
        'first waits, yes' => [$asks($waiting), $decides(true)],
        'first waits, second answered, yes' => [$asks($waiting), $decides(true), $next, $says($bob), $done($bob), $next],
        'closed by Prism, then a yes' => [$asks($waiting), $gives($result($waiting, 'No approval response provided')), $decides(true)],
        'closed by a later step, then a yes' => [$asks($waiting), $gives($result($waiting, 'Tool call was not run because a later step replaced it')), $next, $says($bob), $done($bob), $decides(true)],
        'an approval id asked twice, yes' => [$asks($waiting), $decides(true), $answered, $next, $asks($to('Fay', 6, 'call_1', 'send')), $decides(true)],
        // The old result stands before the first turn with calls.
        'cut away, then one waits, yes' => [$done($ann), $next, $asks($waiting), $decides(true)],
        'cut away, then one waits, no' => [$done($ann), $next, $asks($waiting), $decides(false)],
        'cut away, then one waits, no answer' => [$done($ann), $next, $asks($waiting), $next],
        'one of the same tool cut away, then one waits, yes' => [$done($to('Ann', 1, 'call_0', 'send')), $next, $asks($waiting), $decides(true)],
        'one of the same tool cut away, then one waits, no' => [$done($to('Ann', 1, 'call_0', 'send')), $next, $asks($waiting), $decides(false)],
        'cut away, then one ran, sent again' => [$done($ann), $next, $asks($waiting), $decides(true), $answered, $next],
    }];
}

function openIdWrites(string $format, bool $stream, string $row, array $sent): void
{
    if (getenv('KIT') === '1') {
        file_put_contents((string) getenv('KIT_ROWS'), json_encode(['format' => $format, 'stream' => $stream, 'row' => $row, 'ran' => $sent['ran'], 'code' => $sent['code'], 'requests' => count($sent['bodies']), 'first_body' => $sent['bodies'][0] ?? null])."\n", FILE_APPEND);
    }
}

$formats = ['chat', 'anthropic', 'responses'];
$ways = ['whole' => [false], 'streamed' => [true]];

// The kit runs these six first, on every version: a plain first reply is handed over.
it('hands over a plain reply', function (string $format, bool $stream): void {
    $sent = openIdSend($format, $stream, [new UserMessage('GO')], calls: 'pay');
    openIdWrites($format, $stream, 'plain', $sent);

    expect($sent['ran'])->toBe(['pay:NEW'], 'not exactly the new call')->and($sent['code'])->toBeNull('refused')->and($sent['bodies'])->toHaveCount(2);
})->with($formats)->with($ways);

it('runs nothing under an id that is still open', function (string $format, bool $stream, string $row): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: 'pay');
    openIdWrites($format, $stream, $row, $sent);

    expect($sent['ran'])->toBe([], 'a tool ran under an open id')
        ->and($sent['code'])->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result']);
})->with($formats)->with($ways)->with([
    'one call, no result', 'two in one turn, one result', 'first open, second answered', 'two open, one result later',
    'first open, second answered, a late result that fits the second', 'the same, one item id for both calls',
    'first open, second answered, a late result of the first with the arguments of the second', 'first open, second answered, a late result of the first for another tool',
    'two answered, a third open', 'first open, second answered, a result that fits the second directly after',
]);

// On Responses a result also carries the item id of its call. Elsewhere the
// calls share the only id there is, and a result without arguments fits none.
it('gives a result without arguments to the one call whose item id it carries', function (string $format, bool $stream, string $row): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: 'pay');
    openIdWrites($format, $stream, $row, $sent);

    if ($format !== 'responses') {
        expect($sent['ran'])->toBe([], 'a tool ran under an open id')->and($sent['code'])->toBe('duplicate_tool_call_id');

        return;
    }

    expect($sent['ran'])->toBe(['pay:NEW'], 'not exactly the new call')->and($sent['code'])->toBeNull('refused')->and($sent['bodies'])->toHaveCount(2);
})->with($formats)->with($ways)->with(['first open, second answered, a late result without arguments', 'two in one turn, two results without arguments']);

it('sends such a late result directly after its call', function (bool $stream): void {
    $sent = openIdSend('responses', $stream, openIdChat('responses', 'first open, second answered, a late result without arguments'), calls: 'pay');
    openIdWrites('responses', $stream, 'a late result without arguments, its place', $sent);

    $items = array_values(array_filter(json_decode($sent['bodies'][0] ?? '[]', true)['input'] ?? [], fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call')));

    expect(array_map(fn (array $item): string => $item['output'] ?? $item['id'], $items))->toBe(['fc_1', 'LATE', 'fc_2', 'RESULT_Bob', 'fc_4', 'RESULT_Cid'], 'the result stands elsewhere');
})->with($ways);

it('runs nothing under the id of a call that waits for a tool this request does not offer', function (string $format, bool $stream): void {
    $sent = openIdSend($format, $stream, openIdChat($format, 'first waits, second answered'), calls: 'pay', offersSend: false);
    openIdWrites($format, $stream, 'first waits, second answered, not offered', $sent);

    expect($sent['ran'])->toBe([], 'a tool ran under an open id')
        ->and($sent['code'])->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result']);
})->with($formats)->with($ways);

it('runs the new call once every earlier one has a result of its own', function (string $format, bool $stream, string $row): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: 'pay');
    openIdWrites($format, $stream, $row, $sent);

    expect($sent['ran'])->toBe(['pay:NEW'], 'not exactly the new call')->and($sent['code'])->toBeNull('refused')->and($sent['bodies'])->toHaveCount(2);
})->with($formats)->with($ways)->with([
    'both answered', 'three answered', 'two in one turn, own ids', 'one call, its result after a user message', 'one open, its result after another step',
    'one call, two results', 'two in one turn, equal arguments, two results', 'two in one turn, a fitting result for each',
    'two in one turn without arguments, two results without', 'two in one turn, one unreadable, a fitting result for each',
    'first open, second answered, a late result that fits the first', 'first open, second answered, a late result that fits both',
    'first open, second answered, the result of the first directly after',
    'twice a call and a result without arguments', 'twice a call, a user message and a result without arguments',
    'only a result, its call cut away', 'a result without its call, then answered again',
]);

it('never runs a waiting call without a yes, and the id is free once a text answers it', function (string $format, bool $stream, string $row): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: 'pay');
    openIdWrites($format, $stream, $row, $sent);

    expect($sent['ran'])->toBe(['pay:NEW'], 'not exactly the new call')->and($sent['code'])->toBeNull('refused');
})->with($formats)->with($ways)->with(['first waits', 'first waits, second answered', 'closed by Prism', 'closed by a later step']);

it('runs after a yes only the call it was given for', function (string $format, bool $stream, string $row, array $ran): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: null);
    openIdWrites($format, $stream, $row, $sent);

    expect($sent['ran'])->toBe($ran, 'not exactly the call that was approved')->and($sent['code'])->toBeNull('refused');
})->with($formats)->with($ways)->with([
    'the newest call' => ['first waits, yes', ['send:Eve']],
    'a call that a later one replaced' => ['first waits, second answered, yes', []],
    'a call that Prism has answered' => ['closed by Prism, then a yes', []],
    'a call answered because a later one replaced it' => ['closed by a later step, then a yes', []],
    'an approval id that was asked twice' => ['an approval id asked twice, yes', []],
]);

it('leaves a result whose call was cut away out of what a later call gets', function (string $format, bool $stream, string $row, array $ran, string $text): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: null);
    openIdWrites($format, $stream, $row, $sent);

    expect($sent['ran'])->toBe($ran, 'not exactly the call that was approved')
        ->and($sent['code'])->toBeNull('refused')
        ->and($sent['bodies'])->toHaveCount(1);

    // The old result stays before the call, and the call has its own after it.
    [$old, $call, $own] = [strpos($sent['bodies'][0], 'RESULT_Ann'), strpos($sent['bodies'][0], 'Eve'), strpos($sent['bodies'][0], $text)];

    expect(substr_count($sent['bodies'][0], 'RESULT_Ann'))->toBe(1)
        ->and($old !== false && $call !== false && $own !== false && $old < $call && $call < $own)->toBeTrue('the old result does not stand before the call, or the call has none of its own');
})->with($formats)->with($ways)->with([
    'a yes' => ['cut away, then one waits, yes', ['send:Eve'], 'send did Eve'],
    'a no' => ['cut away, then one waits, no', [], 'User denied tool execution'],
    'no answer' => ['cut away, then one waits, no answer', [], 'No approval response provided'],
    'sent again after the run' => ['cut away, then one ran, sent again', [], 'send did Eve'],
]);

// Gemini, Vertex and Ollama send a result under the name of its tool. The old
// one is of the same tool here.
it('keeps an old result away from a later call where names pair', function (string $format, bool $stream, string $row, array $ran, string $text): void {
    $sent = openIdSend($format, $stream, openIdChat($format, $row), calls: null);
    openIdWrites($format, $stream, $row, $sent);

    expect($sent['ran'])->toBe($ran, 'not exactly the call that was approved')
        ->and($sent['code'])->toBeNull('refused')
        ->and($sent['bodies'])->toHaveCount(1);

    // The old result stays before the call, and the call has its own after it.
    [$old, $call, $own] = [strpos($sent['bodies'][0], 'RESULT_Ann'), strpos($sent['bodies'][0], 'Eve'), strpos($sent['bodies'][0], $text)];

    expect(substr_count($sent['bodies'][0], 'RESULT_Ann'))->toBe(1)
        ->and($old !== false && $call !== false && $own !== false && $old < $call && $call < $own)->toBeTrue('the old result does not stand before the call, or the call has none of its own');
})->with(['gemini', 'vertex', 'ollama'])->with($ways)->with([
    'a yes' => ['one of the same tool cut away, then one waits, yes', ['send:Eve'], 'send did Eve'],
    'a no' => ['one of the same tool cut away, then one waits, no', [], 'User denied tool execution'],
]);

it('asks for a call that arrives under the id of a result whose call was cut away', function (string $format, bool $stream): void {
    $sent = openIdSend($format, $stream, openIdChat($format, 'only a result, its call cut away'), calls: 'send');
    openIdWrites($format, $stream, 'only a result, its call cut away, a call that needs a yes arrives', $sent);

    expect($sent['ran'])->toBe([], 'a call ran without a yes')->and($sent['code'])->toBeNull('refused')->and($sent['bodies'])->toHaveCount(1);
})->with($formats)->with($ways);

/**
 * A Responses stream whose completed event leaves the status of the response
 * out. Each call is opened, gets its arguments, and has its own item finished
 * or not.
 *
 * @param  list<array{array<string, mixed>, bool}>  $calls
 * @param  list<array<string, mixed>>  $listed
 */
function openIdWithoutStatus(array $calls, array $listed): string
{
    $events = [];

    foreach ($calls as $at => [$item, $finished]) {
        $events[] = ['type' => 'response.output_item.added', 'output_index' => $at, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']];

        if ($item['arguments'] !== '') {
            $events[] = ['type' => 'response.function_call_arguments.delta', 'output_index' => $at, 'item_id' => $item['id'], 'delta' => $item['arguments']];
        }

        if ($finished) {
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $at, 'item' => [...$item, 'status' => 'completed']];
        }
    }

    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
        ...$events,
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'output' => $listed, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
    ]));
}

$ping = ['type' => 'function_call', 'id' => 'fc_new', 'call_id' => 'call_0', 'name' => 'ping', 'arguments' => ''];
$completed = [...$ping, 'status' => 'completed'];
$text = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'HERE', 'annotations' => []]]];
$first = fn (string $arguments, string $tool = 'pay'): array => ['type' => 'function_call', 'id' => 'fc_first', 'call_id' => 'call_1', 'name' => $tool, 'arguments' => $arguments];

it('runs a call of a completed event without a status only when its own item was finished and the event lists a completed call last', function (array $calls, array $listed, array $ran): void {
    $sent = openIdSend('responses', true, [new UserMessage('GO')], calls: null, body: openIdWithoutStatus($calls, $listed));
    openIdWrites('responses', true, (string) $this->dataName(), $sent);

    expect($sent['ran'])->toBe($ran, 'not exactly the finished call')->and($sent['code'])->toBeNull('refused');
})->with([
    'item finished, listed as completed' => [[[$ping, true]], [$completed], ['ping']],
    // Two calls, and the event lists only the last one as completed.
    'first finished, whole arguments' => [[[$first('{"to":"Ann"}'), true], [$ping, true]], [$first('{"to":"Ann"}'), $completed], ['pay:Ann', 'ping']],
    'first finished, no arguments' => [[[$first('', 'pong'), true], [$ping, true]], [$first('', 'pong'), $completed], ['pong', 'ping']],
    'first finished, half its arguments' => [[[$first('{"to":"An'), true], [$ping, true]], [$first('{"to":"An'), $completed], ['ping']],
]);

it('fails a completed event without a status that would leave out a call', function (array $calls, array $listed): void {
    $sent = openIdSend('responses', true, [new UserMessage('GO')], calls: null, body: openIdWithoutStatus($calls, $listed));
    openIdWrites('responses', true, (string) $this->dataName(), $sent);

    expect($sent['ran'])->toBe([], 'a call ran')->and($sent['code'])->toBe('stream_decode_error');
})->with([
    'item not finished, listed as completed' => [[[$ping, false]], [$completed]],
    'item not finished, listed without a status' => [[[$ping, false]], [$ping]],
    'item not finished, not listed' => [[[$ping, false]], []],
    'item finished, listed without a status' => [[[$ping, true]], [$ping]],
    'item finished, not listed' => [[[$ping, true]], []],
    'item finished, listed as completed, but not last' => [[[$ping, true]], [$completed, $text]],
    'first not finished, whole arguments' => [[[$first('{"to":"Ann"}'), false], [$ping, true]], [$first('{"to":"Ann"}'), $completed]],
    'first not finished, no arguments' => [[[$first('', 'pong'), false], [$ping, true]], [$first('', 'pong'), $completed]],
    'first not finished, half its arguments' => [[[$first('{"to":"An'), false], [$ping, true]], [$first('{"to":"An'), $completed]],
]);
