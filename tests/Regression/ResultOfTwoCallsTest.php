<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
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
 * On OpenAI Responses a stored result has two ids: the id of its call and the
 * call_id it is sent under. When they name two calls of the conversation,
 * neither of the two runs, and each is read as a call that may have run. An id
 * that names no call is not judged here.
 */

/**
 * Sends the messages with the tool `pay`, which needs an approval.
 *
 * @param  list<mixed>  $messages
 * @param  array<string, mixed>  $options
 * @return array{code: ?string, message: string, ran: list<string>, sent: list<list<string>>} sent: the calls and outputs of each request
 */
function twoCallsSend(string $way, array $messages, array $options = []): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $ran = [];
    $code = null;
    $message = '';
    Http::swap(new Factory);
    Http::fake(function (Request $request) use (&$bodies, $way) {
        $bodies[] = $request->data();
        $reply = ['id' => 'resp_1', 'object' => 'response', 'model' => 'm', 'status' => 'completed', 'output' => [
            ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"ok":"yes"}', 'annotations' => []]]],
        ], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        return $way === 'streamed'
            ? Http::response('data: '.json_encode(['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]])."\n\n".'data: '.json_encode(['type' => 'response.completed', 'response' => $reply])."\n\n", 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($reply);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    })->requiresApproval();
    $schema = new ObjectSchema('o', 'o', [new StringSchema('ok', 'ok')], ['ok']);

    try {
        match ($way) {
            'text' => Prism::text()->using('openai', 'm')->withProviderOptions($options)->withTools([$tool])->withMaxSteps(2)->withMessages($messages)->asText(),
            'structured' => Prism::structured()->using('openai', 'm')->withProviderOptions($options)->withSchema($schema)->withTools([$tool])->withMaxSteps(2)->withMessages($messages)->asStructured(),
            'streamed' => iterator_count(Prism::text()->using('openai', 'm')->withProviderOptions($options)->withTools([$tool])->withMaxSteps(2)->withMessages($messages)->asStream()),
        };
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
        $message = $e->getMessage();
    }

    return ['code' => $code, 'message' => $message, 'ran' => $ran, 'sent' => array_map(fn (array $body): array => array_values(array_map(
        fn (array $item): string => ($item['type'] === 'function_call' ? 'call' : $item['output']).' '.($item['call_id'] ?? 'none'),
        array_filter($body['input'], fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call')),
    )), $bodies)];
}

/**
 * Two calls, Ann's and Bob's, then these results, each as its id, its call_id
 * and its text.
 *
 * @param  list<array{string, ?string, string}>  $results
 * @return list<mixed>
 */
function twoCallsChat(array $results, bool $bobLater = false, ?string $bobCallId = 'call_2'): array
{
    $ann = new ToolCall('fc_1', 'pay', ['to' => 'Ann'], 'call_1');
    $bob = new ToolCall('fc_2', 'pay', ['to' => 'Bob'], $bobCallId);
    $results = new ToolResultMessage(array_map(fn (array $result): ToolResult => new ToolResult($result[0], 'pay', ['to' => 'Ann'], $result[2], $result[1]), $results));

    return $bobLater
        ? [new UserMessage('GO'), new AssistantMessage('', [$ann]), new UserMessage('ON'), new AssistantMessage('', [$bob]), $results, new UserMessage('NEXT')]
        : [new UserMessage('GO'), new AssistantMessage('', [$ann, $bob]), $results, new UserMessage('NEXT')];
}

/** @return list<mixed> a step whose call of `pay` was asked about, and the answer */
function twoCallsAsked(bool $yes): array
{
    return [
        new AssistantMessage('', [new ToolCall('fc_3', 'pay', ['to' => 'Cid'], 'call_3')], [], [new ToolApprovalRequest('apr_1', 'fc_3', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $yes)]),
    ];
}

dataset('two calls ways', ['text', 'structured', 'streamed']);

const TWO_CALLS_MAY_HAVE_RUN = 'Tool call was interrupted, it may have run';

it('runs neither of two calls that the ids of one stored result name', function (array $messages, array $wire, string $way): void {
    expect(twoCallsSend($way, $messages))->toBe(['code' => null, 'message' => '', 'ran' => [], 'sent' => [$wire]]);
})->with([
    'the call_id of the other call' => [twoCallsChat([['fc_1', 'call_2', 'ONE']]), ['call call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', TWO_CALLS_MAY_HAVE_RUN.' call_2']],
    'the other way round' => [twoCallsChat([['fc_2', 'call_1', 'ONE']]), ['call call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', TWO_CALLS_MAY_HAVE_RUN.' call_2']],
    'each result has the call_id of the other' => [twoCallsChat([['fc_1', 'call_2', 'ONE'], ['fc_2', 'call_1', 'TWO']]), ['call call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', TWO_CALLS_MAY_HAVE_RUN.' call_2']],
    'the other call has its own result' => [twoCallsChat([['fc_1', 'call_2', 'ONE'], ['fc_2', 'call_2', 'TWO']]), ['call call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', 'TWO call_2']],
    'the first call has its own result' => [twoCallsChat([['fc_1', 'call_1', 'ONE'], ['fc_1', 'call_2', 'TWO']]), ['call call_1', 'call call_2', 'ONE call_1', TWO_CALLS_MAY_HAVE_RUN.' call_2']],
    'the call_id of one call where its id belongs' => [twoCallsChat([['call_1', 'call_2', 'ONE']]), ['call call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', TWO_CALLS_MAY_HAVE_RUN.' call_2']],
    'the other call has no call_id' => [twoCallsChat([['fc_1', 'fc_2', 'ONE']], bobCallId: null), ['call call_1', 'call fc_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', TWO_CALLS_MAY_HAVE_RUN.' fc_2']],
    'the other call is in a later step' => [twoCallsChat([['fc_1', 'call_2', 'ONE']], bobLater: true), ['call call_1', TWO_CALLS_MAY_HAVE_RUN.' call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_2']],
])->with('two calls ways');

it('runs a later call by its own answer behind results that name two calls each', function (bool $yes, array $ran, string $answer, string $way): void {
    $sent = twoCallsSend($way, [...twoCallsChat([['fc_1', 'call_2', 'ONE'], ['fc_2', 'call_1', 'TWO']]), ...twoCallsAsked($yes)]);

    expect([$sent['code'], $sent['ran'], $sent['sent']])->toBe([null, $ran, [['call call_1', 'call call_2', TWO_CALLS_MAY_HAVE_RUN.' call_1', TWO_CALLS_MAY_HAVE_RUN.' call_2', 'call call_3', "{$answer} call_3"]]]);
})->with([
    'a yes' => [true, ['Cid'], 'PAID Cid'],
    'a no' => [false, [], 'User denied tool execution'],
])->with('two calls ways');

it('goes on once the results are stored with the ids of their own calls', function (string $way): void {
    $sent = twoCallsSend($way, [...twoCallsChat([['fc_1', 'call_1', 'ONE'], ['fc_2', 'call_2', 'TWO']]), ...twoCallsAsked(true)]);

    expect([$sent['code'], $sent['ran'], $sent['sent']])->toBe([null, ['Cid'], [['call call_1', 'call call_2', 'ONE call_1', 'TWO call_2', 'call call_3', 'PAID Cid call_3']]]);
})->with('two calls ways');

it('sends a stored result of which only one id names a call, or both the same', function (array $messages, array $options, array $wire, string $way): void {
    $sent = twoCallsSend($way, $messages, $options);

    expect([$sent['code'], $sent['ran'], $sent['sent']])->toBe([null, [], [$wire]]);
})->with([
    'the id names no call' => [twoCallsChat([['fc_9', 'call_2', 'ONE']]), [], ['call call_1', 'call call_2', 'No approval response provided call_1', 'ONE call_2']],
    'the call_id names no call' => [twoCallsChat([['fc_1', 'call_9', 'ONE']]), [], ['call call_1', 'call call_2', 'ONE call_9', 'No approval response provided call_2']],
    'the call_id names a call of the response before' => [twoCallsChat([['fc_1', 'call_9', 'ONE']]), ['previous_response_id' => 'resp_0'], ['call call_1', 'call call_2', 'ONE call_9', 'No approval response provided call_2']],
    'both name the same call' => [twoCallsChat([['fc_1', 'call_1', 'ONE'], ['fc_2', 'call_2', 'TWO']]), [], ['call call_1', 'call call_2', 'ONE call_1', 'TWO call_2']],
    'both are the call_id of one call' => [twoCallsChat([['call_1', 'call_1', 'ONE'], ['fc_2', 'call_2', 'TWO']]), [], ['call call_1', 'call call_2', 'ONE call_1', 'TWO call_2']],
    'an id that two steps use' => [[
        new UserMessage('GO'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Ann'], 'call_1')]), new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Ann'], 'ONE', 'call_1')]),
        new UserMessage('ON'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_2')]), new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'Bob'], 'TWO', 'call_2')]), new UserMessage('NEXT'),
    ], [], ['call call_1', 'ONE call_1', 'call call_2', 'TWO call_2']],
])->with('two calls ways');
