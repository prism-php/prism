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
 * A call runs when a person said yes to the one question about it. A second
 * question about the call can stand beside it, in a message of its own, or
 * beside a stored copy of the call: then the call does not run. A call that has
 * its result is finished, and a new call under its id has a question and an
 * answer of its own. So has a call that is asked about again after a no.
 */

/** @return array{code: ?string, ran: list<string>, bodies: list<string>, kept: list<Message>} */
function questionsSend(string $format, bool $stream, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = $ran = $kept = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $stream) {
        $bodies[] = (string) $request->body();
        $whole = $format === 'chat'
            ? ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, $stream ? 'delta' : 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]
            : ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
        $events = $format === 'chat' ? [$whole] : [
            ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'OK']], ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop'],
        ];

        return Http::response($stream ? implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)).($format === 'chat' ? "data: [DONE]\n\n" : '') : $whole, 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $pending = Prism::text()->using($format === 'chat' ? 'openai' : 'anthropic', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages([new UserMessage('GO'), ...$messages]);

    try {
        $kept = $stream ? [] : $pending->asText()->messages->slice(1)->values()->all();

        if ($stream) {
            iterator_count($pending->asStream());
        }
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies, 'kept' => $kept];
}

/**
 * @param  array<string, string>  $calls  who is paid, by the id of the call
 * @param  array<string, mixed>  $asks  the id of the call as it is stored, by the approval id
 */
function questionsStep(array $calls, array $asks, string $text = ''): AssistantMessage
{
    return new AssistantMessage(
        $text,
        array_map(fn (string $id, string $to): ToolCall => new ToolCall($id, 'pay', ['to' => $to]), array_keys($calls), array_values($calls)),
        [],
        array_map(fn (string $approvalId, mixed $callId): ToolApprovalRequest => ToolApprovalRequest::fromArray(['approval_id' => $approvalId, 'tool_call_id' => $callId, 'arguments_format' => 1]), array_keys($asks), array_values($asks)),
    );
}

/** One message for each answer. A no has a reason. @param array<string, mixed> $answers @return list<Message> */
function questionsAnswers(array $answers): array
{
    return array_map(fn (string $id, mixed $yes): Message => new ToolResultMessage([], [
        // Called from inside PHP, so an answer that is no boolean gets here as it is stored.
        (new ReflectionClass(ToolApprovalResponse::class))->newInstance($id, $yes, $yes === false ? 'Not today.' : null),
    ]), array_keys($answers), array_values($answers));
}

function questionsResult(string $id, string $to, string $text): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($id, 'pay', ['to' => $to], $text)]);
}

dataset('questions formats', ['anthropic', 'chat']);
dataset('questions ways', ['whole' => [false], 'streamed' => [true]]);

it('does not run a call when one question about it was answered with a no', function (string $format, bool $stream, Closure $asked, array $answers): void {
    $sent = questionsSend($format, $stream, [...$asked(), ...questionsAnswers($answers)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['bodies'][0])->toContain('Not today.');
})->with('questions formats')->with('questions ways')->with([
    'beside the call' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1', 'q2' => 'c1'])]],
    'in a message of its own after it' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q2' => 'c1'], 'One more question.')]],
    'in a message of its own before it' => [fn (): array => [questionsStep([], ['q2' => 'c1'], 'One more question.'), questionsStep(['c1' => 'Ann'], ['q1' => 'c1'])]],
    'in a message of its own, with a space after the id' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q2' => 'c1 '], 'One more question.')]],
    'beside a second copy of the call' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep(['c1' => 'Ann'], ['q2' => 'c1'])]],
])->with([
    'its own yes, the other no' => [['q1' => true, 'q2' => false]], 'its own no, the other yes' => [['q1' => false, 'q2' => true]],
    'the other no first' => [['q2' => false, 'q1' => true]], 'its own no last' => [['q2' => true, 'q1' => false]],
    'one no and no other answer' => [['q1' => false]],
]);

it('does not run a call with two questions when both were answered with a yes', function (string $format, bool $stream, Closure $asked): void {
    $sent = questionsSend($format, $stream, [...$asked(), ...questionsAnswers(['q1' => true, 'q2' => true])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways')->with([
    'both beside the call' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1', 'q2' => 'c1'])]],
    'one in a message of its own' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q2' => 'c1'], 'One more question.')]],
]);

it('takes a yes back when a later answer to the same question is not a yes', function (string $format, bool $stream, mixed $later, bool $first): void {
    $answers = [...questionsAnswers(['q1' => true]), ...questionsAnswers(['q1' => $later])];
    $sent = questionsSend($format, $stream, [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...($first ? array_reverse($answers) : $answers)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways')->with(['a no' => [false], 'the text yes' => ['yes'], 'the text true' => ['true'], '2' => [2]])->with(['after the yes' => [false], 'before the yes' => [true]]);

/*
 * A question whose own id cannot be read names no call. It could mean each
 * call of its step that still waits, or, in a message of its own, each one
 * that waits before it.
 */
it('runs none of the calls a question with an unreadable id could mean', function (string $format, bool $stream, mixed $id, bool $apart, ?bool $answer): void {
    $calls = ['c1' => 'Ann', 'c2' => 'Bob'];
    $asked = $apart
        ? [questionsStep($calls, ['q1' => 'c1', 'q2' => 'c2']), questionsStep([], ['q3' => $id], 'One more question.')]
        : [questionsStep($calls, ['q1' => 'c1', 'q2' => 'c2', 'q3' => $id])];
    $sent = questionsSend($format, $stream, [...$asked, ...questionsAnswers(['q1' => true, 'q2' => true, ...($answer === null ? [] : ['q3' => $answer])])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways')->with(['nothing' => [null], 'a list' => [['c1']], 'an object' => [(object) ['id' => 'c1']], 'empty text' => ['']])
    ->with(['beside the calls' => [false], 'in a message of its own' => [true]])->with(['answered no' => [false], 'answered yes' => [true], 'not answered' => [null]]);

it('does not run a new call on the yes to an earlier question', function (string $format, bool $stream, array $between): void {
    $sent = questionsSend($format, $stream, [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => true]), ...$between, questionsStep(['c1' => 'Ann'], ['q1' => 'c1'])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways')->with([
    'nothing between them' => [[]], 'a message of the user between them' => [[new UserMessage('AGAIN')]], 'a reply between them' => [[new AssistantMessage('Not yet.'), new UserMessage('AGAIN')]],
]);

/** One message for each answer to the question q1. @return list<Message> */
function questionsAnswersToOne(bool ...$answers): array
{
    return array_merge(...array_map(fn (bool $answer): array => questionsAnswers(['q1' => $answer]), $answers));
}

/** The questions of two messages in the first one. */
function questionsTogether(AssistantMessage $step, AssistantMessage $other): AssistantMessage
{
    return new AssistantMessage($step->content, $step->toolCalls, [], [...$step->toolApprovalRequests, ...$other->toolApprovalRequests]);
}

dataset('questions that share an approval id', [
    'the other question behind the step' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c9'])]],
    'the other question behind the step, about a call of it' => [fn (): array => [questionsStep(['c1' => 'Ann', 'c2' => 'Bob'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c2'])]],
    'the other question before the step' => [fn (): array => [questionsStep([], ['q1' => 'c9']), questionsStep(['c1' => 'Ann'], ['q1' => 'c1'])]],
    'the other question in the step' => [fn (): array => [questionsTogether(questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c9']))]],
    'the other question in the step, about a call of it' => [fn (): array => [questionsTogether(questionsStep(['c1' => 'Ann', 'c2' => 'Bob'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c2']))]],
]);

it('runs no call on an answer that two questions share', function (string $format, bool $stream, Closure $asked, array $answers): void {
    $sent = questionsSend($format, $stream, [...$asked(), ...questionsAnswersToOne(...$answers)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways')->with('questions that share an approval id')->with([
    'one yes' => [[true]], 'two yeses' => [[true, true]], 'a yes and a no' => [[true, false]], 'a no and a yes' => [[false, true]], 'one no' => [[false]],
]);

it('runs no call on a yes that a second question shares later', function (string $format, bool $stream): void {
    $sent = questionsSend($format, $stream, [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswersToOne(true), questionsStep([], ['q1' => 'c9'])]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways');

it('takes a question that is stored twice as one, and a no over every copy', function (string $format, bool $stream, array $answers, array $ran): void {
    $sent = questionsSend($format, $stream, [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c1']), ...questionsAnswersToOne(...$answers)]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, $ran, 1]);
})->with('questions formats')->with('questions ways')->with([
    'a yes' => [[true], ['Ann']], 'two yeses' => [[true, true], ['Ann']], 'a yes, then a no' => [[true, false], []], 'a no, then a yes' => [[false, true], []],
]);

it('runs no call on a question stored twice when its id names two calls', function (string $format, bool $stream, string $earlier): void {
    $sent = questionsSend($format, $stream, [
        questionsStep(['c1' => $earlier], ['q0' => 'c1']), questionsResult('c1', $earlier, "PAID {$earlier}"), new UserMessage('AGAIN'),
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c1']), ...questionsAnswersToOne(true),
    ]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways')->with(['with the same arguments' => ['Ann'], 'with other arguments' => ['Bob']]);

it('stops a call by a no to a question about it that uses the approval id of another', function (string $format, bool $stream): void {
    $sent = questionsSend($format, $stream, [
        questionsStep(['c1' => 'Ann', 'c2' => 'Bob'], ['q1' => 'c1', 'q2' => 'c2']), questionsStep([], ['q1' => 'c2']), ...questionsAnswers(['q1' => false, 'q2' => true]),
    ]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1]);
})->with('questions formats')->with('questions ways');

/*
 * An application that stores only the texts holds no result for the calls that
 * were denied, however often they were asked about.
 */
it('asks about a call again after a no, and runs it on each new yes', function (string $format, bool $storesMessages): void {
    $chat = $seen = [];

    foreach (['q1' => false, 'q2' => false, 'q3' => true, 'q4' => true] as $question => $answer) {
        $asked = [...$chat, new UserMessage('AGAIN'), questionsStep(['c1' => 'Ann'], [$question => 'c1']), ...questionsAnswers([$question => $answer])];
        $sent = questionsSend($format, false, $asked);
        $seen[] = [$sent['code'], $sent['ran'], count($sent['bodies'])];
        $chat = $storesMessages ? $sent['kept'] : [...$asked, new AssistantMessage('OK')];
    }

    expect($seen)->toBe([[null, [], 1], [null, [], 1], [null, ['Ann'], 1], [null, ['Ann'], 1]]);
})->with('questions formats')->with(['the messages are stored' => [true], 'only the texts are stored' => [false]]);

it('runs a call that nobody said no to', function (string $format, bool $stream, Closure $chat, array $ran): void {
    $sent = questionsSend($format, $stream, $chat());

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, $ran, 1]);
})->with('questions formats')->with('questions ways')->with([
    'one question, one yes' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => true])], ['Ann']],
    'its question shown again in a message of its own' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep([], ['q1' => 'c1'], 'Still waiting.'), ...questionsAnswers(['q1' => true])], ['Ann']],
    'a no to the call beside it' => [fn (): array => [questionsStep(['c1' => 'Ann', 'c2' => 'Bob'], ['q1' => 'c1', 'q2' => 'c2']), ...questionsAnswers(['q1' => true, 'q2' => false])], ['Ann']],
    'the call beside one whose approval id a second question shares' => [fn (): array => [
        questionsStep(['c1' => 'Ann', 'c2' => 'Bob'], ['q1' => 'c1', 'q2' => 'c2']), questionsStep([], ['q1' => 'c9']), ...questionsAnswers(['q1' => true, 'q2' => true]),
    ], ['Bob']],
    'two copies of a call in two steps, both answered with a yes' => [fn (): array => [questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), questionsStep(['c1' => 'Ann'], ['q2' => 'c1']), ...questionsAnswers(['q1' => true, 'q2' => true])], ['Ann']],
    'a new call under the id of a finished one' => [fn (): array => [
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => true]), questionsResult('c1', 'Ann', 'PAID Ann'), new UserMessage('AGAIN'),
        questionsStep(['c1' => 'Bob'], ['q2' => 'c1']), ...questionsAnswers(['q2' => true]),
    ], ['Bob']],
    'a new call under the id of a denied one' => [fn (): array => [
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => false]), questionsResult('c1', 'Ann', 'Not today.'), new UserMessage('AGAIN'),
        questionsStep(['c1' => 'Ann'], ['q2' => 'c1']), ...questionsAnswers(['q2' => true]),
    ], ['Ann']],
    'the same call asked about again after a no, without a result' => [fn (): array => [
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => false]), new UserMessage('AGAIN'),
        questionsStep(['c1' => 'Ann'], ['q2' => 'c1']), ...questionsAnswers(['q2' => true]),
    ], ['Ann']],
    'a new call with other arguments under the id of a denied one without a result' => [fn (): array => [
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => false]), new UserMessage('AGAIN'),
        questionsStep(['c1' => 'Bob'], ['q2' => 'c1']), ...questionsAnswers(['q2' => true]),
    ], ['Bob']],
    'a new call after a denied one, under a new id' => [fn (): array => [
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => false]), new UserMessage('AGAIN'),
        questionsStep(['c2' => 'Ann'], ['q2' => 'c2']), ...questionsAnswers(['q2' => true]),
    ], ['Ann']],
    'an unreadable question of a finished step' => [fn (): array => [
        questionsStep(['c1' => 'Ann'], ['q1' => 'c1', 'q3' => null]), questionsResult('c1', 'Ann', 'PAID Ann'), new UserMessage('AGAIN'),
        questionsStep(['c2' => 'Bob'], ['q2' => 'c2']), ...questionsAnswers(['q2' => true, 'q3' => false]),
    ], ['Bob']],
    'an unreadable question in a message before the step' => [fn (): array => [
        questionsStep([], ['q3' => null], 'One more question.'), questionsStep(['c1' => 'Ann'], ['q1' => 'c1']), ...questionsAnswers(['q1' => true, 'q3' => false]),
    ], ['Ann']],
]);
