<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Some servers of the Chat Completions format end a reply that holds tool calls
// with `stop`. A reply like that, streamed or whole, is handled as if it ended
// with `tool_calls`. Read from what ran, what the app sees and how often is asked.

const STOPPED_CALLS_PROVIDERS = ['openai', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'requesty', 'z'];

const STOPPED_CALLS_WHOLE = '{"to":"Bob"}';

/** A tool call as the server writes it, whole or as a streamed piece. */
function stoppedCall(string $arguments = STOPPED_CALLS_WHOLE, int $at = 0): array
{
    return ['index' => $at, 'id' => "call0000{$at}", 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]];
}

/** One streamed chunk, or a whole reply when `$as` is `message`. */
function stoppedCallsReply(string $provider, array $message, ?string $finish, string $as = 'delta'): array
{
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];

    return $provider === 'qwen'
        ? ['request_id' => 'r', 'output' => ['choices' => [['message' => $message, 'finish_reason' => $finish ?? 'null']]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
        : ['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, $as => $message, 'finish_reason' => $finish]], ...($as === 'message' ? ['usage' => $usage] : [])];
}

/**
 * Sends one message. The first answer is `$chunks`, every later one is DONE.
 *
 * @param  list<array{0: array<string, mixed>, 1: ?string}>  $chunks  what each chunk or the whole reply holds, and its finish reason
 * @param  'stream'|'text'|'structured'  $way
 * @param  TextResponse|StructuredResponse|null  $response  the response of a whole reply
 * @param  list<object>  $messages  sent instead of the prompt
 * @return array<string, mixed>
 */
function stoppedCallsSend(string $provider, array $chunks, bool $approval = false, string $way = 'stream', int $maxSteps = 3, TextResponse|StructuredResponse|null &$response = null, array $messages = []): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');

    $requests = 0;
    Http::fake(function () use (&$requests, $provider, $chunks, $way) {
        $sent = $requests++ === 0 ? $chunks : match ($way) {
            'stream' => [[['role' => 'assistant', 'content' => 'DONE'], null], [[], 'stop']],
            'text' => [[['role' => 'assistant', 'content' => 'DONE'], 'stop']],
            'structured' => [[['role' => 'assistant', 'content' => '{"answer":"DONE"}'], 'stop']],
        };

        return $way === 'stream'
            ? Http::response(implode('', array_map(fn (array $chunk): string => 'data: '.json_encode(stoppedCallsReply($provider, ...$chunk))."\n\n", $sent)), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response(stoppedCallsReply($provider, $sent[0][0], $sent[0][1], 'message'));
    });

    $ran = $seen = [];
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to = '') use (&$ran): string {
        $ran[] = $to;

        return 'PAID';
    });
    $finish = $thrown = null;
    $shown = [];

    try {
        $pending = $way === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema('reply', 'r', [new StringSchema('answer', 'a')], ['answer']))
            : Prism::text();
        $pending->using($provider, 'm')->withTools([$approval ? $tool->requiresApproval() : $tool])->withMaxSteps($maxSteps);
        $messages === [] ? $pending->withPrompt('GO') : $pending->withMessages($messages);

        if ($way === 'stream') {
            foreach ($pending->asStream() as $event) {
                $seen[] = match (true) {
                    $event instanceof TextDeltaEvent => $event->delta,
                    $event instanceof TextCompleteEvent => 'text complete',
                    $event instanceof ToolCallEvent => 'call '.$event->toolCall->id,
                    $event instanceof ToolApprovalRequestEvent => 'question '.$event->toolCall->id,
                    $event instanceof ToolResultEvent => ($event->success ? 'result ' : 'failed ').$event->toolResult->toolCallId,
                    $event instanceof ErrorEvent => 'error',
                    default => null,
                };
                $finish = $event instanceof StreamEndEvent ? $event->finishReason->name : $finish;
            }
        } else {
            $response = $way === 'structured' ? $pending->asStructured() : $pending->asText();
            $finish = $response->finishReason->name;
            $shown = array_map(fn (ToolCall $call): string => $call->id, $response->toolCalls);

            foreach ($response instanceof TextResponse ? $response->messages : $response->steps->last()->messages as $message) {
                foreach ($message instanceof AssistantMessage ? $message->toolApprovalRequests : [] as $question) {
                    $seen[] = "question {$question->toolCallId}";
                }
            }
        }
    } catch (Throwable $exception) {
        $thrown = class_basename($exception);
    }

    return ['ran' => $ran, 'seen' => array_values(array_filter($seen, fn (?string $line): bool => $line !== null && $line !== '')), 'shown' => $shown, 'finish' => $finish, 'requests' => $requests, 'thrown' => $thrown];
}

/** The first line of a failure is what was seen. */
function stoppedCallsExpect(array $sent, array $expected): void
{
    expect($sent)->toBe($expected, (string) json_encode($sent));
}

/** What a stream shows once its first answer was handled and the second one came. */
function stoppedCallsWentOn(array $ran, array $seen): array
{
    return ['ran' => $ran, 'seen' => [...$seen, 'DONE', 'text complete'], 'shown' => [], 'finish' => 'Stop', 'requests' => 2, 'thrown' => null];
}

$places = [
    'the finish in a chunk of its own' => [[[['tool_calls' => [stoppedCall()]], null], [[], 'stop']]],
    'the call and the finish in one chunk' => [[[['content' => null, 'tool_calls' => [stoppedCall()]], 'stop']]],
];

it('runs the call of a streamed reply that ends with stop', function (string $provider, array $chunks): void {
    stoppedCallsExpect(stoppedCallsSend($provider, $chunks), stoppedCallsWentOn(['Bob'], ['call call00000', 'result call00000']));
})->with([...STOPPED_CALLS_PROVIDERS, 'azure', 'qwen'])->with($places);

it('asks about the call of a streamed reply that ends with stop, and does not run it', function (string $provider, array $chunks): void {
    stoppedCallsExpect(stoppedCallsSend($provider, $chunks, approval: true), ['ran' => [], 'seen' => ['call call00000', 'question call00000'], 'shown' => [], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]);
})->with(STOPPED_CALLS_PROVIDERS)->with($places);

it('runs both calls of a streamed reply that ends with stop, each once', function (string $provider): void {
    stoppedCallsExpect(
        stoppedCallsSend($provider, [[['tool_calls' => [stoppedCall()]], null], [['tool_calls' => [stoppedCall('{"to":"Ann"}', 1)]], null], [[], 'stop']]),
        stoppedCallsWentOn(['Bob', 'Ann'], ['call call00000', 'call call00001', 'result call00000', 'result call00001']),
    );
})->with(STOPPED_CALLS_PROVIDERS);

it('does not run a call whose arguments are cut off, and says so', function (string $provider, string $finish, bool $approval): void {
    stoppedCallsExpect(
        stoppedCallsSend($provider, [[['tool_calls' => [stoppedCall('{"to":"Bo')]], null], [[], $finish]], $approval),
        stoppedCallsWentOn([], ['call call00000', 'failed call00000']),
    );
})->with(STOPPED_CALLS_PROVIDERS)->with(['stop', 'tool_calls'])->with(['runs by itself' => [false], 'needs approval' => [true]]);

it('gives the text of the last chunk before its call', function (string $provider): void {
    stoppedCallsExpect(
        stoppedCallsSend($provider, [[['content' => 'One '], null], [['content' => 'moment', 'tool_calls' => [stoppedCall()]], 'stop']]),
        stoppedCallsWentOn(['Bob'], ['One ', 'moment', 'text complete', 'call call00000', 'result call00000']),
    );
})->with(STOPPED_CALLS_PROVIDERS);

it('runs a call that comes with reasoning in the last chunk', function (): void {
    stoppedCallsExpect(
        stoppedCallsSend('requesty', [[['reasoning' => 'Hm', 'tool_calls' => [stoppedCall()]], 'stop']]),
        stoppedCallsWentOn(['Bob'], ['call call00000', 'result call00000']),
    );
});

it('ends as before when a reply that ends with stop holds no call', function (string $provider): void {
    stoppedCallsExpect(
        stoppedCallsSend($provider, [[['content' => 'Hello', 'tool_calls' => []], null], [['content' => ''], 'stop']]),
        ['ran' => [], 'seen' => ['Hello', 'text complete'], 'shown' => [], 'finish' => 'Stop', 'requests' => 1, 'thrown' => null],
    );
})->with(STOPPED_CALLS_PROVIDERS);

it('leaves the call of a streamed reply that ended in another way', function (string $provider, ?string $finish, bool $approval): void {
    $sent = stoppedCallsSend($provider, [[['content' => 'Hello'], null], [['tool_calls' => [stoppedCall()]], null], ...($finish === null ? [] : [[[], $finish]])], $approval);
    unset($sent['finish']);

    stoppedCallsExpect($sent, ['ran' => [], 'seen' => ['Hello', ...($finish === null && in_array($provider, ['openai', 'requesty'], true) ? [] : ['text complete'])], 'shown' => [], 'requests' => 1, 'thrown' => null]);
})->with(STOPPED_CALLS_PROVIDERS)->with(['length', 'content_filter', 'another', 'none' => [null]])->with(['runs by itself' => [false], 'needs approval' => [true]]);

/** A whole reply with these calls. Its text is a document, so that it fits a structured request too. */
function stoppedCallsWhole(array $calls, string $finish, ?string $text = '{"answer":"FIRST"}'): array
{
    return [[['role' => 'assistant', 'content' => $text, 'tool_calls' => $calls], $finish]];
}

/** What each step holds: its finish reason, its calls and the ids its results answer. */
function stoppedCallsSteps(TextResponse|StructuredResponse $response): array
{
    return $response->steps->map(fn (object $step): array => [
        $step->finishReason->name,
        array_map(fn (ToolCall $call): string => $call->id, $step->toolCalls),
        array_map(fn (ToolResult $result): string => $result->toolCallId, $step->toolResults),
    ])->all();
}

dataset('whole replies that can hold calls', [
    ...array_map(fn (string $provider): array => [$provider, 'text'], [...STOPPED_CALLS_PROVIDERS, 'azure', 'qwen']),
    ['openrouter', 'structured'],
    ['requesty', 'structured'],
]);

// `tool_calls` stands beside `stop` with the same expectation: there is one way, not two.
dataset('ends of a whole reply with calls', ['stop', 'tool_calls']);

it('runs the call of a whole reply that ends with stop and goes on', function (string $provider, string $way, string $finish): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], $finish), way: $way, response: $response);

    stoppedCallsExpect($sent, ['ran' => ['Bob'], 'seen' => [], 'shown' => $way === 'structured' ? ['call00000'] : [], 'finish' => 'Stop', 'requests' => 2, 'thrown' => null]);
    expect(stoppedCallsSteps($response))->toBe([['ToolCalls', ['call00000'], ['call00000']], ['Stop', [], []]])
        ->and($response->text)->toContain('DONE');
})->with('whole replies that can hold calls')->with('ends of a whole reply with calls');

it('shows the call beside its result when one step is allowed', function (string $provider, string $way, string $finish): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], $finish), way: $way, maxSteps: 1, response: $response);

    stoppedCallsExpect($sent, ['ran' => ['Bob'], 'seen' => [], 'shown' => ['call00000'], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]);
    expect(array_map(fn (ToolResult $result): array => [$result->toolCallId, $result->result], $response->toolResults))->toBe([['call00000', 'PAID']])
        ->and(stoppedCallsSteps($response))->toBe([['ToolCalls', ['call00000'], ['call00000']]]);
})->with('whole replies that can hold calls')->with('ends of a whole reply with calls');

it('asks about the call of a whole reply that ends with stop, and does not run it', function (string $provider, string $way, string $finish, int $maxSteps): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], $finish), true, $way, $maxSteps, $response);

    stoppedCallsExpect($sent, ['ran' => [], 'seen' => ['question call00000'], 'shown' => ['call00000'], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]);
    expect(stoppedCallsSteps($response))->toBe([['ToolCalls', ['call00000'], []]]);
})->with('whole replies that can hold calls')->with('ends of a whole reply with calls')->with(['one step' => [1], 'three steps' => [3]]);

it('runs the call of a whole reply that ends with stop once after a yes, and not after a no', function (string $provider, bool $yes): void {
    stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], 'stop'), true, 'text', response: $asked);
    expect($asked->messages->last()->toolApprovalRequests)->toHaveCount(1);
    $answer = new ToolApprovalResponse($asked->messages->last()->toolApprovalRequests[0]->approvalId, $yes);
    $sent = stoppedCallsSend($provider, [[['role' => 'assistant', 'content' => 'DONE'], 'stop']], true, 'text', messages: [...$asked->messages, new ToolResultMessage([], [$answer])]);

    expect($sent['ran'])->toBe($yes ? ['Bob'] : [])
        ->and([$sent['finish'], $sent['requests'], $sent['thrown']])->toBe(['Stop', 1, null]);
})->with([...STOPPED_CALLS_PROVIDERS, 'azure', 'qwen'])->with(['yes' => [true], 'no' => [false]]);

it('runs both calls of a whole reply that ends with stop, each once', function (string $provider, string $way, string $finish): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall(), stoppedCall('{"to":"Ann"}', 1)], $finish), way: $way, response: $response);

    expect([$sent['ran'], $sent['requests'], $sent['thrown']])->toBe([['Bob', 'Ann'], 2, null])
        ->and(stoppedCallsSteps($response)[0])->toBe(['ToolCalls', ['call00000', 'call00001'], ['call00000', 'call00001']]);
})->with('whole replies that can hold calls')->with('ends of a whole reply with calls');

it('does not run the cut-off call of a whole reply, asks nobody and says so', function (string $provider, string $way, string $finish, bool $approval): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall('{"to":"Bo')], $finish), $approval, $way, response: $response);

    expect([$sent['ran'], $sent['seen'], $sent['requests'], $sent['thrown']])->toBe([[], [], 2, null])
        ->and(stoppedCallsSteps($response)[0])->toBe(['ToolCalls', ['call00000'], ['call00000']]);
})->with('whole replies that can hold calls')->with('ends of a whole reply with calls')->with(['runs by itself' => [false], 'needs approval' => [true]]);

it('ends as before when a whole reply that ends with stop holds no call', function (string $provider, string $way, array $calls): void {
    $sent = stoppedCallsSend($provider, [[['role' => 'assistant', 'content' => '{"answer":"FIRST"}', ...$calls], 'stop']], way: $way, response: $response);

    stoppedCallsExpect($sent, ['ran' => [], 'seen' => [], 'shown' => [], 'finish' => 'Stop', 'requests' => 1, 'thrown' => null]);
    expect(stoppedCallsSteps($response))->toBe([['Stop', [], []]])
        ->and($response->text)->toBe('{"answer":"FIRST"}');
})->with('whole replies that can hold calls')->with(['no list' => [[]], 'an empty list' => [['tool_calls' => []]]]);

it('leaves the call of a whole reply that ended in another way', function (string $provider, string $way, string $finish, bool $approval): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], $finish), $approval, $way);

    expect([$sent['ran'], $sent['seen'], $sent['requests'], $sent['finish'] === 'ToolCalls'])->toBe([[], [], 1, false]);
})->with('whole replies that can hold calls')->with(['length', 'content_filter', 'another'])->with(['runs by itself' => [false], 'needs approval' => [true]]);

// OpenRouter and Requesty take tools and a schema in one request, so one reply can hold a document and a call.
it('keeps the document of a reply that ends with stop and holds a call too, when no step follows', function (string $provider, string $text): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], 'stop', $text), way: 'structured', maxSteps: 1, response: $response);

    stoppedCallsExpect($sent, ['ran' => ['Bob'], 'seen' => [], 'shown' => ['call00000'], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]);
    expect([$response->structured, $response->steps->last()->structured, $response->text])->toBe([['answer' => 'FIRST'], ['answer' => 'FIRST'], $text])
        ->and(stoppedCallsSteps($response))->toBe([['ToolCalls', ['call00000'], ['call00000']]]);
})->with(['openrouter', 'requesty'])->with(['a document' => ['{"answer":"FIRST"}'], 'a document in a code block' => ["```json\n{\"answer\":\"FIRST\"}\n```"]]);

it('gives no document and no error when the text beside the call is none', function (string $provider, ?string $text): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], 'stop', $text), way: 'structured', maxSteps: 1, response: $response);

    stoppedCallsExpect($sent, ['ran' => ['Bob'], 'seen' => [], 'shown' => ['call00000'], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]);
    expect([$response->structured, count($response->toolResults)])->toBe([[], 1]);
})->with(['openrouter', 'requesty'])->with(['words' => ['One moment'], 'an empty text' => [''], 'no text' => [null], 'the word null' => ['null'], 'a number' => ['5'], 'a string' => ['"x"'], 'half a document' => ['{"answer":']]);

it('gives the document of the step that follows', function (string $provider, string $finish): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], $finish), way: 'structured', maxSteps: 2, response: $response);

    stoppedCallsExpect($sent, ['ran' => ['Bob'], 'seen' => [], 'shown' => ['call00000'], 'finish' => 'Stop', 'requests' => 2, 'thrown' => null]);
    expect([$response->structured, $response->steps[0]->structured])->toBe([['answer' => 'DONE'], []]);
})->with(['openrouter', 'requesty'])->with('ends of a whole reply with calls');

it('keeps the document beside a call that waits for a person', function (string $provider, int $maxSteps): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], 'stop'), true, 'structured', $maxSteps, $response);

    stoppedCallsExpect($sent, ['ran' => [], 'seen' => ['question call00000'], 'shown' => ['call00000'], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]);
    expect($response->structured)->toBe(['answer' => 'FIRST'])
        ->and($response->steps->last()->toolApprovalRequests)->toHaveCount(1);
})->with(['openrouter', 'requesty'])->with(['one step' => [1], 'three steps' => [3]]);

it('gives no document for a reply that ends with tool_calls', function (string $provider, bool $approval): void {
    $sent = stoppedCallsSend($provider, stoppedCallsWhole([stoppedCall()], 'tool_calls'), $approval, 'structured', 1, $response);

    expect([$sent['ran'], $sent['finish'], $sent['thrown'], $response->structured])->toBe([$approval ? [] : ['Bob'], 'ToolCalls', null, []]);
})->with(['openrouter', 'requesty'])->with(['runs by itself' => [false], 'needs approval' => [true]]);

// Mistral takes tools and a schema in separate requests: tools first, the schema once the calls are done.
it('acts on the call of a structured Mistral reply that ends with stop', function (string $arguments, bool $approval, array $expected): void {
    stoppedCallsExpect(stoppedCallsSend('mistral', [[['role' => 'assistant', 'content' => 'One moment', 'tool_calls' => [stoppedCall($arguments)]], 'stop']], $approval, 'structured'), $expected);
})->with([
    'runs by itself' => [STOPPED_CALLS_WHOLE, false, ['ran' => ['Bob'], 'seen' => [], 'shown' => ['call00000'], 'finish' => 'Stop', 'requests' => 3, 'thrown' => null]],
    'needs approval' => [STOPPED_CALLS_WHOLE, true, ['ran' => [], 'seen' => ['question call00000'], 'shown' => ['call00000'], 'finish' => 'ToolCalls', 'requests' => 1, 'thrown' => null]],
    'cut off' => ['{"to":"Bo', false, ['ran' => [], 'seen' => [], 'shown' => ['call00000'], 'finish' => 'Stop', 'requests' => 3, 'thrown' => null]],
]);

it('asks Mistral for the structured answer when a reply holds no call or was cut off', function (array $message, string $finish): void {
    stoppedCallsExpect(
        stoppedCallsSend('mistral', [[['role' => 'assistant', 'content' => 'Hello', ...$message], $finish]], way: 'structured'),
        ['ran' => [], 'seen' => [], 'shown' => [], 'finish' => 'Stop', 'requests' => 2, 'thrown' => null],
    );
})->with([
    'stop without a call' => [[], 'stop'],
    'stop with an empty list' => [['tool_calls' => []], 'stop'],
    'stop with null' => [['tool_calls' => null], 'stop'],
    'length with a call' => [['tool_calls' => [stoppedCall()]], 'length'],
]);
