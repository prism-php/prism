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
 * An approval id can be a whole number too long for PHP to hold exactly. It is
 * then a float, whose text has fewer digits than the id. Ids that could be the
 * same number hold a call, and a denial under either form stops it.
 */

const LONG_ID = '12345678901234567890';
const LONG_ID_NEXT = '12345678901234567891';

/** @return array{code: ?string, ran: list<string>, bodies: list<string>} */
function longIdSend(string $format, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = $ran = [];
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
        Prism::text()->using($format === 'chat' ? 'openai' : 'anthropic', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages([new UserMessage('GO'), ...$messages])->asText();
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies];
}

/** Called from inside PHP, so a number gets here as from a file without strict types. */
function longIdQuestion(int|float|string $approvalId, string $callId): ToolApprovalRequest
{
    return (new ReflectionClass(ToolApprovalRequest::class))->newInstance($approvalId, $callId, ToolApprovalRequest::ARGUMENTS_AS_SENT);
}

function longIdAnswer(int|float|string $approvalId, bool $approved): ToolResultMessage
{
    return new ToolResultMessage([], [(new ReflectionClass(ToolApprovalResponse::class))->newInstance($approvalId, $approved, $approved ? null : 'Not today.')]);
}

/** @param  array<string, array{string, int|float|string}>  $calls  who is paid and the approval id, by the id of the call */
function longIdStep(array $calls): AssistantMessage
{
    return new AssistantMessage(
        '',
        array_map(fn (string $id, array $call): ToolCall => new ToolCall($id, 'pay', ['to' => $call[0]]), array_keys($calls), array_values($calls)),
        [],
        array_map(fn (string $id, array $call): ToolApprovalRequest => longIdQuestion($call[1], $id), array_keys($calls), array_values($calls)),
    );
}

dataset('long id formats', ['anthropic', 'chat']);

it('does not run a call that was denied under the other form of its approval id', function (string $format, float|string $asked, float|string $denied, bool $noFirst): void {
    $answers = [longIdAnswer($asked, true), longIdAnswer($denied, false)];
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', $asked]]), ...($noFirst ? array_reverse($answers) : $answers)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1])
        ->and($sent['bodies'][0])->toContain('Not today.');
})->with('long id formats')->with([
    'asked as text, denied as a float' => [LONG_ID, (float) LONG_ID], 'asked as a float, denied as text' => [(float) LONG_ID, LONG_ID],
])->with(['the denial last' => [false], 'the denial first' => [true]]);

it('does not run a new call on a late approval of an earlier question that could have the same id', function (string $format, float|string $earlier, float|string $new, float|string $answered): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', $earlier]]), new UserMessage('GO ON'), longIdStep(['c2' => ['Bob', $new]]), longIdAnswer($answered, true)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats')->with([
    'two numbers, both as floats' => [(float) LONG_ID, (float) LONG_ID_NEXT, (float) LONG_ID],
    'a float, then its text' => [(float) LONG_ID, LONG_ID, LONG_ID],
    'a text, then its float' => [LONG_ID, (float) LONG_ID, (float) LONG_ID],
]);

it('runs neither of two calls of one step whose ids could be the same', function (string $format): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', (float) LONG_ID], 'c2' => ['Bob', LONG_ID]]), longIdAnswer(LONG_ID, true)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats');

it('runs no call on an approval that a later question about another call could share', function (string $format): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', LONG_ID], 'c2' => ['Bob', 'q2']]), new AssistantMessage('', [], [], [longIdQuestion((float) LONG_ID, 'c2')]), longIdAnswer(LONG_ID, true), longIdAnswer('q2', true)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats');

it('runs a call once on the approval of its own question', function (string $format, int|float|string $asked): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', $asked]]), longIdAnswer($asked, true)]);

    expect($sent['ran'])->toBe(['Ann'])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats')->with(['a float' => [(float) LONG_ID], 'its text' => [LONG_ID], 'a number PHP holds exactly' => [1234567890123456789]]);

it('tells long ids apart that are texts or numbers PHP holds exactly', function (string $format, int|string $earlier, int|string $new): void {
    $sent = longIdSend($format, [
        longIdStep(['c1' => ['Ann', $earlier]]), longIdAnswer($earlier, true), new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'Ann'], 'PAID Ann')]),
        new UserMessage('GO ON'), longIdStep(['c2' => ['Bob', $new]]), longIdAnswer($new, true),
    ]);

    expect($sent['ran'])->toBe(['Bob'])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats')->with(['texts' => [LONG_ID, LONG_ID_NEXT], 'numbers' => [1234567890123456789, 1234567890123456780]]);

it('runs an approved call beside a denial under another long id', function (string $format): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', LONG_ID]]), longIdAnswer(LONG_ID, true), longIdAnswer(LONG_ID_NEXT, false)]);

    expect($sent['ran'])->toBe(['Ann'])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats');

/*
 * Every other number that has two forms: fractions, zeros in front or behind.
 */

it('does not run a call that was denied under another form of the number in its approval id', function (string $format, int|float|string $asked, int|float|string $denied): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', $asked]]), longIdAnswer($asked, true), longIdAnswer($denied, false)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1])
        ->and($sent['bodies'][0])->toContain('Not today.');
})->with('long id formats')->with([
    'a fraction as text, denied as a float' => ['0.1234567890123456', 0.1234567890123456], 'a fraction as a float, denied as text' => [0.1234567890123456, '0.1234567890123456'],
    'zeros in front, denied as a number' => ['007', 7], 'a number, denied with zeros in front' => [7, '007'],
    'zeros behind the point, denied as a number' => ['7.00', 7], 'a number, denied with zeros behind the point' => [7, '7.00'],
]);

it('does not run a call denied under the other form of its id where floats keep fewer digits', function (string $format, bool $askedAsText): void {
    $kept = (string) ini_get('precision');
    ini_set('precision', '10');

    try {
        [$asked, $denied] = $askedAsText ? ['12345678901', 12345678901.0] : [12345678901.0, '12345678901'];
        $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', $asked]]), longIdAnswer($asked, true), longIdAnswer($denied, false)]);
        $isShorter = (string) 12345678901.0 !== '12345678901';
    } finally {
        ini_set('precision', $kept);
    }

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1])
        ->and($sent['bodies'][0])->toContain('Not today.')
        ->and($isShorter)->toBeTrue('the setting changed nothing');
})->with('long id formats')->with(['asked as text' => [true], 'asked as a float' => [false]]);

it('does not run a new call on a late approval when the earlier id is another form of the same number', function (string $format, int|float|string $earlier, int|float|string $new): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', $earlier]]), new UserMessage('GO ON'), longIdStep(['c2' => ['Bob', $new]]), longIdAnswer($new, true)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats')->with([
    'a fraction as text, then as a float' => ['0.1234567890123456', 0.1234567890123456], 'a fraction as a float, then as text' => [0.1234567890123456, '0.1234567890123456'],
    'zeros in front, then the number' => ['007', 7], 'the number, then with zeros in front' => [7, '007'],
]);

it('runs neither of two calls of one step under an id with zeros in front and the same number without', function (string $format): void {
    $sent = longIdSend($format, [longIdStep(['c1' => ['Ann', '007'], 'c2' => ['Bob', '7']]), longIdAnswer('007', true), longIdAnswer('7', true)]);

    expect($sent['ran'])->toBe([])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats');

it('keeps two texts apart that are the same only as numbers', function (string $format, string $one, string $other): void {
    $step = longIdStep(['c1' => ['Ann', $one], 'c2' => ['Bob', $other]]);
    $both = longIdSend($format, [$step, longIdAnswer($one, true), longIdAnswer($other, true)]);
    $first = longIdSend($format, [$step, longIdAnswer($one, true), longIdAnswer($other, false)]);

    expect([$both['ran'], $first['ran']])->toBe([['Ann', 'Bob'], ['Ann']])
        ->and([$both['code'], count($both['bodies']), $first['code'], count($first['bodies'])])->toBe([null, 1, null, 1]);
})->with('long id formats')->with(['beyond every float' => ['12e5678', '12e9999'], 'two long numbers' => [LONG_ID, LONG_ID_NEXT]]);

it('runs a call once whose question was read back with a long number as a float', function (string $format): void {
    $question = ToolApprovalRequest::fromArray(['approval_id' => (float) LONG_ID, 'tool_call_id' => 'c1', 'arguments_format' => ToolApprovalRequest::ARGUMENTS_AS_SENT]);
    $sent = longIdSend($format, [new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'])], [], [$question]), longIdAnswer((float) LONG_ID, true)]);

    expect($sent['ran'])->toBe(['Ann'])
        ->and([$sent['code'], count($sent['bodies'])])->toBe([null, 1]);
})->with('long id formats');
