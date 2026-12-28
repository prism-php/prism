<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/*
 * Prism's own tool loop stores each step's provider content and replays it on
 * the next step; a stored conversation is replayed again later. Whatever the
 * model wrote for a number (a whole-number float, an exponent, a negative
 * zero), the turn Prism stored itself must go out again. The provider bodies
 * are written as text so that the number reaches Prism as the model wrote it.
 */

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_key', 'fake-key');
});

/**
 * The two provider replies of one tool loop, as raw bodies: a call to `probe`
 * whose arguments are $arguments as written, then a text answer.
 *
 * @return array{0: string, 1: string}
 */
function storedRoundTripBodies(string $provider, string $arguments, bool $stream): array
{
    $usage = '{"input_tokens":1,"output_tokens":1}';
    $quoted = (string) json_encode($arguments);

    if ($provider === 'anthropic') {
        if (! $stream) {
            return [
                '{"id":"m1","type":"message","role":"assistant","model":"m","content":[{"type":"tool_use","id":"toolu_1","name":"probe","input":'.$arguments.'}],"stop_reason":"tool_use","usage":'.$usage.'}',
                '{"id":"m2","type":"message","role":"assistant","model":"m","content":[{"type":"text","text":"done"}],"stop_reason":"end_turn","usage":'.$usage.'}',
            ];
        }

        $event = fn (string $type, string $data): string => "event: {$type}\ndata: {$data}\n\n";

        return [
            $event('message_start', '{"type":"message_start","message":{"id":"m1","model":"m","role":"assistant","content":[],"usage":'.$usage.'}}')
                .$event('content_block_start', '{"type":"content_block_start","index":0,"content_block":{"type":"tool_use","id":"toolu_1","name":"probe","input":{}}}')
                .$event('content_block_delta', '{"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":'.$quoted.'}}')
                .$event('content_block_stop', '{"type":"content_block_stop","index":0}')
                .$event('message_delta', '{"type":"message_delta","delta":{"stop_reason":"tool_use"},"usage":{"output_tokens":1}}')
                .$event('message_stop', '{"type":"message_stop"}'),
            $event('message_start', '{"type":"message_start","message":{"id":"m2","model":"m","role":"assistant","content":[],"usage":'.$usage.'}}')
                .$event('content_block_start', '{"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}')
                .$event('content_block_delta', '{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"done"}}')
                .$event('content_block_stop', '{"type":"content_block_stop","index":0}')
                .$event('message_delta', '{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":1}}')
                .$event('message_stop', '{"type":"message_stop"}'),
        ];
    }

    $call = '{"id":"fc_1","type":"function_call","status":"completed","call_id":"call_1","name":"probe","arguments":'.$quoted.'}';
    $message = '{"id":"msg_1","type":"message","role":"assistant","status":"completed","content":[{"type":"output_text","text":"done","annotations":[]}]}';

    if (! $stream) {
        return [
            '{"id":"r1","status":"completed","model":"m","output":['.$call.'],"usage":'.$usage.'}',
            '{"id":"r2","status":"completed","model":"m","output":['.$message.'],"usage":'.$usage.'}',
        ];
    }

    $data = fn (string $json): string => "data: {$json}\n\n";
    $openCall = '{"id":"fc_1","type":"function_call","status":"in_progress","call_id":"call_1","name":"probe","arguments":""}';

    return [
        $data('{"type":"response.created","response":{"id":"r1","model":"m"}}')
            .$data('{"type":"response.output_item.added","output_index":0,"item":'.$openCall.'}')
            .$data('{"type":"response.function_call_arguments.delta","output_index":0,"item_id":"fc_1","delta":'.$quoted.'}')
            .$data('{"type":"response.function_call_arguments.done","output_index":0,"item_id":"fc_1","arguments":'.$quoted.'}')
            .$data('{"type":"response.output_item.done","output_index":0,"item":'.$call.'}')
            .$data('{"type":"response.completed","response":{"id":"r1","model":"m","status":"completed","output":['.$call.'],"usage":'.$usage.'}}'),
        $data('{"type":"response.created","response":{"id":"r2","model":"m"}}')
            .$data('{"type":"response.output_item.added","output_index":0,"item":{"id":"msg_1","type":"message","role":"assistant","status":"in_progress","content":[]}}')
            .$data('{"type":"response.output_text.delta","output_index":0,"item_id":"msg_1","content_index":0,"delta":"done"}')
            .$data('{"type":"response.output_item.done","output_index":0,"item":'.$message.'}')
            .$data('{"type":"response.completed","response":{"id":"r2","model":"m","status":"completed","output":['.$message.'],"usage":'.$usage.'}}'),
    ];
}

function storedRoundTripTool(): Tool
{
    return (new Tool)->as('probe')->for('probe')
        ->withNumberParameter('amount', 'amount', false)
        ->using(fn (mixed ...$arguments): string => 'ran');
}

dataset('numbers as models write them', [
    'a whole-number float' => '{"amount":10.0}',
    'zero as a float' => '{"amount":0.0}',
    'an exponent' => '{"amount":1e2}',
    'a negative zero' => '{"amount":-0.0}',
    'a fraction' => '{"amount":0.1}',
]);

it('replays its own tool turn on the next step, however the model wrote a number', function (string $provider, string $entry, string $arguments): void {
    $headers = $entry === 'stream' ? ['Content-Type' => 'text/event-stream'] : [];
    [$first, $second] = storedRoundTripBodies($provider, $arguments, $entry === 'stream');
    Http::fake(['*' => Http::sequence()->push($first, 200, $headers)->push($second, 200, $headers)])->preventStrayRequests();

    $request = Prism::text()->using($provider, 'claude-opus-5-5')->withPrompt('Pay.')->withTools([storedRoundTripTool()])->withMaxSteps(3);
    $error = null;

    try {
        $entry === 'stream' ? iterator_to_array($request->asStream(), false) : $request->asText();
    } catch (Throwable $e) {
        $error = $e::class.': '.$e->getMessage();
    }

    expect($error)->toBeNull();
    Http::assertSentCount(2);
})->with(['anthropic', 'openai'])->with(['text', 'stream'])->with('numbers as models write them');

it('re-sends the messages of a completed response, however the model wrote a number', function (string $provider, string $arguments): void {
    [$first, $second] = storedRoundTripBodies($provider, $arguments, false);
    Http::fake(['*' => Http::sequence()->push($first)->push($second)->push($second)])->preventStrayRequests();

    $response = Prism::text()->using($provider, 'claude-opus-5-5')->withPrompt('Pay.')->withTools([storedRoundTripTool()])->withMaxSteps(3)->asText();
    $error = null;

    try {
        Prism::text()->using($provider, 'claude-opus-5-5')
            ->withMessages([...$response->messages->all(), new UserMessage('Again.')])
            ->asText();
    } catch (Throwable $e) {
        $error = $e::class.': '.$e->getMessage();
    }

    expect($error)->toBeNull();
    Http::assertSentCount(3);
})->with(['anthropic', 'openai'])->with('numbers as models write them');

it('replays its own streamed Responses turn when the finished call item leaves out what the deltas carried', function (): void {
    [$first, $second] = storedRoundTripBodies('openai', '{"amount":10.0}', true);
    $bare = '{"id":"fc_1","type":"function_call","status":"completed","call_id":"call_1"}';
    $call = '{"id":"fc_1","type":"function_call","status":"completed","call_id":"call_1","name":"probe","arguments":'.json_encode('{"amount":10.0}').'}';
    $done = '"type":"response.output_item.done","output_index":0,"item":';
    expect($first)->toContain($done.$call);
    $first = str_replace($done.$call, $done.$bare, $first);

    $headers = ['Content-Type' => 'text/event-stream'];
    Http::fake(['*' => Http::sequence()->push($first, 200, $headers)->push($second, 200, $headers)])->preventStrayRequests();
    $error = null;

    try {
        iterator_to_array(Prism::text()->using('openai', 'gpt-6.1-sol')->withPrompt('Pay.')->withTools([storedRoundTripTool()])->withMaxSteps(3)->asStream(), false);
    } catch (Throwable $e) {
        $error = $e::class.': '.$e->getMessage();
    }

    expect($error)->toBeNull();
    Http::assertSentCount(2);
});

/**
 * A conversation stored as JSON through each message's toArray() and built
 * back from it, the way a host keeps one.
 *
 * @param  array<int, mixed>  $messages
 * @return array<int, mixed>
 */
function storedRoundTripRestore(array $messages): array
{
    $stored = json_decode((string) json_encode(array_map(fn (mixed $message): array => $message->toArray(), $messages)), true);

    return array_map(fn (array $message): mixed => match ($message['type']) {
        'user' => new UserMessage($message['content']),
        'assistant' => new AssistantMessage(
            $message['content'],
            array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments'], $call['result_id'], $call['reasoning_id'], $call['reasoning_summary']), $message['tool_calls']),
            $message['additional_content'],
        ),
        'tool_result' => new ToolResultMessage(array_map(
            fn (array $result): ToolResult => new ToolResult($result['tool_call_id'], $result['tool_name'], $result['args'], $result['result'], $result['tool_call_result_id']),
            $message['tool_results'],
        )),
    }, $stored);
}

it('re-sends a streamed conversation rebuilt from its events, however the model wrote a number', function (string $provider, string $arguments): void {
    [$first, $second] = storedRoundTripBodies($provider, $arguments, true);
    $headers = ['Content-Type' => 'text/event-stream'];
    Http::fake(['*' => Http::sequence()->push($first, 200, $headers)->push($second, 200, $headers)->push($second, 200, $headers)])->preventStrayRequests();

    $events = iterator_to_array(Prism::text()->using($provider, 'claude-opus-5-5')->withPrompt('Pay.')->withTools([storedRoundTripTool()])->withMaxSteps(3)->asStream(), false);
    $error = null;

    try {
        iterator_to_array(Prism::text()->using($provider, 'claude-opus-5-5')
            ->withMessages([new UserMessage('Pay.'), ...StreamedMessages::fromEvents($events)->all(), new UserMessage('Again.')])
            ->asStream(), false);
    } catch (Throwable $e) {
        $error = $e::class.': '.$e->getMessage();
    }

    expect($error)->toBeNull();
    Http::assertSentCount(3);
})->with(['anthropic', 'openai'])->with('numbers as models write them');

it('re-sends a conversation restored from JSON, however the model wrote a number', function (string $provider, string $entry, string $arguments): void {
    $stream = $entry === 'stream';
    $headers = $stream ? ['Content-Type' => 'text/event-stream'] : [];
    [$first, $second] = storedRoundTripBodies($provider, $arguments, $stream);
    Http::fake(['*' => Http::sequence()->push($first, 200, $headers)->push($second, 200, $headers)->push($second, 200, $headers)])->preventStrayRequests();

    $request = Prism::text()->using($provider, 'claude-opus-5-5')->withPrompt('Pay.')->withTools([storedRoundTripTool()])->withMaxSteps(3);
    $messages = $stream
        ? [new UserMessage('Pay.'), ...StreamedMessages::fromEvents(iterator_to_array($request->asStream(), false))->all()]
        : $request->asText()->messages->all();
    $error = null;

    try {
        $again = Prism::text()->using($provider, 'claude-opus-5-5')->withMessages([...storedRoundTripRestore($messages), new UserMessage('Again.')]);
        $stream ? iterator_to_array($again->asStream(), false) : $again->asText();
    } catch (Throwable $e) {
        $error = $e::class.': '.$e->getMessage();
    }

    expect($error)->toBeNull();
    Http::assertSentCount(3);
})->with(['anthropic', 'openai'])->with(['text', 'stream'])->with('numbers as models write them');
