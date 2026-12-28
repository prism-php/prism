<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// How a stream ends, provider by provider, as docs/core-concepts/streaming-output.md says.
// `openai` is the Responses API; `openai chat` is Chat Completions.

/** The providers whose stream is made of Chat Completions chunks. */
const STREAM_ENDS_CHUNKS = ['azure', 'deepseek', 'groq', 'mistral', 'openai chat', 'openrouter', 'perplexity', 'requesty', 'xai', 'z'];

/** The providers that report an error in the stream and still end it, with the type the app sees. */
const STREAM_ENDS_ERRORS = [
    'anthropic' => 'server_error', 'azure' => 'server_error', 'deepseek' => 'server_error', 'gemini' => 'UNAVAILABLE', 'groq' => 'server_error',
    'mistral' => 'server_error', 'ollama' => 'stream_error', 'openai chat' => 'server_error', 'openrouter' => 'server_error', 'perplexity' => 'server_error',
    'qwen' => 'InternalError', 'requesty' => 'server_error', 'vertex' => 'UNAVAILABLE', 'xai' => 'server_error', 'z' => 'server_error',
];

/** One part of a streamed reply: `text`, `call`, `error`, `rate limit`, `429`, or `finish after a call` or `after a text`. */
function streamEndsPart(string $provider, string $part): string
{
    $sse = fn (array $data): string => (isset($data['type']) ? "event: {$data['type']}\n" : '').'data: '.json_encode($data)."\n\n";

    if (in_array($provider, STREAM_ENDS_CHUNKS, true)) {
        $chunk = fn (array $delta, ?string $finish = null): string => $sse(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]]]);

        return match ($part) {
            'text' => $chunk(['content' => 'Hello']),
            'call' => $chunk(['tool_calls' => [['index' => 0, 'id' => 'call0000a', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '{"q":"a"}']]]]),
            'error' => $sse(['error' => ['type' => 'server_error', 'code' => 'server_error', 'message' => 'Down']]),
            'rate limit' => $sse($provider === 'openrouter'
                ? ['id' => 'c', 'model' => 'm', 'error' => ['code' => 429, 'message' => 'Rate limit exceeded', 'metadata' => ['error_type' => 'rate_limit_exceeded']], 'choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'error']]]
                : ['error' => ['type' => 'rate_limit_exceeded', 'message' => 'Slow down']]),
            'finish after a call' => $chunk([], 'tool_calls'),
            'finish after a text' => $chunk([], 'stop'),
        };
    }

    if (in_array($provider, ['gemini', 'vertex'], true)) {
        $chunk = fn (array $part, ?string $finish = null): string => $sse(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], ...($finish === null ? [] : ['finishReason' => $finish])]]]);

        return match ($part) {
            'text' => $chunk(['text' => 'Hello']),
            'call' => $chunk(['functionCall' => ['name' => 'f', 'args' => ['q' => 'a']]]),
            'error' => $sse(['error' => ['code' => 503, 'message' => 'Down', 'status' => 'UNAVAILABLE']]),
            'rate limit' => $sse(['error' => ['status' => 'rate_limit_exceeded', 'message' => 'Slow down']]),
            '429' => $sse(['error' => ['code' => 429, 'message' => 'Slow down', 'status' => 'RESOURCE_EXHAUSTED']]),
            'finish after a call', 'finish after a text' => $chunk(['text' => ''], 'STOP'),
        };
    }

    if ($provider === 'qwen') {
        $chunk = fn (array $message, string $finish = 'null'): string => $sse(['output' => ['choices' => [['message' => $message, 'finish_reason' => $finish]]], 'request_id' => 'r']);

        return match ($part) {
            'text' => $chunk(['content' => 'Hello']),
            'call' => $chunk(['tool_calls' => [['index' => 0, 'id' => 'call0000a', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '{"q":"a"}']]]]),
            'error' => $sse(['code' => 'InternalError', 'message' => 'Down', 'request_id' => 'r']),
            'rate limit' => $sse(['code' => 'rate_limit_exceeded', 'message' => 'Slow down', 'request_id' => 'r']),
            'finish after a call' => $chunk(['content' => ''], 'tool_calls'),
            'finish after a text' => $chunk(['content' => ''], 'stop'),
        };
    }

    if ($provider === 'ollama') {
        $line = fn (array $message, bool $done = false): string => json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', ...$message], 'done' => $done, ...($done ? ['done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1] : [])])."\n";

        return match ($part) {
            'text' => $line(['content' => 'Hello']),
            'call' => $line(['tool_calls' => [['function' => ['name' => 'f', 'arguments' => ['q' => 'a']]]]]),
            'error' => json_encode(['error' => 'Down'])."\n",
            'rate limit' => json_encode(['error' => 'rate_limit_exceeded'])."\n",
            'finish after a call', 'finish after a text' => $line([], true),
        };
    }

    if ($provider === 'anthropic') {
        $block = fn (int $index, array $start, array $delta): string => $sse(['type' => 'content_block_start', 'index' => $index, 'content_block' => $start])
            .$sse(['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta]).$sse(['type' => 'content_block_stop', 'index' => $index]);
        $finish = fn (string $reason): string => $sse(['type' => 'message_delta', 'delta' => ['stop_reason' => $reason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]]).$sse(['type' => 'message_stop']);

        return match ($part) {
            'text' => $sse(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]])
                .$block(0, ['type' => 'text', 'text' => ''], ['type' => 'text_delta', 'text' => 'Hello']),
            'call' => $block(1, ['type' => 'tool_use', 'id' => 'call0000a', 'name' => 'f', 'input' => (object) []], ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']),
            'error' => $sse(['type' => 'error', 'error' => ['type' => 'server_error', 'message' => 'Down']]),
            'rate limit' => $sse(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Slow down']]),
            'finish after a call' => $finish('tool_use'),
            'finish after a text' => $finish('end_turn'),
        };
    }

    if ($provider === 'openai') {
        $response = fn (string $status, array $output, array $more = []): array => ['id' => 'resp_1', 'object' => 'response', 'model' => 'm', 'status' => $status, 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2], ...$more];
        $text = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Hello', 'annotations' => []]]];
        $call = ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call0000a', 'name' => 'f', 'arguments' => '{"q":"a"}'];

        return match ($part) {
            'text' => $sse(['type' => 'response.created', 'response' => $response('in_progress', [])])
                .$sse(['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$text, 'status' => 'in_progress', 'content' => []]])
                .$sse(['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'item_id' => 'msg_1', 'delta' => 'Hello'])
                .$sse(['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $text]),
            'call' => $sse(['type' => 'response.output_item.added', 'output_index' => 1, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']])
                .$sse(['type' => 'response.function_call_arguments.done', 'output_index' => 1, 'item_id' => 'fc_1', 'arguments' => $call['arguments']])
                .$sse(['type' => 'response.output_item.done', 'output_index' => 1, 'item' => $call]),
            'failed' => $sse(['type' => 'response.failed', 'response' => $response('failed', [], ['error' => ['code' => 'server_error', 'message' => 'Down']])]),
            'error' => $sse(['type' => 'error', 'error' => ['code' => 'server_error', 'message' => 'Down']]),
            'rate limit' => $sse(['type' => 'error', 'error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down']]),
            'finish after a call' => $sse(['type' => 'response.completed', 'response' => $response('completed', [$text, $call])]),
            'finish after a text' => $sse(['type' => 'response.completed', 'response' => $response('completed', [$text])]),
        };
    }

    return match ($part) {
        'text' => "event: output\ndata: Hello\n\n",
        'error' => "event: error\ndata: {\"detail\":\"Down\"}\n\n",
        'finish after a text' => "event: done\ndata: {\"status\":\"succeeded\"}\n\n",
    };
}

/**
 * Asks once, with these parts as the reply; a further reply is a text.
 *
 * @param  list<string>  $parts
 * @return array{ran: int, asked: int, sent: int, errors: list<string>, last: string, step: ?string, end: ?string, thrown: ?string}
 */
function streamEndsPlay(string $provider, array $parts, ?bool $approval = null): array
{
    $name = $provider === 'openai chat' ? 'openai' : $provider;
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    $body = fn (array $parts): string => implode('', array_map(fn (string $part): string => streamEndsPart($provider, $part), $parts));
    $sent = $ran = 0;
    // Fakes add up, so each reply starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$sent, $body, $parts) {
        // Replicate is asked for a prediction first, and that names the stream.
        if (str_ends_with((string) $request->url(), '/predictions')) {
            return Http::response(['id' => 'p', 'status' => 'starting', 'urls' => ['stream' => 'https://streaming.api.replicate.com/v1/streams/p']]);
        }

        return Http::response($body(++$sent === 1 ? $parts : ['text', 'finish after a text']), 200, ['Content-Type' => 'text/event-stream']);
    });
    // Perplexity takes only the id of a model with its maker.
    $pending = Prism::text()->using($name, $name === 'perplexity' ? 'perplexity/sonar' : 'm')->withMaxSteps(3)->withMessages([new UserMessage('go')]);

    if ($approval !== null) {
        $tool = Tool::as('f')->for('d')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
            $ran++;

            return 'ok';
        });
        $pending->withTools([$approval ? $tool->requiresApproval() : $tool]);
    }

    $events = [];
    $thrown = null;

    try {
        foreach ($pending->asStream() as $event) {
            $events[] = $event;
        }
    } catch (Throwable $exception) {
        $thrown = class_basename($exception);
    }

    $of = fn (string $class): array => array_values(array_filter($events, fn (object $event): bool => $event instanceof $class));
    $steps = $of(StepFinishEvent::class);
    $ends = $of(StreamEndEvent::class);

    return [
        'ran' => $ran,
        'asked' => count($of(ToolApprovalRequestEvent::class)),
        'sent' => $sent,
        'errors' => array_map(fn (ErrorEvent $event): string => $event->errorType.($event->recoverable ? ', recoverable' : ''), $of(ErrorEvent::class)),
        // The last two events.
        'last' => implode(', ', array_map(class_basename(...), array_slice($events, -2))),
        'step' => $steps === [] ? null : end($steps)->finishReason?->name,
        'end' => count($ends) === 1 ? $ends[0]->finishReason->name : count($ends).' ends',
        'thrown' => $thrown,
    ];
}

/**
 * The first line of a failure is what was seen.
 *
 * @param  array<string, mixed>  $expected  only the values the row is about
 */
function streamEndsExpect(array $seen, array $expected): void
{
    expect(array_intersect_key($seen, $expected))->toBe($expected, (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
}

/** @return array<string, mixed> what an app sees of a reply that ended with an error; Azure sends no step_finish */
function streamEndsFailed(string $provider, string $type): array
{
    return ['ran' => 0, 'asked' => 0, 'sent' => 1, 'errors' => [$type], 'last' => $provider === 'azure' ? 'TextCompleteEvent, StreamEndEvent' : 'StepFinishEvent, StreamEndEvent', 'step' => $provider === 'azure' ? null : 'Error', 'end' => 'Error', 'thrown' => null];
}

$approvals = ['runs by itself' => [false], 'needs approval' => [true]];

it('ends a stream with one stream_end, after the step_finish of the last step', function (string $provider): void {
    streamEndsExpect(streamEndsPlay($provider, ['text', 'finish after a text']), ['errors' => [], 'last' => 'StepFinishEvent, StreamEndEvent', 'end' => 'Stop', 'thrown' => null]);
})->with([...array_diff(array_keys(STREAM_ENDS_ERRORS), ['azure']), 'openai']);

it('ends a stream with one stream_end and no step_finish', function (string $provider): void {
    streamEndsExpect(streamEndsPlay($provider, ['text', 'finish after a text']), ['errors' => [], 'last' => 'TextCompleteEvent, StreamEndEvent', 'step' => null, 'end' => 'Stop', 'thrown' => null]);
})->with(['azure', 'replicate']);

it('ends a reply with Error once the provider reported one, and runs no tool of it', function (string $provider, bool $goesOn, bool $approval): void {
    streamEndsExpect(
        streamEndsPlay($provider, ['text', 'call', 'error', ...($goesOn ? ['finish after a call'] : [])], $approval),
        streamEndsFailed($provider, STREAM_ENDS_ERRORS[$provider]),
    );
    // The same reply without the error.
    streamEndsExpect(streamEndsPlay($provider, ['text', 'call', 'finish after a call'], $approval), $approval
        ? ['ran' => 0, 'asked' => 1, 'sent' => 1, 'errors' => []]
        : ['ran' => 1, 'asked' => 0, 'sent' => 2, 'errors' => []]);
})->with(array_values(array_diff(array_keys(STREAM_ENDS_ERRORS), ['perplexity'])))->with(['the stream ends' => [false], 'the server goes on' => [true]])->with($approvals);

it('ends a perplexity reply with Error once the server reported one', function (bool $goesOn): void {
    streamEndsExpect(streamEndsPlay('perplexity', ['text', 'error', ...($goesOn ? ['finish after a text'] : [])]), streamEndsFailed('perplexity', 'server_error'));
})->with(['the stream ends' => [false], 'the server goes on' => [true]]);

it('ends a failed openai response with Error, and runs no tool of it', function (bool $approval): void {
    streamEndsExpect(streamEndsPlay('openai', ['text', 'call', 'failed'], $approval), streamEndsFailed('openai', 'server_error'));
    streamEndsExpect(streamEndsPlay('openai', ['text', 'call', 'finish after a call'], $approval), $approval
        ? ['ran' => 0, 'asked' => 1, 'sent' => 1, 'errors' => []]
        : ['ran' => 1, 'asked' => 0, 'sent' => 2, 'errors' => []]);
})->with($approvals);

// Chat Completions hands the calls over at the finish reason and reads nothing after it.
it('has handed the calls of an openai chat reply over when an error follows its finish reason', function (bool $approval): void {
    streamEndsExpect(streamEndsPlay('openai chat', ['text', 'call', 'finish after a call', 'error'], $approval), $approval
        ? ['ran' => 0, 'asked' => 1, 'sent' => 1, 'errors' => [], 'thrown' => null]
        : ['ran' => 1, 'asked' => 0, 'sent' => 2, 'errors' => [], 'thrown' => null]);
})->with($approvals);

it('reports a stream that ends without a finish as incomplete_stream', function (string $provider, array $parts, bool $approval): void {
    streamEndsExpect(streamEndsPlay($provider, $parts, $approval), streamEndsFailed($provider, 'incomplete_stream'));
})->with(['anthropic', 'azure', 'qwen', 'vertex'])->with(['after a text' => [['text']], 'after a whole call' => [['text', 'call']]])->with($approvals);

it('throws for a rate limit in the middle of the stream', function (string $provider, string $part): void {
    streamEndsExpect(streamEndsPlay($provider, ['text', $part]), ['errors' => [], 'end' => '0 ends', 'thrown' => 'PrismRateLimitedException']);
})->with([
    ...array_map(fn (string $provider): array => [$provider, 'rate limit'], ['azure', 'deepseek', 'gemini', 'groq', 'mistral', 'openai', 'openai chat', 'perplexity', 'qwen', 'requesty', 'vertex', 'xai', 'z']),
    ['gemini', '429'],
    ['vertex', '429'],
]);

it('sends an error event for a rate limit in the middle of the stream', function (string $provider, string $type): void {
    streamEndsExpect(streamEndsPlay($provider, ['text', 'rate limit']), streamEndsFailed($provider, $type));
})->with([['anthropic', 'rate_limit_error'], ['ollama', 'stream_error'], ['openrouter', '429']]);

it('throws for another error event in the middle of the stream', function (string $provider): void {
    streamEndsExpect(streamEndsPlay($provider, ['text', 'error']), ['errors' => [], 'end' => '0 ends', 'thrown' => 'PrismException']);
})->with(['openai', 'replicate']);
