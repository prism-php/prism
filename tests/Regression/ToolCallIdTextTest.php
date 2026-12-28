<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The id of a tool call is used exactly as it came, whatever it holds. Two
 * calls whose ids differ only by spaces or invisible characters at their ends
 * are refused: on arrival always, stored while one of them has no result.
 * Every row reads what ran and the bodies of the requests.
 */

const ID_TEXT_FORMATS = ['anthropic', 'responses', 'chat', 'gemini'];

dataset('ids with such a character', [
    'leading space' => [' call_1'],
    'trailing space' => ['call_1 '],
    'a space at both ends' => [' call_1 '],
    'a mongolian vowel separator alone (U+180E)' => ["\u{180E}"],
    'trailing tab' => ["call_1\t"],
    'trailing newline' => ["call_1\n"],
    'trailing next line (U+0085)' => ["call_1\u{0085}"],
    'trailing no-break space' => ["call_1\u{00A0}"],
    'trailing ideographic space' => ["call_1\u{3000}"],
    'trailing zero-width space' => ["call_1\u{200B}"],
    'leading byte order mark' => ["\u{FEFF}call_1"],
    'NUL inside' => ["call\u{0000}_1"],
    'escape inside' => ["call\u{001B}_1"],
    'DEL inside' => ["call\u{007F}_1"],
    'C1 inside' => ["call\u{009B}_1"],
    'trailing left-to-right mark (U+200E)' => ["call_1\u{200E}"],
    'right-to-left mark inside (U+200F)' => ["call\u{200F}_1"],
    'right-to-left override inside (U+202E)' => ["call\u{202E}_1"],
    'left-to-right isolate inside (U+2066)' => ["call\u{2066}_1"],
    'arabic letter mark inside (U+061C)' => ["call\u{061C}_1"],
    'line separator inside (U+2028)' => ["call\u{2028}_1"],
    'paragraph separator inside (U+2029)' => ["call\u{2029}_1"],
    'trailing soft hyphen (U+00AD)' => ["call_1\u{00AD}"],
    'trailing combining grapheme joiner (U+034F)' => ["call_1\u{034F}"],
    'trailing hangul filler (U+3164)' => ["call_1\u{3164}"],
    'trailing variation selector (U+FE0F)' => ["call_1\u{FE0F}"],
    'trailing variation selector supplement (U+E0100)' => ["call_1\u{E0100}"],
    'trailing tag character (U+E0020)' => ["call_1\u{E0020}"],
    'leading word joiner (U+2060)' => ["\u{2060}call_1"],
    'trailing mongolian vowel separator (U+180E)' => ["call_1\u{180E}"],
    'trailing blank braille pattern (U+2800)' => ["call_1\u{2800}"],
    'leading null notehead (U+1D159)' => ["\u{1D159}call_1"],
]);

const ID_TEXT_ALIKE = 'Two tool calls in this conversation have ids that differ only by spaces or invisible characters at their ends, so an answer could reach the wrong one.';

dataset('ids that are sent', [
    'plain' => ['call_1'],
    'space inside' => ['call 1'],
    'zero-width space inside' => ["call\u{200B}1"],
    'astral' => ["call_\u{1F600}"],
    'accented' => ['café_1'],
]);

/** @return array<string, mixed> a whole reply: one call of `look` under the id, or text */
function idTextReply(string $format, ?string $id): array
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    return match ($format) {
        'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [$id === null ? ['type' => 'text', 'text' => 'done'] : ['type' => 'tool_use', 'id' => $id, 'name' => 'look', 'input' => ['q' => 'a']]], 'stop_reason' => $id === null ? 'end_turn' : 'tool_use', 'usage' => $usage],
        'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$id === null ? ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]] : ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => $id, 'name' => 'look', 'arguments' => '{"q":"a"}', 'status' => 'completed']], 'usage' => $usage],
        'chat' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => $id === null ? ['role' => 'assistant', 'content' => 'done'] : ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{"q":"a"}']]]], 'finish_reason' => $id === null ? 'stop' : 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        default => ['candidates' => [['content' => ['role' => 'model', 'parts' => [$id === null ? ['text' => 'done'] : ['functionCall' => ['id' => $id, 'name' => 'look', 'args' => ['q' => 'a']]]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]],
    };
}

/** @return array<string, mixed> a whole reply with two calls of `look` */
function idTextTwo(string $format, string $first, string $second): array
{
    $one = idTextReply($format, $first);
    $path = ['anthropic' => 'content', 'responses' => 'output', 'chat' => 'choices.0.message.tool_calls', 'gemini' => 'candidates.0.content.parts'][$format];
    $calls = [data_get($one, $path)[0], data_get(idTextReply($format, $second), $path)[0]];

    if ($format === 'responses') {
        $calls[1]['id'] = 'fc_2';
    }

    data_set($one, $path, $calls);

    return $one;
}

/**
 * @param  list<object>  $messages
 * @param  list<array<string, mixed>|string>  $replies  a string is the body of a stream
 * @param  string  $way  whole, structured or streamed
 * @return array{ran: int, sent: int, code: ?string, message: ?string}
 */
function idTextSend(string $format, array $messages, array $replies, bool $gated = false, string $way = 'whole'): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.gemini.api_key', 'k');
    $sequence = Http::sequence();

    foreach ($replies as $reply) {
        $sequence->push($reply, 200, is_string($reply) ? ['Content-Type' => 'text/event-stream'] : []);
    }

    Http::fake(['*' => $sequence]);
    $ran = 0;
    $error = null;
    $tool = Tool::as('look')->for('l')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'found';
    });

    try {
        $pending = ($way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
            ->using(['anthropic' => 'anthropic', 'gemini' => 'gemini'][$format] ?? 'openai', 'm')->withMaxSteps(3)
            ->withTools([$gated ? $tool->requiresApproval() : $tool])->withMessages($messages);

        match ($way) {
            'structured' => $pending->asStructured(),
            'streamed' => iterator_to_array($pending->asStream(), false),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        $error = $e;
    }

    return ['ran' => $ran, 'sent' => Http::recorded()->count(), 'code' => $error instanceof PrismException && method_exists($error, 'code') ? $error->code() : null, 'message' => $error?->getMessage()];
}

/** @return list<string> the ids of the calls and results in the last request, in order */
function idTextSent(string $format): array
{
    $body = Http::recorded()->last()[0]->data();
    $blocks = fn (string $key): array => array_column(array_merge(...array_map(fn (array $message): array => is_array($message['content']) ? $message['content'] : [], $body['messages'])), $key);

    return match ($format) {
        'anthropic' => [...$blocks('id'), ...$blocks('tool_use_id')],
        'responses' => array_column($body['input'], 'call_id'),
        'chat' => [...array_column(array_merge(...array_column($body['messages'], 'tool_calls')), 'id'), ...array_column($body['messages'], 'tool_call_id')],
        default => [], // Gemini: not read here.
    };
}

/** A stored call of `look` under the id. */
function idTextCall(string $format, string $item, string $id): ToolCall
{
    return $format === 'responses' ? new ToolCall($item, 'look', ['q' => $item], $id) : new ToolCall($id, 'look', ['q' => $item]);
}

/** @return list<object> a finished step */
function idTextDone(ToolCall ...$calls): array
{
    return [new AssistantMessage('', array_values($calls)), new ToolResultMessage(array_map(fn (ToolCall $call): ToolResult => new ToolResult($call->id, 'look', $call->arguments(), 'found', $call->resultId), array_values($calls)))];
}

/** @return list<object> a step that waits for a person, and the answer: yes, no or none */
function idTextWaiting(ToolCall $call, string $answer): array
{
    return [
        new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', $call->id)]),
        ...($answer === 'none' ? [new UserMessage('and?')] : [new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $answer === 'yes', $answer === 'yes' ? null : 'Not today.')])]),
    ];
}

/** @return list<object> two stored calls and one result, whose ids name one of them each */
function idTextCrossed(string $second): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'read', ['q' => 'a'], 'call_1'), new ToolCall('fc_2', 'read', ['q' => 'a'], $second)]),
        new ToolResultMessage([new ToolResult('fc_1', 'read', ['q' => 'a'], 'found', $second)]),
        new UserMessage('more'),
    ];
}

/** The first line of a failure is what was seen. */
function idTextExpect(array $seen, int $ran, int $sent, ?string $message = null): void
{
    expect($seen)->toBe(['ran' => $ran, 'sent' => $sent, 'code' => $message === null ? null : 'invalid_tool_call_id', 'message' => $message], (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
}

/** @return list<object> a stored step with the id on its call and its result */
function idTextHistory(string $format, string $id): array
{
    $itemId = $format === 'responses' ? 'fc_1' : $id;
    $callId = $format === 'responses' ? $id : null;

    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($itemId, 'look', ['q' => 'a'], $callId)]),
        new ToolResultMessage([new ToolResult($itemId, 'look', ['q' => 'a'], 'found', $callId)]),
    ];
}

it('sends a stored step under such an id as it is', function (string $format, string $id): void {
    $run = idTextSend($format, idTextHistory($format, $id), [idTextReply($format, null)]);

    idTextExpect($run, 0, 1);
    expect(idTextSent($format))->toBe($format === 'gemini' ? [] : [$id, $id]);
})->with(ID_TEXT_FORMATS)->with('ids with such a character');

it('runs the tool of a reply that uses such an id once, and sends the result under it', function (string $format, string $id): void {
    $run = idTextSend($format, [new UserMessage('go')], [idTextReply($format, $id), idTextReply($format, null)]);

    idTextExpect($run, 1, 2);
    expect(idTextSent($format))->toBe($format === 'gemini' ? [] : [$id, $id]);
})->with(ID_TEXT_FORMATS)->with('ids with such a character');

it('sends a Responses step whose item id is one', function (string $id): void {
    $run = idTextSend('responses', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($id, 'look', ['q' => 'a'], 'call_1')]),
        new ToolResultMessage([new ToolResult($id, 'look', ['q' => 'a'], 'found', 'call_1')]),
    ], [idTextReply('responses', null)]);

    idTextExpect($run, 0, 1);
    expect(idTextSent('responses'))->toBe(['call_1', 'call_1']);
})->with('ids with such a character');

it('runs an approved call stored under such an id once, and a denied one not at all', function (string $format, string $id, string $answer): void {
    $run = idTextSend($format, [new UserMessage('go'), ...idTextWaiting(idTextCall($format, 'fc_1', $id), $answer)], [idTextReply($format, null)], gated: true);

    idTextExpect($run, $answer === 'yes' ? 1 : 0, 1);
    expect(idTextSent($format))->toBe($format === 'gemini' ? [] : [$id, $id]);
})->with(ID_TEXT_FORMATS)->with(['trailing space' => ['call_1 '], 'text direction inside' => ["call\u{202E}_1"]])->with(['yes', 'no']);

it('sends a stored step under any other id, as it is', function (string $format, string $id): void {
    $run = idTextSend($format, idTextHistory($format, $id), [idTextReply($format, null)]);

    idTextExpect($run, 0, 1);

    $body = Http::recorded()[0][0]->data();
    $sent = match ($format) {
        'anthropic' => [$body['messages'][1]['content'][0]['id'], $body['messages'][2]['content'][0]['tool_use_id']],
        'responses' => array_column($body['input'], 'call_id'),
        'chat' => [$body['messages'][1]['tool_calls'][0]['id'], $body['messages'][2]['tool_call_id']],
        default => [$id, $id], // Gemini pairs by name and sends no id.
    };

    expect($sent)->toBe([$id, $id]);
})->with(ID_TEXT_FORMATS)->with('ids that are sent');

it('runs the tool of a reply that uses any other id', function (string $format, string $id): void {
    $run = idTextSend($format, [new UserMessage('go')], [idTextReply($format, $id), idTextReply($format, null)]);

    idTextExpect($run, 1, 2);
})->with(ID_TEXT_FORMATS)->with('ids that are sent');

it('keeps two ids apart that differ only by a character inside', function (string $format): void {
    $ids = ['call_1', "call_\u{200B}1"];
    $calls = array_map(fn (string $id): ToolCall => new ToolCall($format === 'responses' ? 'fc_'.strlen($id) : $id, 'look', ['q' => (string) strlen($id)], $format === 'responses' ? $id : null), $ids);
    $run = idTextSend($format, [
        new UserMessage('go'),
        new AssistantMessage('', $calls),
        new ToolResultMessage(array_map(fn (ToolCall $call): ToolResult => new ToolResult($call->id, 'look', $call->arguments(), 'found '.$call->arguments()['q'], $call->resultId), $calls)),
    ], [idTextReply($format, null)]);
    $body = Http::recorded()[0][0]->data();
    $sent = match ($format) {
        'anthropic' => array_column($body['messages'][2]['content'], 'content', 'tool_use_id'),
        'responses' => array_column(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id'),
        default => array_column(array_slice($body['messages'], 2), 'content', 'tool_call_id'),
    };

    expect([$run['sent'], $run['code']])->toBe([1, null])->and($sent)->toBe([$ids[0] => 'found 6', $ids[1] => 'found 9']);
})->with(['anthropic', 'responses', 'chat']);

it('gives a call without an id one of its own', function (string $id): void {
    $run = idTextSend('chat', [new UserMessage('go')], [idTextReply('chat', $id), idTextReply('chat', null)]);

    idTextExpect($run, 1, 2);
})->with(['empty' => [''], 'tab' => ["\t"], 'spaces' => ['  '], 'zero-width space' => ["\u{200B}"]]);

it('keeps the id of a streamed call when a later piece has an empty one', function (string $id, array $expected): void {
    config()->set('prism.providers.qwen.api_key', 'k');
    $chunk = fn (array $message, ?string $finish = null): string => 'data: '.json_encode(['output' => ['choices' => [['message' => $message, 'finish_reason' => $finish]]], 'request_id' => 'r'])."\n\n";
    $piece = fn (string $id, array $function): array => ['tool_calls' => [['index' => 0, 'id' => $id, 'type' => 'function', 'function' => $function]]];
    $requests = 0;
    Http::fake(function () use (&$requests, $chunk, $piece, $id) {
        return Http::response(++$requests === 1
            ? $chunk($piece($id, ['name' => 'look', 'arguments' => '{"q":'])).$chunk($piece('', ['arguments' => '"a"}'])).$chunk([], 'tool_calls')
            : $chunk(['content' => 'done']).$chunk([], 'stop'), 200, ['Content-Type' => 'text/event-stream']);
    });
    $ran = 0;
    $error = null;
    $tool = Tool::as('look')->for('l')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'found';
    });

    try {
        iterator_to_array(Prism::text()->using('qwen', 'm')->withMaxSteps(3)->withTools([$tool])->withPrompt('go')->asStream(), false);
    } catch (PrismException $e) {
        $error = $e;
    }

    idTextExpect(['ran' => $ran, 'sent' => $requests, 'code' => $error instanceof PrismException && method_exists($error, 'code') ? $error->code() : null, 'message' => $error?->getMessage()], ...$expected);
})->with([
    'an empty id in a later piece' => ['call_1', [1, 2]],
    'an empty id after one that ends with a space' => ['call_1 ', [1, 2]],
]);

it('runs an approved call stored under an id without such characters', function (string $format): void {
    $run = idTextSend($format, [new UserMessage('go'), ...idTextWaiting(idTextCall($format, 'fc_1', 'call_1'), 'yes')], [idTextReply($format, null)], gated: true);

    idTextExpect($run, 1, 1);
})->with(ID_TEXT_FORMATS);

dataset('alike to call_1', ['a trailing space' => ['call_1 '], 'a leading zero-width space' => ["\u{200B}call_1"], 'a trailing control character' => ["call_1\u{0007}"]]);

// call_1 is finished; the other call waits, in a later step.
it('refuses two stored calls with alike ids while one has no result', function (string $format, string $alike, string $answer): void {
    $history = fn (string $id): array => [new UserMessage('go'), ...idTextDone(idTextCall($format, 'fc_1', 'call_1')), ...idTextWaiting(idTextCall($format, 'fc_2', $id), $answer)];
    $refused = idTextSend($format, $history($alike), [idTextReply($format, null)], gated: true);
    Http::clearResolvedInstances();
    app()->forgetInstance(Factory::class);
    $changed = idTextSend($format, $history('call_2'), [idTextReply($format, null)], gated: true);

    idTextExpect($refused, 0, 0, ID_TEXT_ALIKE);
    idTextExpect($changed, $answer === 'yes' ? 1 : 0, 1);
})->with(ID_TEXT_FORMATS)->with('alike to call_1')->with(['yes', 'no', 'none']);

// One result, stored with the id of the first call and the call id of the second.
it('refuses a stored result whose two ids name two calls', function (string $second): void {
    $run = idTextSend('responses', idTextCrossed($second), [idTextReply('responses', null)]);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([0, 0, 'unresolved_tool_result']);
})->with(['alike' => ['call_1 '], 'not alike' => ['call_2']]);

// Another call, in a later step, has its answer from a person.
it('refuses such a result beside a call with an answer, whatever the answer is', function (string $second, string $answer, string $code): void {
    $run = idTextSend('responses', [...idTextCrossed($second), ...idTextWaiting(new ToolCall('fc_3', 'look', ['q' => 'a'], 'call_3'), $answer)], [idTextReply('responses', null)], gated: true);

    expect([$run['ran'], $run['sent'], $run['code']])->toBe([0, 0, $code]);
})->with([
    'alike, a yes' => ['call_1 ', 'yes', 'invalid_tool_call_id'],
    'alike, a no' => ['call_1 ', 'no', 'unresolved_tool_result'],
    'alike, no answer' => ['call_1 ', 'none', 'unresolved_tool_result'],
    'not alike, a yes' => ['call_2', 'yes', 'unresolved_tool_result'],
]);

it('sends a conversation in which two calls with alike ids both have their result', function (string $format, string $alike): void {
    $run = idTextSend($format, [new UserMessage('go'), ...idTextDone(idTextCall($format, 'fc_1', 'call_1'), idTextCall($format, 'fc_2', $alike))], [idTextReply($format, null)]);

    idTextExpect($run, 0, 1);
    expect(idTextSent($format))->toBe($format === 'gemini' ? [] : ['call_1', $alike, 'call_1', $alike]);
})->with(ID_TEXT_FORMATS)->with('alike to call_1');

it('takes an unrelated call in a conversation in which two finished calls have alike ids', function (string $format, string $alike): void {
    $run = idTextSend($format, [new UserMessage('go'), ...idTextDone(idTextCall($format, 'fc_8', 'call_1'), idTextCall($format, 'fc_9', $alike))], [idTextReply($format, 'call_9'), idTextReply($format, null)]);

    idTextExpect($run, 1, 2);
})->with(ID_TEXT_FORMATS)->with('alike to call_1');

it('refuses a reply whose call has an id alike to a finished one, and takes any other', function (string $format, string $alike): void {
    $history = [new UserMessage('go'), ...idTextDone(idTextCall($format, 'fc_9', 'call_1'))];
    $refused = idTextSend($format, $history, [idTextReply($format, $alike), idTextReply($format, null)]);
    Http::clearResolvedInstances();
    app()->forgetInstance(Factory::class);
    $other = idTextSend($format, $history, [idTextReply($format, 'call_2'), idTextReply($format, null)]);

    idTextExpect($refused, 0, 1, ID_TEXT_ALIKE);
    idTextExpect($other, 1, 2);
})->with(ID_TEXT_FORMATS)->with('alike to call_1');

it('refuses it too when the other call came earlier in the same send', function (string $format, string $alike): void {
    $second = idTextReply($format, $alike);

    if ($format === 'responses') {
        $second['output'][0]['id'] = 'fc_2';
    }

    $run = idTextSend($format, [new UserMessage('go')], [idTextReply($format, 'call_1'), $second, idTextReply($format, null)]);

    idTextExpect($run, 1, 2, ID_TEXT_ALIKE);
})->with(ID_TEXT_FORMATS)->with('alike to call_1');

it('refuses a reply with two calls whose ids are alike, and takes one whose ids are not', function (string $format, string $alike): void {
    $refused = idTextSend($format, [new UserMessage('go')], [idTextTwo($format, 'call_1', $alike), idTextReply($format, null)]);
    Http::clearResolvedInstances();
    app()->forgetInstance(Factory::class);
    $other = idTextSend($format, [new UserMessage('go')], [idTextTwo($format, 'call_1', 'call_2'), idTextReply($format, null)]);

    idTextExpect($refused, 0, 1, ID_TEXT_ALIKE);
    idTextExpect($other, 2, 2);
})->with(ID_TEXT_FORMATS)->with('alike to call_1');

// The first call of the step has an ordinary id: it must not run either.
it('runs no tool of a step that brings such a call', function (string $format, string $way): void {
    $history = [new UserMessage('go'), ...idTextDone(idTextCall($format, 'fc_9', 'call_1')), new UserMessage('more')];
    $send = function (string $second) use ($format, $way, $history): array {
        $last = idTextReply($format, null);

        if ($way === 'structured') {
            // The answer has to be the document the schema asks for.
            array_walk_recursive($last, function (mixed &$value): void {
                $value = $value === 'done' ? '{"a":"done"}' : $value;
            });
        }

        return idTextSend($format, $history, $way === 'streamed'
            ? [idTextStream($format, 'call_2', $second), idTextStream($format, null)]
            : [idTextTwo($format, 'call_2', $second), $last], way: $way);
    };
    $refused = $send('call_1 ');
    Http::clearResolvedInstances();
    app()->forgetInstance(Factory::class);
    $other = $send('call_3');

    idTextExpect($refused, 0, 1, ID_TEXT_ALIKE);
    idTextExpect($other, 2, 2);
})->with([
    'anthropic, whole' => ['anthropic', 'whole'], 'anthropic, streamed' => ['anthropic', 'streamed'], 'anthropic, structured' => ['anthropic', 'structured'],
    'responses, whole' => ['responses', 'whole'], 'responses, streamed' => ['responses', 'streamed'], 'responses, structured' => ['responses', 'structured'],
    'gemini, whole' => ['gemini', 'whole'], 'gemini, streamed' => ['gemini', 'streamed'], 'gemini, structured' => ['gemini', 'structured'],
    // The OpenAI chat format runs no tools for a structured reply.
    'chat, whole' => ['chat', 'whole'], 'chat, streamed' => ['chat', 'streamed'],
]);

// call_1 and the call beside it are finished; then call_1 is used again and waits.
it('refuses a waiting call under an id used before when an alike one stands between', function (string $format, string $answer): void {
    $history = fn (string $between): array => [
        new UserMessage('go'),
        ...idTextDone(idTextCall($format, 'fc_1', 'call_1')),
        ...idTextDone(idTextCall($format, 'fc_2', $between)),
        ...idTextWaiting(idTextCall($format, 'fc_3', 'call_1'), $answer),
    ];
    $refused = idTextSend($format, $history('call_1 '), [idTextReply($format, null)], gated: true);
    Http::clearResolvedInstances();
    app()->forgetInstance(Factory::class);
    $changed = idTextSend($format, $history('call_2'), [idTextReply($format, null)], gated: true);

    idTextExpect($refused, 0, 0, ID_TEXT_ALIKE);

    // Without the alike id only the answer to the waiting call decides: the earlier call under its id is finished.
    idTextExpect($changed, $answer === 'yes' ? 1 : 0, 1);
})->with(ID_TEXT_FORMATS)->with(['yes', 'no']);

it('runs a new call under exactly the id of an earlier one that has its result', function (string $format): void {
    $run = idTextSend($format, [new UserMessage('go'), ...idTextDone(idTextCall($format, 'fc_9', 'call_1 '))], [idTextReply($format, 'call_1 '), idTextReply($format, null)]);

    idTextExpect($run, 1, 2);
})->with(['anthropic', 'responses', 'chat']);

/** The whole reply of idTextReply(), or of idTextTwo(), as a stream. */
function idTextStream(string $format, ?string $id, ?string $second = null): string
{
    $line = fn (array $data): string => (isset($data['type']) ? "event: {$data['type']}\n" : '').'data: '.json_encode($data)."\n\n";

    if ($format === 'qwen') {
        $message = $id === null ? ['content' => 'done'] : ['tool_calls' => [['index' => 0, 'id' => $id, 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{"q":"a"}']]]];
        $chunk = fn (array $message, ?string $finish): string => $line(['output' => ['choices' => [['message' => $message, 'finish_reason' => $finish]]], 'request_id' => 'r']);

        return $chunk($message, null).$chunk([], $id === null ? 'stop' : 'tool_calls');
    }

    $whole = $second === null ? idTextReply($format, $id) : idTextTwo($format, (string) $id, $second);

    if ($format === 'gemini') {
        return $line($whole);
    }

    if ($format === 'chat') {
        $message = $whole['choices'][0]['message'];
        $chunk = fn (array $delta, ?string $finish): string => $line(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]);

        return $chunk($id === null ? ['content' => 'done'] : ['tool_calls' => array_map(fn (array $call, int $index): array => ['index' => $index, ...$call], $message['tool_calls'], array_keys($message['tool_calls']))], null).$chunk([], $id === null ? 'stop' : 'tool_calls')."data: [DONE]\n\n";
    }

    if ($format === 'responses') {
        $events = array_map(fn (array $item, int $index): array => [
            ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => $id === null ? [...$item, 'content' => [], 'status' => 'in_progress'] : [...$item, 'arguments' => '', 'status' => 'in_progress']],
            $id === null
                ? ['type' => 'response.output_text.delta', 'output_index' => $index, 'content_index' => 0, 'item_id' => 'msg_1', 'delta' => 'done']
                : ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $item['id'], 'arguments' => '{"q":"a"}'],
            ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item],
        ], $whole['output'], array_keys($whole['output']));

        return implode('', array_map($line, [
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
            ...array_merge(...$events),
            ['type' => 'response.completed', 'response' => $whole],
        ]));
    }

    $events = array_map(fn (array $block, int $index): array => [
        ['type' => 'content_block_start', 'index' => $index, 'content_block' => $id === null ? ['type' => 'text', 'text' => ''] : [...$block, 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => $index, 'delta' => $id === null ? ['type' => 'text_delta', 'text' => 'done'] : ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']],
        ['type' => 'content_block_stop', 'index' => $index],
    ], $whole['content'], array_keys($whole['content']));

    return implode('', array_map($line, [
        ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]],
        ...array_merge(...$events),
        ['type' => 'message_delta', 'delta' => ['stop_reason' => $whole['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]));
}

// A stream shows a call once it has arrived and judges the reply after that.
it('runs nothing and asks nobody after a streamed reply whose call has an id alike to a finished one', function (string $format, string $id, bool $beside, ?string $message, bool $gated): void {
    config()->set("prism.providers.{$format}.api_key", 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $sent = 0;
    Http::fake(function () use (&$sent, $format, $id) {
        return Http::response(idTextStream($format, ++$sent === 1 ? $id : null), 200, ['Content-Type' => 'text/event-stream']);
    });
    $seen = ['ran' => 0, 'asked' => 0, 'shown' => 0];
    $tool = Tool::as('look')->for('l')->withStringParameter('q', 'q')->using(function (string $q) use (&$seen): string {
        $seen['ran']++;

        return 'found';
    });
    $thrown = null;

    try {
        foreach (Prism::text()->using(['anthropic' => 'anthropic', 'qwen' => 'qwen', 'gemini' => 'gemini'][$format] ?? 'openai', 'm')->withMaxSteps(3)->withTools([$gated ? $tool->requiresApproval() : $tool])->withMessages([new UserMessage('go'), ...($beside ? [...idTextDone(idTextCall($format, 'fc_9', 'call_1')), new UserMessage('more')] : [])])->asStream() as $event) {
            $seen['asked'] += (int) ($event instanceof ToolApprovalRequestEvent);
            $seen['shown'] += (int) ($event instanceof ToolCallEvent);
        }
    } catch (PrismException $e) {
        $thrown = $e->getMessage();
    }

    $seen += ['sent' => $sent, 'message' => $thrown];
    $acts = $message === null;

    expect($seen)->toBe([
        'ran' => $acts && ! $gated ? 1 : 0, 'asked' => $acts && $gated ? 1 : 0, 'shown' => 1, 'sent' => $acts && ! $gated ? 2 : 1, 'message' => $message,
    ], (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
})->with(['anthropic', 'responses', 'chat', 'gemini', 'qwen'])->with([
    'a trailing space, beside call_1' => ['call_1 ', true, ID_TEXT_ALIKE],
    'a trailing space, alone' => ['call_1 ', false, null],
    'text direction inside, beside call_1' => ["call\u{202E}_1", true, null],
    'another id, beside call_1' => ['call_2', true, null],
])->with(['without approval' => [false], 'with approval' => [true]]);
