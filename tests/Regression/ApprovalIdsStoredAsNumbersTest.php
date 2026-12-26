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

/*
 * An application can store approval ids as whole numbers. 7 and "7" are the
 * same id then, in a question and in an answer. A question without a readable
 * id keeps none, and stops no later question.
 */

/** @return array{code: ?string, ran: list<string>, bodies: list<string>, kept: list<Message>} */
function numbersSend(string $format, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = $ran = $kept = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format) {
        $bodies[] = (string) $request->body();

        return Http::response($format === 'chat'
            ? ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]
            : ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });

    try {
        $kept = Prism::text()->using($format === 'chat' ? 'openai' : 'anthropic', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages($messages)->asText()->messages->values()->all();
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies, 'kept' => $kept];
}

/** @param  array<string, array{0: string, 1?: mixed}>  $calls  who is paid and the approval id as it is stored, by the id of the call */
function numbersStep(array $calls): AssistantMessage
{
    return new AssistantMessage(
        '',
        array_map(fn (string $id, array $call): ToolCall => new ToolCall($id, 'pay', ['to' => $call[0]]), array_keys($calls), array_values($calls)),
        [],
        array_map(fn (string $id, array $call): ToolApprovalRequest => ToolApprovalRequest::fromArray([...(array_key_exists(1, $call) ? ['approval_id' => $call[1]] : []), 'tool_call_id' => $id, 'arguments_format' => 1]), array_keys($calls), array_values($calls)),
    );
}

function numbersAnswer(int|string $approvalId, bool $approved): ToolResultMessage
{
    // Called from inside PHP, so a number gets here as from a file without strict types.
    return new ToolResultMessage([], [(new ReflectionClass(ToolApprovalResponse::class))->newInstance($approvalId, $approved, $approved ? null : 'Not today.')]);
}

dataset('numbers formats', ['anthropic', 'chat']);

it('does not run a new call on the id of an earlier question, and runs the next one once', function (string $format, bool $storesMessages, int|string $new): void {
    $chat = $seen = [];

    foreach ([[['c1' => ['Ann', 7]], null], [['c2' => ['Bob', $new]], '7'], [['c3' => ['Cid', 8]], 8]] as [$calls, $answered]) {
        $messages = [...$chat, new UserMessage('GO'), numbersStep($calls), ...($answered === null ? [] : [numbersAnswer($answered, true)])];
        $sent = numbersSend($format, $messages);
        $seen[] = [$sent['code'], $sent['ran'], count($sent['bodies'])];
        $chat = $storesMessages ? $sent['kept'] : [...$messages, new AssistantMessage('OK')];
    }

    expect($seen)->toBe([[null, [], 1], [null, [], 1], [null, ['Cid'], 1]]);
})->with('numbers formats')->with(['the messages are stored' => [true], 'only the texts are stored' => [false]])->with(['the new id is text' => ['7'], 'the new id is a number' => [7]]);

it('runs a call once on the approval of its own question', function (string $format, int|float|string $asked, int|string $answered): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', $asked]]), numbersAnswer($answered, true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, ['Ann'], 1]);
})->with('numbers formats')->with(['number and number' => [7, 7], 'number and text' => [7, '7'], 'text and number' => ['7', 7], 'text and text' => ['7', '7'], 'a float and text' => [7.0, '7'], 'a float and number' => [7.0, 7], 'a fraction and text' => [7.5, '7.5']]);

it('writes an approval id that was stored as a number back as its text', function (int|float $asked): void {
    $sent = numbersSend('anthropic', [new UserMessage('GO'), numbersStep(['c1' => ['Ann', $asked]]), numbersAnswer('7', true)]);
    $questions = array_merge([], ...array_map(fn (Message $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $sent['kept']));

    expect([$sent['code'], $sent['ran'], array_column(array_map(fn (ToolApprovalRequest $question): array => $question->toArray(), $questions), 'approval_id')])->toBe([null, ['Ann'], ['7']]);
})->with(['a whole number' => [7], 'a number with a decimal point' => [7.0]]);

it('does not run a call that was denied under the same number', function (string $format, array $answers): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', 7]]), ...array_map(fn (array $answer): Message => numbersAnswer(...$answer), $answers)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['bodies'][0])->toContain('Not today.');
})->with('numbers formats')->with([
    'a denial as a number' => [[[7, false]]], 'a denial as text' => [[['7', false]]],
    'a denial as text after an approval as a number' => [[[7, true], ['7', false]]], 'a denial as a number before an approval as text' => [[[7, false], ['7', true]]],
]);

it('runs each of two calls once whose ids are different numbers', function (string $format): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', 7], 'c2' => ['Bob', 8]]), numbersAnswer(7, true), numbersAnswer(8, true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, ['Ann', 'Bob'], 1]);
})->with('numbers formats');

it('runs neither of two calls of one step that share the id', function (string $format, int|string $answered): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', 7], 'c2' => ['Bob', '7']]), numbersAnswer($answered, true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('numbers formats')->with(['number' => [7], 'text' => ['7']]);

it('reads no other kind of value as an approval id', function (string $format, mixed $asked): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', $asked]]), numbersAnswer('7', true), numbersAnswer('1', true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('numbers formats')->with(['true' => [true], 'a list' => [[7]], 'null' => [null]]);

it('does not run a new call on a late approval of an earlier question stored as a float', function (string $format, int|float|string $earlier, int|float|string $new, string $answered): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', $earlier]]), new UserMessage('GO'), numbersStep(['c2' => ['Bob', $new]]), numbersAnswer($answered, true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('numbers formats')->with([
    'a float, then text' => [7.0, '7', '7'], 'a float, then a number' => [7.0, 7, '7'], 'text, then a float' => ['7', 7.0, '7'],
    'a float, then a float' => [7.0, 7.0, '7'], 'a fraction, then text' => [7.5, '7.5', '7.5'],
]);

it('does not run a call whose question is a fraction on the approval of another one', function (string $format, string $answered): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', 7.5]]), numbersAnswer($answered, true)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('numbers formats')->with(['7', '8', '7.50', '75']);

it('does not run a call that was denied when its question is stored as a float', function (string $format): void {
    $sent = numbersSend($format, [new UserMessage('GO'), numbersStep(['c1' => ['Ann', 7.0]]), numbersAnswer('7', true), numbersAnswer('7', false)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('numbers formats');

it('goes on running later approved calls when the earlier questions are rebuilt without an id', function (string $format, array $rebuilt): void {
    $chat = $ran = [];

    foreach (['Ann', 'Bob', 'Cid'] as $at => $to) {
        $sent = numbersSend($format, [...$chat, new UserMessage('GO'), numbersStep(["c{$at}" => [$to, "q{$at}"]]), numbersAnswer("q{$at}", true)]);
        $ran[] = [$sent['code'], $sent['ran'], count($sent['bodies'])];
        $chat = [...$chat, new UserMessage('GO'), numbersStep(["c{$at}" => [$to, ...$rebuilt]]), new AssistantMessage('OK')];
    }

    expect($ran)->toBe([[null, ['Ann'], 1], [null, ['Bob'], 1], [null, ['Cid'], 1]]);
})->with('numbers formats')->with(['null' => [[null]], 'missing' => [[]], 'empty text' => [['']], 'a list' => [[['q0']]]]);

it('does not run a new call without an id and an answer on the approval of an earlier question without an id', function (string $format, bool $answeredLast): void {
    $first = [new UserMessage('GO'), numbersStep(['c1' => ['Ann', '']]), numbersAnswer('', true), new AssistantMessage('OK')];
    $sent = numbersSend($format, [...$first, new UserMessage('GO'), numbersStep(['c2' => ['Bob', '']]), ...($answeredLast ? [numbersAnswer('', false)] : [])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('numbers formats')->with(['no answer' => [false], 'a denial' => [true]]);
