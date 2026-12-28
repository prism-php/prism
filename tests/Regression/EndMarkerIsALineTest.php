<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Anthropic\Parsers\StreamEventParser;
use Prism\Prism\Streaming\Events\TextDeltaEvent;

/*
 * A stream ends with a line that holds the end marker and nothing else. The
 * same characters inside a reply are part of the reply.
 */

/** An `https` transport in this process. It opens no connection and refuses any other address. */
class EndMarkerTransport
{
    /** @var resource|null */
    public $context;

    public static string $reply = '';

    public static int $opened = 0;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Another address was asked for.');
        }

        self::$opened++;

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr(self::$reply, $this->position, $count);
        $this->position += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$reply);
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

/**
 * @param  list<string>  $arguments  the pieces of one call's arguments
 * @param  list<string>  $words  the pieces of the text before the call
 * @param  string  $end  the line behind the reply
 * @param  string  $data  how a line of the reply begins
 * @return array{failed: ?string, ran: list<string>, text: string}
 */
function endMarkerSend(string $provider, array $arguments, array $words = [], string $end = 'data: [DONE]', string $data = 'data: '): array
{
    [$name, $kind] = match ($provider) {
        'chat' => ['openai', ''],
        'responses' => ['openai', 'responses'],
        'azure v1' => ['azure', 'v1'],
        'anthropic with event lines' => ['anthropic', 'events'],
        default => [$provider, ''],
    };
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', $kind === 'responses' ? 'responses' : 'chat_completions');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 'fake');
    config()->set('prism.providers.azure.url', $kind === 'v1' ? 'https://offline.invalid/openai/v1' : 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');

    if ($kind === 'v1') {
        config()->set('prism.providers.azure.api_version', 'v1');
    }

    if ($name === 'anthropic') {
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ...array_map(fn (string $word): array => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $word]], $words),
            ['type' => 'content_block_stop', 'index' => 0],
            ...($arguments === [] ? [] : [['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => (object) []]]]),
            ...array_map(fn (string $piece): array => ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $piece]], $arguments),
            ...($arguments === [] ? [] : [['type' => 'content_block_stop', 'index' => 1]]),
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $arguments === [] ? 'end_turn' : 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ];
    } elseif ($kind === 'responses' || $name === 'perplexity') {
        $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => implode('', $words), 'annotations' => []]]];
        $call = ['id' => 'fc_1', 'type' => 'function_call', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => implode('', $arguments), 'status' => 'completed'];
        $output = [...($words === [] ? [] : [$message]), ...($arguments === [] ? [] : [$call])];
        $at = count($output) - 1;
        $events = [
            ['type' => 'response.created', 'response' => ['id' => 'r1', 'model' => 'm', 'status' => 'in_progress']],
            ...($words === [] ? [] : [
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$message, 'status' => 'in_progress', 'content' => []]],
                ...array_map(fn (string $word): array => ['type' => 'response.output_text.delta', 'output_index' => 0, 'item_id' => 'msg_1', 'content_index' => 0, 'delta' => $word], $words),
                ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
            ]),
            ...($arguments === [] ? [] : [
                ['type' => 'response.output_item.added', 'output_index' => $at, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']],
                ...array_map(fn (string $piece): array => ['type' => 'response.function_call_arguments.delta', 'output_index' => $at, 'item_id' => 'fc_1', 'delta' => $piece], $arguments),
                ['type' => 'response.function_call_arguments.done', 'output_index' => $at, 'item_id' => 'fc_1', 'arguments' => $call['arguments']],
                ['type' => 'response.output_item.done', 'output_index' => $at, 'item' => $call],
            ]),
            ['type' => 'response.completed', 'response' => ['id' => 'r1', 'model' => 'm', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]]],
        ];
    } elseif (in_array($name, ['gemini', 'vertex'], true)) {
        // The arguments of a call arrive whole here.
        $chunk = fn (array $part, ?string $finish = null): array => ['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], ...($finish === null ? [] : ['finishReason' => $finish])]], 'modelVersion' => 'm', 'responseId' => 'r1', 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];
        $events = [
            ...array_map(fn (string $word): array => $chunk(['text' => $word]), $words),
            $chunk($arguments === [] ? ['text' => ''] : ['functionCall' => ['name' => 'pay', 'args' => json_decode(implode('', $arguments), true)]], 'STOP'),
        ];
    } elseif ($name === 'qwen') {
        $chunk = fn (array $message, string $finish = 'null'): array => ['request_id' => 'r1', 'output' => ['choices' => [['message' => ['role' => 'assistant', 'content' => '', ...$message], 'finish_reason' => $finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
        $last = count($arguments) - 1;
        $events = [
            ...array_map(fn (string $word): array => $chunk(['content' => $word]), $words),
            ...array_map(fn (string $piece, int $i): array => $chunk(['tool_calls' => [['index' => 0, 'id' => $i === 0 ? 'call_1' : '', 'type' => 'function', 'function' => [...($i === 0 ? ['name' => 'pay'] : []), 'arguments' => $piece]]]], $i === $last ? 'tool_calls' : 'null'), $arguments, array_keys($arguments)),
            ...($arguments === [] ? [$chunk([], 'stop')] : []),
        ];
    } else {
        $chunk = fn (array $delta, ?string $finish = null): array => ['id' => 'c', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta === [] ? (object) [] : $delta, 'finish_reason' => $finish]]];
        $events = [
            ...array_map(fn (string $word): array => $chunk(['content' => $word]), $words),
            ...($arguments === [] ? [] : [$chunk(['tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '']]]])]),
            ...array_map(fn (string $piece): array => $chunk(['tool_calls' => [['index' => 0, 'function' => ['arguments' => $piece]]]]), $arguments),
            $chunk([], $arguments === [] ? 'stop' : 'tool_calls'),
        ];
    }

    $ran = [];
    Http::swap(new Factory);
    Http::preventStrayRequests();
    $body = implode('', array_map(fn (array $event): string => ($kind === 'events' ? "event: {$event['type']}\n" : '').$data.json_encode($event)."\n\n", $events)).$end."\n\n";
    Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = 'NOBODY') use (&$ran): string {
        $ran[] = $to;

        return 'PAID';
    });
    $failed = null;
    $text = '';

    if ($kind === 'v1') {
        EndMarkerTransport::$reply = $body;
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', EndMarkerTransport::class);
    }

    try {
        // Perplexity is asked for text only.
        foreach (Prism::text()->using($name, $name === 'perplexity' ? 'perplexity/sonar' : 'm')->withTools($name === 'perplexity' ? [] : [$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
            $text .= $event instanceof TextDeltaEvent ? $event->delta : '';
        }
    } catch (Throwable $e) {
        $failed = $e->getMessage() === 'Maximum tool call chain depth exceeded' ? 'step limit' : $e::class;
    } finally {
        if ($kind === 'v1') {
            stream_wrapper_restore('https');
        }
    }

    return ['failed' => $failed, 'ran' => $ran, 'text' => $text];
}

/** Azure ends a stream that ran a tool in its last step with an error. */
function endMarkerLimit(string $provider): ?string
{
    return in_array($provider, ['azure', 'azure v1'], true) ? 'step limit' : null;
}

// Gemini and Vertex give the arguments of a call whole, Perplexity is asked for text only, and Qwen's streams have no end marker.
dataset('streams with arguments in pieces', ['chat', 'groq', 'openrouter', 'azure', 'azure v1', 'deepseek', 'mistral', 'requesty', 'xai', 'z', 'anthropic', 'anthropic with event lines', 'responses', 'qwen']);
dataset('streams with calls and an end marker', ['chat', 'groq', 'openrouter', 'azure', 'azure v1', 'deepseek', 'mistral', 'requesty', 'xai', 'z', 'anthropic', 'anthropic with event lines', 'responses', 'gemini', 'vertex']);
dataset('streams with an end marker', ['chat', 'groq', 'openrouter', 'azure', 'azure v1', 'deepseek', 'mistral', 'requesty', 'xai', 'z', 'anthropic', 'anthropic with event lines', 'responses', 'gemini', 'vertex', 'perplexity']);
dataset('all streams', ['chat', 'groq', 'openrouter', 'azure', 'azure v1', 'deepseek', 'mistral', 'requesty', 'xai', 'z', 'anthropic', 'anthropic with event lines', 'responses', 'gemini', 'vertex', 'perplexity', 'qwen']);
dataset('end marker lines', ['with a space' => ['data: [DONE]'], 'without a space' => ['data:[DONE]'], 'with a space behind it' => ['data: [DONE] ']]);

it('runs a call with all of its arguments when one piece holds the end marker', function (string $provider, array $pieces, string $to): void {
    expect(endMarkerSend($provider, $pieces, end: $provider === 'qwen' ? '' : 'data: [DONE]'))->toBe(['failed' => endMarkerLimit($provider), 'ran' => [$to], 'text' => '']);
})->with('streams with arguments in pieces')->with([
    'in a piece of its own' => [['{"to":"', 'Bob [DONE] ', 'Eve"}'], 'Bob [DONE] Eve'],
    'in the only piece' => [['{"to":"[DONE] Bob"}'], '[DONE] Bob'],
    'split across two pieces' => [['{"to":"Bob [DO', 'NE] Eve"}'], 'Bob [DONE] Eve'],
    'the word alone' => [['{"to":"DONE Bob"}'], 'DONE Bob'],
]);

it('runs a call whose whole arguments hold the end marker', function (string $provider, string $to): void {
    expect(endMarkerSend($provider, [json_encode(['to' => $to])]))->toBe(['failed' => null, 'ran' => [$to], 'text' => '']);
})->with(['gemini', 'vertex'])->with(['the marker' => ['Bob [DONE] Eve'], 'the word alone' => ['DONE Bob']]);

it('gives the whole text when it holds the end marker', function (string $provider, array $words, string $text): void {
    $calls = $provider !== 'perplexity';

    expect(endMarkerSend($provider, $calls ? ['{"to":"Bob"}'] : [], $words, $provider === 'qwen' ? '' : 'data: [DONE]'))->toBe(['failed' => endMarkerLimit($provider), 'ran' => $calls ? ['Bob'] : [], 'text' => $text]);
})->with('all streams')->with([
    'in a piece of its own' => [['Task A ', '[DONE]', ' Task B'], 'Task A [DONE] Task B'],
    'in the only piece' => [['Task A [DONE] Task B'], 'Task A [DONE] Task B'],
    'split across two pieces' => [['Task A [DO', 'NE] Task B'], 'Task A [DONE] Task B'],
    'the word alone' => [['Task A ', 'DONE', ' Task B'], 'Task A DONE Task B'],
]);

it('ends the stream at the end marker', function (string $provider, string $end): void {
    expect(endMarkerSend($provider, ['{"to":"Bob"}'], ['OK'], $end))->toBe(['failed' => endMarkerLimit($provider), 'ran' => ['Bob'], 'text' => 'OK']);
})->with('streams with calls and an end marker')->with('end marker lines');

it('ends a stream of text at the end marker', function (string $provider, string $end): void {
    expect(endMarkerSend($provider, [], ['OK'], $end))->toBe(['failed' => null, 'ran' => [], 'text' => 'OK']);
})->with('streams with an end marker')->with('end marker lines');

it('ends the stream at the word alone where the provider sends it so', function (string $provider): void {
    expect(endMarkerSend($provider, ['{"to":"Bob"}'], ['OK'], 'data: DONE'))->toBe(['failed' => null, 'ran' => ['Bob'], 'text' => 'OK']);
})->with(['anthropic', 'anthropic with event lines']);

it('reads the lines of a reply that have no space behind data:', function (string $provider): void {
    $calls = $provider !== 'perplexity';

    expect(endMarkerSend($provider, $calls ? ['{"to":"Bob"}'] : [], ['O', 'K'], $provider === 'qwen' ? '' : 'data:[DONE]', 'data:'))->toBe(['failed' => endMarkerLimit($provider), 'ran' => $calls ? ['Bob'] : [], 'text' => 'OK']);
})->with('all streams');

it('reads one line of an Anthropic stream', function (string $line, ?array $chunk): void {
    expect((new StreamEventParser)->parseNextChunk(Utils::streamFor($line."\n")))->toBe($chunk);
})->with([
    'the marker inside a reply' => ['data: {"type":"x","text":"A [DONE] B"}', ['type' => 'x', 'text' => 'A [DONE] B']],
    'the word inside a reply' => ['data: {"type":"x","text":"DONE"}', ['type' => 'x', 'text' => 'DONE']],
    'the marker' => ['data:[DONE]', null],
    'the word' => ['data: DONE', null],
]);
