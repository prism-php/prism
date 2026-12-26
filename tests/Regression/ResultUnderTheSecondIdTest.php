<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;

/*
 * A call has its own id and can have a second one, its call_id. A stored
 * result under either is read as the result of the call. Read: which tools ran,
 * compared first and alone, and what the request holds, on three sends of the
 * same stored conversation.
 */

const SECOND_ID_MAY_HAVE_RUN = 'Tool call was interrupted, it may have run';
const SECOND_ID_TWO_QUESTIONS = 'Not run: this call has more than one question, so it is not clear which answer belongs to it.';

/** A provider of an application that extends none of ours, and its handler. */
final class SecondIdProvider extends Provider
{
    public function text(TextRequest $request): TextResponse
    {
        return (new SecondIdHandler)->handle($request);
    }
}

final class SecondIdHandler
{
    use CallsTools;

    /** @var list<list<array{string, string}>> what each request would send */
    public static array $read = [];

    public function handle(TextRequest $request): TextResponse
    {
        $this->resolveToolApprovals($request);
        $read = [];

        foreach ($request->messages() as $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $read[] = [$result->toolCallId, (string) $result->result];
            }
        }

        self::$read[] = $read;

        return new TextResponse(collect([]), 'done', FinishReason::Stop, [], [], new Usage(0, 0), new Meta('own', 'm'), collect([]));
    }
}

function secondIdReply(string $format, string $mode): string
{
    $text = '{"said":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $run = ['id' => 'resp_9', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]]];

    if ($mode === 'stream') {
        return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", [
            ['type' => 'response.output_text.delta', 'delta' => $text],
            ['type' => 'response.completed', 'response' => $run],
        ]));
    }

    return (string) json_encode(match ($format) {
        'responses' => $run,
        'anthropic' => ['id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => $usage],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
    });
}

/** The results of a request, read from its bytes: what each is sent under, and its text. @return list<array{string, string}> */
function secondIdRead(string $format, string $body): array
{
    $sent = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    $read = [];

    foreach ($sent['input'] ?? $sent['messages'] ?? $sent['contents'] ?? [] as $entry) {
        if (($entry['type'] ?? null) === 'function_call_output') {
            $read[] = [(string) $entry['call_id'], (string) $entry['output']];
        }

        foreach ($format === 'responses' || ! is_array($entry['content'] ?? null) ? [] : $entry['content'] as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $read[] = [(string) $block['tool_use_id'], is_string($block['content']) ? $block['content'] : (string) json_encode($block['content'])];
            }
        }

        foreach ($entry['parts'] ?? [] as $part) {
            if (isset($part['functionResponse'])) {
                $read[] = [(string) $part['functionResponse']['name'], (string) json_decode((string) $part['functionResponse']['response']['content'], true)];
            }
        }
    }

    return $read;
}

/** @return array{ran: list<string>, sent: int, error: ?string, read: list<array{string, string}>} what one send of the stored conversation did */
function secondIdSend(string $format, string $mode, array $messages): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $ran = [];
    SecondIdHandler::$read = [];
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $format, $mode) {
        $bodies[] = (string) $request->body();

        return Http::response(secondIdReply($format, $mode), 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });
    $look = Tool::as('look')->for('l')->withStringParameter('to', 'to')->using(fn (string $to): string => 'looked');

    if ($format === 'own') {
        app(PrismManager::class)->extend('own', fn (): Provider => new SecondIdProvider, replace: true);
    }

    $error = null;

    try {
        $request = $mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('answer', 'a', [new StringSchema('said', 's')], ['said'])) : Prism::text();
        $request = $request->using($format === 'responses' ? 'openai' : $format, 'm')->withTools([$pay, $look])->withMaxSteps(3)->withMessages($messages);
        match ($mode) {
            'text' => $request->asText(),
            'structured' => $request->asStructured(),
            'stream' => iterator_count($request->asStream()),
        };
    } catch (Throwable $thrown) {
        $error = method_exists($thrown, 'code') && is_string($thrown->code()) ? $thrown->code() : $thrown::class.': '.$thrown->getMessage();
    }

    $read = $format === 'own' ? SecondIdHandler::$read : array_map(fn (string $body): array => secondIdRead($format, $body), $bodies);

    return ['ran' => $ran, 'sent' => count($read), 'error' => $error, 'read' => $read[0] ?? []];
}

/** @return array{array{ran: list<string>, sent: int, error: ?string, read: list<array{string, string}>}, list<array{list<string>, ?string}>, string} the first of three sends, the runs and errors of the others, and all of it as a text */
function secondIdSeen(string $format, string $mode, array $messages): array
{
    $sends = array_map(fn (): array => secondIdSend($format, $mode, [new UserMessage('go'), ...$messages]), [1, 2, 3]);

    return [
        $sends[0],
        array_map(fn (array $send): array => [$send['ran'], $send['error']], array_slice($sends, 1)),
        (string) json_encode($sends, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
    ];
}

function secondIdCall(int $n, string $tool = 'pay'): ToolCall
{
    return new ToolCall("fc_{$n}", $tool, ['to' => [1 => 'Ann', 2 => 'Bob'][$n]], "call_{$n}");
}

function secondIdResult(string $id, ?string $callId, string $text = 'ONE', string $tool = 'pay'): ToolResult
{
    return new ToolResult($id, $tool, ['to' => 'Ann'], $text, $callId);
}

/** What a result of this call is sent under. */
function secondIdSentUnder(string $format, int $n = 1): string
{
    return match ($format) {
        'responses' => "call_{$n}",
        'gemini' => 'pay',
        default => "fc_{$n}",
    };
}

/** Ann's call with one question under each of these ids. */
function secondIdAsked(string ...$ids): AssistantMessage
{
    return new AssistantMessage('', [secondIdCall(1)], [], array_map(fn (int $at, string $id): ToolApprovalRequest => new ToolApprovalRequest('apr_'.($at + 1), $id), array_keys($ids), $ids));
}

/** @return array<string, array{string, string, list<object>, ?list<array{string, string}>}> the format, the way, what is stored, and what the model reads */
function secondIdRows(): array
{
    $rows = [];
    $yes = new ToolApprovalResponse('apr_1', true);
    $yesToTwo = new ToolApprovalResponse('apr_2', true);
    $question = new ToolApprovalRequest('apr_1', 'fc_1');
    $step = secondIdAsked('fc_1');
    $reply = new AssistantMessage('One moment.');
    $shapes = ['no call_id' => ['call_1', null], 'the call_id twice' => ['call_1', 'call_1'], 'only the call_id fits' => ['fc_9', 'call_1']];

    foreach ([['responses', 'text'], ['responses', 'structured'], ['responses', 'stream'], ['anthropic', 'text'], ['gemini', 'text']] as [$format, $mode]) {
        foreach ($shapes as $shape => $ids) {
            $result = new ToolResultMessage([secondIdResult(...$ids)], [$yes]);
            $read = [[secondIdSentUnder($format), 'ONE']];
            $rows["{$format} {$mode}, {$shape}"] = [$format, $mode, [$step, $result], $read];

            if ($format === 'responses' || $shape === 'no call_id') {
                $rows["{$format} {$mode}, {$shape}, behind a reply"] = [$format, $mode, [$step, $reply, $result], $read];
            }
        }
    }

    foreach ($shapes as $shape => $ids) {
        $rows["a provider of the application, {$shape}"] = ['own', 'text', [$step, new ToolResultMessage([secondIdResult(...$ids)], [$yes])], [['fc_1', 'ONE']]];
    }

    $one = new ToolResultMessage([secondIdResult('call_1', null)], [$yes]);
    $rows['behind a user message'] = ['responses', 'text', [$step, new UserMessage('and'), $one], [['call_1', 'ONE']]];
    $rows['the question stands in a message of its own'] = ['responses', 'text', [$step, new AssistantMessage('', [], [], [$question]), $one], [['call_1', 'ONE']]];
    $rows['the stored text is that of a denial'] = ['responses', 'text', [$step, $reply, new ToolResultMessage([secondIdResult('call_1', null, 'User denied tool execution')], [$yes])], [['call_1', 'User denied tool execution']]];

    $both = new AssistantMessage('', [secondIdCall(1), secondIdCall(2)], [], [$question, new ToolApprovalRequest('apr_2', 'fc_2')]);
    $open = new AssistantMessage('', [], [], [new ToolApprovalRequest('apr_2', 'call_1')]);

    foreach (['responses', 'anthropic', 'gemini'] as $format) {
        $under = secondIdSentUnder($format);
        $twoQuestions = [[$under, SECOND_ID_TWO_QUESTIONS]];
        $rows["{$format}, the two ids name two calls"] = [$format, 'text', [$both, new ToolResultMessage([secondIdResult('fc_1', 'call_2')], [$yes, $yesToTwo])], [[$under, SECOND_ID_MAY_HAVE_RUN], [secondIdSentUnder($format, 2), SECOND_ID_MAY_HAVE_RUN]]];
        $rows["{$format}, a second question under the call_id is denied"] = [$format, 'text', [secondIdAsked('fc_1', 'call_1'), new ToolResultMessage([], [$yes, new ToolApprovalResponse('apr_2', false, 'TOO MUCH')])], [[$under, 'TOO MUCH']]];
        $rows["{$format}, a second question under the call_id has no answer"] = [$format, 'text', [secondIdAsked('fc_1', 'call_1'), new ToolResultMessage([], [$yes])], $twoQuestions];
        $rows["{$format}, a second question under its own id has no answer"] = [$format, 'text', [secondIdAsked('fc_1', 'fc_1'), new ToolResultMessage([], [$yes])], $twoQuestions];
        $rows["{$format}, two questions under its own id, a yes to both"] = [$format, 'text', [secondIdAsked('fc_1', 'fc_1'), new ToolResultMessage([], [$yes, $yesToTwo])], $twoQuestions];
        $rows["{$format}, one question under each id, a yes to both"] = [$format, 'text', [secondIdAsked('fc_1', 'call_1'), new ToolResultMessage([], [$yes, $yesToTwo])], $twoQuestions];
        $rows["{$format}, a later open question under the call_id"] = [$format, 'text', [$step, new ToolResultMessage([], [$yes]), $open], $twoQuestions];
        $rows["{$format}, under both of its ids"] = [$format, 'text', [$step, new ToolResultMessage([secondIdResult('fc_1', 'call_1')], [$yes])], [[$under, 'ONE']]];
        $rows["{$format}, under both of its ids, behind a reply"] = [$format, 'text', [$step, $reply, new ToolResultMessage([secondIdResult('fc_1', 'call_1')], [$yes])], [[$under, 'ONE']]];
    }

    $rows['a later open question under the call_id, before the yes'] = ['responses', 'text', [$step, $open, new ToolResultMessage([], [$yes])], [['call_1', SECOND_ID_TWO_QUESTIONS]]];
    $rows['the result has the name of a call without a result'] = ['gemini', 'text', [new AssistantMessage('', [secondIdCall(1), secondIdCall(2, 'look')], [], [$question]), new ToolResultMessage([secondIdResult('call_1', null, tool: 'look')], [$yes])], [['pay', 'ONE']]];
    $rows['no call has the id'] = ['responses', 'text', [$step, new ToolResultMessage([secondIdResult('fc_7', 'call_7')], [$yes])], null];
    $rows['a streamed call whose two ids are the same'] = ['responses', 'stream', [new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'Ann'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'call_1')]), new ToolResultMessage([secondIdResult('call_1', 'call_1')], [$yes])], [['call_1', 'ONE']]];
    $rows['the result stands before its call and behind an earlier step'] = ['responses', 'text', [new AssistantMessage('', [secondIdCall(2, 'look')]), new ToolResultMessage([new ToolResult('fc_2', 'look', ['to' => 'Bob'], 'TWO', 'call_2'), secondIdResult('fc_1', 'call_1')]), $step, new ToolResultMessage([], [$yes])], null];
    $rows['the result of a step before, and a call that waits'] = ['responses', 'text', [new AssistantMessage('', [secondIdCall(1)]), new ToolResultMessage([secondIdResult('call_1', 'call_1')]), new UserMessage('and Bob'), new AssistantMessage('', [secondIdCall(2)], [], [new ToolApprovalRequest('apr_2', 'fc_2')])], [['call_1', 'ONE'], ['call_2', 'No approval response provided']]];

    foreach (['responses', 'anthropic'] as $format) {
        $rows["{$format}, a denial is stored behind the yes"] = [$format, 'text', [$step, new ToolResultMessage([secondIdResult('call_1', 'call_1')], [$yes]), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', false)])], [[secondIdSentUnder($format), 'ONE']]];
    }

    return $rows;
}

it('runs no call whose result or further question is stored under one of its two ids', function (string $format, string $mode, array $messages, ?array $read): void {
    [$first, $again, $all] = secondIdSeen($format, $mode, $messages);

    expect([$first['ran'], array_column($again, 0)])->toBe([[], [[], []]], $all);

    if ($read !== null) {
        expect($first['read'])->toBe($read, $all)
            ->and([$first['sent'], $first['error'], $again])->toBe([1, null, [[[], null], [[], null]]], $all);
    }
})->with(secondIdRows());

/** Ann's call runs in the first send, once, and the model reads what the tool gave. */
function secondIdRunsOnce(string $format, string $mode, array $messages): void
{
    $first = secondIdSend($format, $mode, [new UserMessage('go'), ...$messages]);
    $all = (string) json_encode($first, JSON_UNESCAPED_SLASHES);

    expect($first['ran'])->toBe(['Ann'], $all)
        ->and([$first['sent'], $first['error']])->toBe([1, null], $all)
        ->and($first['read'])->toContain([secondIdSentUnder($format), 'paid Ann']);
}

it('runs an approved call once that has no result of its own', function (string $format, string $mode, ?array $result): void {
    secondIdRunsOnce($format, $mode, [secondIdAsked('fc_1'), new ToolResultMessage($result === null ? [] : [secondIdResult(...$result)], [new ToolApprovalResponse('apr_1', true)])]);
})->with([
    'responses text' => ['responses', 'text', null],
    'responses structured' => ['responses', 'structured', null],
    'responses stream' => ['responses', 'stream', null],
    'anthropic text' => ['anthropic', 'text', null],
    'gemini text' => ['gemini', 'text', null],
    'a provider of the application' => ['own', 'text', null],
    'a provider of the application, beside a result under other ids' => ['own', 'text', ['fc_7', 'call_7']],
]);

it('runs an approved call once whose result stands before it', function (): void {
    secondIdRunsOnce('responses', 'text', [new ToolResultMessage([secondIdResult('fc_1', 'call_1')]), secondIdAsked('fc_1'), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])]);
});

it('runs no approved call when the turn behind it is a copy of an earlier one', function (string $format): void {
    $stored = $format === 'responses'
        ? ['output_items' => [['id' => 'fc_2', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_2', 'name' => 'look', 'arguments' => '{"to": "Bo']]]
        : ['content_blocks' => [['input' => [], 'type' => 'tool_use', 'id' => 'fc_2', 'name' => 'look']], 'stop_reason' => 'tool_use'];
    $turn = fn (array|string $arguments): AssistantMessage => new AssistantMessage('', [new ToolCall('fc_2', 'look', $arguments, 'call_2')], $stored);
    $result = fn (string $text): ToolResultMessage => new ToolResultMessage([new ToolResult('fc_2', 'look', [], $text, 'call_2')]);
    [$first, $again, $all] = secondIdSeen($format, 'text', [
        $turn(']'), $result('Tool call arguments for tool look are not valid JSON'),
        secondIdAsked('fc_1'), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
        $turn([]), $result('Tool call was interrupted, it may have run'),
    ]);

    expect([$first['ran'], array_column($again, 0)])->toBe([[], [[], []]], $all);
})->with(['responses', 'anthropic']);
