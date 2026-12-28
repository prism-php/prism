<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismUnprojectableRequestException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Support\RequestPayloadProjection;
use Prism\Prism\Support\ToolCallIdText;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A denial whose approval id is empty names no question. It counts for every
 * question of the step it is stored after, and the model reads its reason. An
 * approval without an id counts for no other question.
 */

/** @return array{code: ?string, ran: list<string>, bodies: list<string>} */
function denialsSend(string $format, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = $ran = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format) {
        $bodies[] = (string) $request->body();
        $whole = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
        $events = [
            ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'OK']], ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop'],
        ];

        return $format === 'chat'
            ? Http::response(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]])
            : Http::response(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $pending = Prism::text()->using($format === 'chat' ? 'openai' : 'anthropic', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages([new UserMessage('GO'), ...$messages]);

    try {
        $format === 'chat' ? $pending->asText() : iterator_count($pending->asStream());
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies];
}

/** @param  array<string, string>  $calls  who is paid, by the id of the call; its question is the id with a q */
function denialsStep(array $calls): AssistantMessage
{
    return new AssistantMessage(
        '',
        array_map(fn (string $id, string $to): ToolCall => new ToolCall($id, 'pay', ['to' => $to]), array_keys($calls), array_values($calls)),
        [],
        array_map(fn (string $id): ToolApprovalRequest => new ToolApprovalRequest("q{$id}", $id, ToolApprovalRequest::ARGUMENTS_AS_SENT), array_keys($calls)),
    );
}

/** An answer read from a stored row, as an application reads it: an id that is no text is an empty one. */
function denialsAnswer(array $row): ToolApprovalResponse
{
    $id = $row['approval_id'] ?? '';

    return new ToolApprovalResponse(is_string($id) ? $id : '', $row['approved'], $row['approved'] === true ? null : 'Not today.');
}

/** @return list<Message> */
function denialsStored(bool $together, ToolApprovalResponse ...$answers): array
{
    return $together ? [new ToolResultMessage([], array_values($answers))] : array_map(fn (ToolApprovalResponse $answer): Message => new ToolResultMessage([], [$answer]), array_values($answers));
}

dataset('denials formats', ['anthropic, streamed' => ['anthropic'], 'chat, whole' => ['chat']]);
dataset('denials rows', [
    'null' => [['approval_id' => null]],
    'missing' => [[]],
    'a list' => [['approval_id' => ['q1']]],
    'empty text' => [['approval_id' => '']],
    'only spaces' => [['approval_id' => '  ']],
    'only a zero-width space' => [['approval_id' => "\u{200B}"]],
]);

it('does not run a call beside a denial without an approval id', function (string $format, array $row, bool $denialFirst, bool $together): void {
    $answers = [denialsAnswer(['approval_id' => 'qc1', 'approved' => true]), denialsAnswer([...$row, 'approved' => false])];
    $sent = denialsSend($format, [denialsStep(['c1' => 'Ann']), ...denialsStored($together, ...($denialFirst ? array_reverse($answers) : $answers))]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['bodies'][0])->toContain('Not today.');
})->with('denials formats')->with('denials rows')->with(['the approval first' => [false], 'the denial first' => [true]])->with(['in two messages' => [false], 'in one message' => [true]]);

it('does not run any call of the step beside such a denial', function (string $format): void {
    $sent = denialsSend($format, [denialsStep(['c1' => 'Ann', 'c2' => 'Bob']), ...denialsStored(false, denialsAnswer(['approval_id' => 'qc1', 'approved' => true]), denialsAnswer(['approval_id' => 'qc2', 'approved' => true]), denialsAnswer(['approved' => false]))]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and(substr_count($sent['bodies'][0], 'Not today.'))->toBe(2);
})->with('denials formats');

it('says that the call may have run when a reply stands between the approval and such a denial', function (string $format, array $row): void {
    $sent = denialsSend($format, [
        denialsStep(['c1' => 'Ann']), ...denialsStored(false, denialsAnswer(['approval_id' => 'qc1', 'approved' => true])), new AssistantMessage('Done.'),
        new UserMessage('STOP'), ...denialsStored(false, denialsAnswer([...$row, 'approved' => false])),
    ]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['bodies'][0])->toContain('"Tool call has no stored result, it may have run. Not today."');
})->with('denials formats')->with('denials rows');

it('says that an answer without an approval id was no clear yes', function (string $format): void {
    $sent = denialsSend($format, [denialsStep(['c1' => 'Ann']), ...denialsStored(false, denialsAnswer(['approval_id' => 'qc1', 'approved' => true]), denialsAnswer(['approved' => 'yes']))]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['bodies'][0])->toContain('Not approved: the stored answer was not a clear yes.');
})->with('denials formats');

it('runs the approved call once where no denial counts for it', function (string $format, Closure $messages): void {
    $sent = denialsSend($format, $messages());

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, ['Ann'], 1]);
})->with('denials formats')->with([
    'one approval' => [fn (): array => [denialsStep(['c1' => 'Ann']), ...denialsStored(false, denialsAnswer(['approval_id' => 'qc1', 'approved' => true]))]],
    'an approval without an id beside it' => [fn (): array => [denialsStep(['c1' => 'Ann']), ...denialsStored(false, denialsAnswer(['approved' => true]), denialsAnswer(['approval_id' => 'qc1', 'approved' => true]))]],
    'a denial of the other call, by its id' => [fn (): array => [denialsStep(['c1' => 'Ann', 'c2' => 'Bob']), ...denialsStored(false, denialsAnswer(['approval_id' => 'qc2', 'approved' => false]), denialsAnswer(['approval_id' => 'qc1', 'approved' => true]))]],
    'a denial without an id of an earlier step' => [fn (): array => [
        denialsStep(['c0' => 'Bob']), ...denialsStored(false, denialsAnswer(['approved' => false])), new UserMessage('AGAIN'),
        denialsStep(['c1' => 'Ann']), ...denialsStored(false, denialsAnswer(['approval_id' => 'qc1', 'approved' => true])),
    ]],
]);

it('does not run a call on an approval without an id', function (string $format, array $row): void {
    $sent = denialsSend($format, [denialsStep(['c1' => 'Ann']), ...denialsStored(false, denialsAnswer([...$row, 'approved' => true]))]);

    expect([$sent['code'], $sent['ran'], count($sent['bodies'])])->toBe([null, [], 1])
        ->and($sent['bodies'][0])->toContain('No approval response provided');
})->with('denials formats')->with('denials rows');

it('reads no approved call as waiting beside such a denial', function (bool $denied): void {
    $messages = [
        new AssistantMessage('', [new ToolCall('x', 'pay', ['to' => 'Ann'], 'r1'), new ToolCall('x ', 'pay', ['to' => 'Bob'], 'r2')]),
        new ToolResultMessage([new ToolResult('x', 'pay', ['to' => 'Ann'], 'PAID', 'r2')]),
        denialsStep(['c1' => 'Ann']),
        ...denialsStored(false, denialsAnswer(['approval_id' => 'qc1', 'approved' => true]), ...($denied ? [denialsAnswer(['approved' => false])] : [])),
    ];
    $refused = false;

    try {
        ToolCallIdText::refuseAlikeIn($messages);
    } catch (PrismException) {
        $refused = true;
    }

    expect($refused)->toBe(! $denied);
})->with(['with the denial' => [true], 'with the approval alone' => [false]]);

it('projects no request while such a denial still has to be written for a call', function (bool $approved): void {
    $tools = [Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(fn (string $to): string => 'PAID'), Tool::as('look')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => 'SEEN')];
    $step = new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann']), new ToolCall('c2', 'look', ['to' => 'Bob'])], [], [new ToolApprovalRequest('qc2', 'c2', ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $request = Prism::text()->using('anthropic', 'm')->withTools($tools)->withMessages([
        new UserMessage('GO'), $step, new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'Ann'], 'PAID')], [denialsAnswer(['approved' => $approved])]),
    ])->toRequest();
    $refused = false;

    try {
        RequestPayloadProjection::assertProjectable($request);
    } catch (PrismUnprojectableRequestException) {
        $refused = true;
    }

    expect($refused)->toBe(! $approved);
})->with(['a denial' => [false], 'an approval' => [true]]);
