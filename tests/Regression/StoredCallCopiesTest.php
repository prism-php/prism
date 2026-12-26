<?php

declare(strict_types=1);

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
 * A stored conversation can hold a turn whose call had unreadable arguments
 * more than once. The request holds that turn once, with one result. Every row
 * reads what ran and the bodies of the requests, and that the stored messages
 * are as they were.
 */

const COPIES_CUT = '{"city": "Par';
const COPIES_NOT_RUN = 'Tool call arguments for tool pay are not valid JSON';
const COPIES_MAYBE = 'Tool call was interrupted, it may have run';
const COPIES_MAYBE_2 = 'Tool call has no stored result, it may have run';

/** @param  array<string, mixed>|string  $arguments */
function copiesTurn(string $format, array|string $arguments = [], string $id = '1', string $name = 'pay', string $text = '', bool $asks = false): AssistantMessage
{
    $call = $format === 'responses' ? new ToolCall("fc_{$id}", $name, $arguments, "call_{$id}") : new ToolCall("call_{$id}", $name, $arguments);
    $content = match ($format) {
        'anthropic' => ['content_blocks' => [['input' => [], 'type' => 'tool_use', 'id' => "call_{$id}", 'name' => $name]], 'stop_reason' => 'tool_use'],
        'responses' => ['output_items' => [['id' => "fc_{$id}", 'type' => 'function_call', 'status' => 'completed', 'call_id' => "call_{$id}", 'name' => $name, 'arguments' => COPIES_CUT]]],
        default => [],
    };

    return new AssistantMessage($text, [$call], $content, $asks ? [new ToolApprovalRequest('apr_2', $call->id)] : []);
}

function copiesResult(string $format, string $text, string $id = '1', string $name = 'pay'): ToolResultMessage
{
    return new ToolResultMessage([$format === 'responses' ? new ToolResult("fc_{$id}", $name, [], $text, "call_{$id}") : new ToolResult("call_{$id}", $name, [], $text)]);
}

/** @return list<object> the first turn with its result and the answer */
function copiesFirst(string $format, string $result = COPIES_NOT_RUN): array
{
    return [new UserMessage('GO'), copiesTurn($format, ']'), copiesResult($format, $result), new AssistantMessage('FINE_1')];
}

/** @return list<object> a later copy, the question that followed it, its answer and the result */
function copiesLater(string $format, int $number, string $result = COPIES_MAYBE): array
{
    return [copiesTurn($format), new UserMessage("NEXT_{$number}"), new AssistantMessage("FINE_{$number}"), copiesResult($format, $result)];
}

/**
 * @param  list<object>  $messages
 * @return array{code: ?string, ran: list<string>, bodies: list<string>, unchanged: bool}
 */
function copiesSend(string $format, bool $stream, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.xai.api_key', 'k');
    config()->set('prism.providers.gemini.api_key', 'k');
    $bodies = $ran = [];
    $code = null;
    // The request is what is read: the provider ends the turn with an error.
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response(['error' => ['message' => 'END_OF_ROW']], 400);
    });
    $tools = array_map(function (string $name) use (&$ran) {
        return Tool::as($name)->for('t')->using(function (string $to = '') use (&$ran, $name): string {
            $ran[] = $name;

            return 'RAN';
        })->requiresApproval();
    }, ['pay', 'mail']);
    $stored = serialize($messages);

    try {
        $pending = Prism::text()->using(in_array($format, ['anthropic', 'xai', 'gemini'], true) ? $format : 'openai', 'm')->withTools($tools)->withMessages($messages);
        $stream ? iterator_to_array($pending->asStream(), false) : $pending->asText();
    } catch (PrismException $e) {
        $code = $bodies === [] ? $e->code() : null;
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies, 'unchanged' => serialize($messages) === $stored];
}

/** @return array{calls: int, results: list<string>} the calls and results of a request body */
function copiesOnWire(string $body): array
{
    $calls = 0;
    $results = [];
    $walk = function (mixed $node) use (&$walk, &$calls, &$results): void {
        if (! is_array($node)) {
            return;
        }

        $type = $node['type'] ?? null;
        $calls += in_array($type, ['tool_use', 'function_call'], true) || ($type === 'function' && is_string($node['function']['arguments'] ?? null)) ? 1 : 0;

        if (in_array($type, ['tool_result', 'function_call_output'], true) || ($node['role'] ?? null) === 'tool') {
            $results[] = $node['output'] ?? $node['content'];
        }

        array_map($walk, $node);
    };
    $body = json_decode($body, true);
    $walk($body['messages'] ?? $body['input']);

    return ['calls' => $calls, 'results' => $results];
}

/** @return list<string> the calls and results of a request body, in the order they stand in it */
function copiesInOrder(string $body): array
{
    $order = [];
    $walk = function (mixed $node) use (&$walk, &$order): void {
        if (! is_array($node)) {
            return;
        }

        $type = $node['type'] ?? null;

        if (in_array($type, ['tool_use', 'function_call'], true) || ($type === 'function' && is_string($node['function']['arguments'] ?? null))) {
            $order[] = 'call';
        }

        if (in_array($type, ['tool_result', 'function_call_output'], true) || ($node['role'] ?? null) === 'tool') {
            $order[] = 'result '.($node['output'] ?? $node['content']);
        }

        array_map($walk, $node);
    };
    $body = json_decode($body, true);
    $walk($body['messages'] ?? $body['input']);

    return $order;
}

dataset('copy formats', ['anthropic', 'responses', 'chat']);
dataset('copy sends', ['whole' => [false], 'streamed' => [true]]);

it('sends a turn that is stored several times once, with one result', function (string $format, bool $stream, array $results, string $told): void {
    $messages = copiesFirst($format, $results[0]);
    foreach (array_slice($results, 1) as $index => $result) {
        array_push($messages, ...copiesLater($format, $index + 2, $result));
    }
    $run = copiesSend($format, $stream, [...$messages, new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and(copiesOnWire($run['bodies'][0]))->toBe(['calls' => 1, 'results' => [$told]]);

    foreach (['GO', 'FINE_1', ...array_map(fn (int $n): string => "NEXT_{$n}", range(2, count($results))), 'LAST'] as $said) {
        expect(substr_count($run['bodies'][0], $said))->toBe(1);
    }
})->with('copy formats')->with('copy sends')->with([
    'two times' => [[COPIES_NOT_RUN, COPIES_MAYBE], COPIES_MAYBE],
    'three times' => [[COPIES_NOT_RUN, COPIES_MAYBE, COPIES_MAYBE], COPIES_MAYBE],
    'four times' => [[COPIES_NOT_RUN, COPIES_MAYBE, COPIES_MAYBE, COPIES_MAYBE], COPIES_MAYBE],
    'only the third says it may have run' => [[COPIES_NOT_RUN, COPIES_NOT_RUN, COPIES_MAYBE_2], COPIES_MAYBE_2],
    'none says it may have run' => [[COPIES_NOT_RUN, COPIES_NOT_RUN], COPIES_NOT_RUN],
    'the first says it may have run' => [[COPIES_MAYBE, COPIES_NOT_RUN], COPIES_MAYBE],
]);

// Nothing runs in these rows, so the conversation goes out as it is stored.
it('sends a second turn under the same id that is not such a copy', function (string $format, bool $stream, Closure $history, int $calls = 2): void {
    $run = copiesSend($format, $stream, [...$history($format), new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and(copiesOnWire($run['bodies'][0])['calls'])->toBe($calls);
})->with('copy formats')->with('copy sends')->with([
    'an open question in the second' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format, asks: true)]],
    'an open question in the third' => [fn (string $format): array => [...copiesFirst($format), ...copiesLater($format, 2), copiesTurn($format, asks: true)], 3],
    'a no of the person in the second' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format), copiesResult($format, 'User denied tool execution')]],
    'a reason of the person in the second' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format), copiesResult($format, 'Not this month')]],
    'a result of the tool in the second' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format), copiesResult($format, 'PAID')]],
    'a recorded text with more after it' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format), copiesResult($format, COPIES_MAYBE.'!')]],
    'a recorded text for another tool' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format), copiesResult($format, 'Tool call arguments for tool mail are not valid JSON')]],
    'text beside the call' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format, text: 'I pay now.'), copiesResult($format, COPIES_MAYBE)]],
    'other stored content in the second' => [fn (string $format): array => [...copiesFirst($format), new AssistantMessage('', copiesTurn($format)->toolCalls, [...copiesTurn($format)->additionalContent, 'note' => 'other']), copiesResult($format, COPIES_MAYBE)]],
    'no result in the second' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format)]],
    'two results in the second' => [fn (string $format): array => [...copiesFirst($format), copiesTurn($format), copiesResult($format, COPIES_MAYBE), copiesResult($format, COPIES_MAYBE)], 1],
]);

// A yes stands until the assistant replies: a user message does not end it.
it('runs an approved call once under the id of an earlier call that has its result', function (string $format, bool $stream, array $after): void {
    $run = copiesSend($format, $stream, [...copiesFirst($format), copiesTurn($format, asks: true), new ToolResultMessage([], [new ToolApprovalResponse('apr_2', true)]), ...$after]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, ['pay'], 1, true])
        ->and(copiesInOrder($run['bodies'][0]))->toBe(['call', 'result '.COPIES_NOT_RUN, 'call', 'result RAN']);

    if ($after !== []) {
        expect(strpos($run['bodies'][0], 'RAN'))->toBeLessThan(strpos($run['bodies'][0], 'LAST'));
    }
})->with('copy formats')->with('copy sends')->with([
    'the yes is the last message' => [[]],
    'a user message follows the yes' => [[new UserMessage('LAST')]],
]);

it('sends a call under the id of an earlier one after another call, where no provider block names it', function (bool $stream): void {
    $run = copiesSend('chat', $stream, [
        ...copiesFirst('chat'), new UserMessage('NEXT_2'), copiesTurn('chat', ['to' => 'Ann'], '2', 'mail'), copiesResult('chat', 'MAILED', '2', 'mail'), new AssistantMessage('FINE_2'),
        ...copiesLater('chat', 3), new UserMessage('LAST'),
    ]);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1])
        ->and(copiesOnWire($run['bodies'][0])['calls'])->toBe(3);
})->with('copy sends');

it('sends such a turn once after another call, where the provider block names it', function (string $format, bool $stream): void {
    $run = copiesSend($format, $stream, [
        ...copiesFirst($format), new UserMessage('NEXT_2'), copiesTurn($format, [], '2', 'mail'), copiesResult($format, 'MAILED', '2', 'mail'), new AssistantMessage('FINE_2'),
        ...copiesLater($format, 3), new UserMessage('LAST'),
    ]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and(copiesOnWire($run['bodies'][0]))->toBe(['calls' => 2, 'results' => [COPIES_MAYBE, 'MAILED']]);
})->with(['anthropic', 'responses'])->with('copy sends');

it('sends both turns where an id names a call of its own step only', function (string $format, bool $stream): void {
    $run = copiesSend($format, $stream, [...copiesFirst($format), new UserMessage('NEXT_2'), copiesTurn($format), copiesResult($format, COPIES_MAYBE), new AssistantMessage('FINE_2'), new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and([substr_count($run['bodies'][0], COPIES_NOT_RUN), substr_count($run['bodies'][0], COPIES_MAYBE)])->toBe([1, 1]);
})->with(['xai', 'gemini'])->with('copy sends');

it('refuses a second turn under the same id whose call has other arguments', function (string $format, string $code, bool $stream): void {
    $run = copiesSend($format, $stream, [...copiesFirst($format), copiesTurn($format, ['to' => 'Ann']), copiesResult($format, COPIES_MAYBE), new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([$code, [], 0, true]);
})->with([['anthropic', 'unreplayable_stored_content'], ['responses', 'unreplayable_stored_content']])->with('copy sends');

it('sends a second call under the same id with other arguments, each with its result, where no provider block is stored', function (bool $stream): void {
    $run = copiesSend('chat', $stream, [...copiesFirst('chat'), copiesTurn('chat', ['to' => 'Ann']), copiesResult('chat', COPIES_MAYBE), new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and(copiesOnWire($run['bodies'][0]))->toBe(['calls' => 2, 'results' => [COPIES_NOT_RUN, COPIES_MAYBE]]);
})->with('copy sends');

it('sends a second turn under the same id after a result of the tool, each with its result', function (string $format, bool $stream): void {
    $run = copiesSend($format, $stream, [...copiesFirst($format, 'PAID'), ...copiesLater($format, 2), new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and(copiesOnWire($run['bodies'][0]))->toBe(['calls' => 2, 'results' => ['PAID', COPIES_MAYBE]]);
})->with('copy formats')->with('copy sends');

it('sends the text that a call may have run with the first turn, also where a question stands between the two', function (string $format, bool $stream): void {
    $run = copiesSend($format, $stream, [...copiesFirst($format), new UserMessage('NEXT_2'), copiesTurn($format), copiesResult($format, COPIES_MAYBE), new AssistantMessage('FINE_2'), new UserMessage('LAST')]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, [], 1, true])
        ->and(copiesOnWire($run['bodies'][0]))->toBe(['calls' => 1, 'results' => [COPIES_MAYBE]]);
})->with('copy formats')->with('copy sends');

it('goes on with a later question in a conversation that holds such a turn', function (string $format, bool $stream, bool $approved): void {
    $asked = copiesTurn($format, ['to' => 'Ann'], '2', 'mail');
    $run = copiesSend($format, $stream, [
        ...copiesFirst($format), ...copiesLater($format, 2), new UserMessage('LAST'),
        new AssistantMessage('', $asked->toolCalls, [], [new ToolApprovalRequest('apr_2', $asked->toolCalls[0]->id)]), new ToolResultMessage([], [new ToolApprovalResponse('apr_2', $approved)]),
    ]);

    expect([$run['code'], $run['ran'], count($run['bodies']), $run['unchanged']])->toBe([null, $approved ? ['mail'] : [], 1, true])
        ->and(copiesOnWire($run['bodies'][0]))->toBe(['calls' => 2, 'results' => [COPIES_MAYBE, $approved ? 'RAN' : 'User denied tool execution']]);
})->with('copy formats')->with('copy sends')->with(['yes' => [true], 'no' => [false]]);
