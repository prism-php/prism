<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

// A tool call names the tool it runs. A call a provider sends with no name,
// an empty one, or one made only of invisible characters names no tool: the
// step is refused (invalid_tool_call_id) and nothing runs. Every check reads
// what ran.

/**
 * The provider's response making one call, then a reply in text.
 *
 * @param  mixed  $name  the call's name, or a missing name
 * @return array{0: string, 1: string} the first and the later response bodies
 */
function namelessBodies(string $provider, string $path, mixed $name): array
{
    $missing = $name === NAMELESS_ABSENT;
    $stream = $path === 'stream';
    $with = fn (array $fields): array => $missing ? $fields : ['name' => $name, ...$fields];
    $sse = fn (array $events): string => implode('', array_map(fn (array $e): string => (isset($e['event']) ? "event: {$e['event']}\n" : '').'data: '.json_encode($e['data'])."\n\n", $events));

    return match ($provider) {
        'anthropic' => $stream
            ? [$sse([
                ['event' => 'message_start', 'data' => ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]]],
                ['event' => 'content_block_start', 'data' => ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', ...$with(['input' => []])]]],
                ['event' => 'content_block_delta', 'data' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']]],
                ['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]],
                ['event' => 'message_delta', 'data' => ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]]],
                ['event' => 'message_stop', 'data' => ['type' => 'message_stop']],
            ]), $sse([
                ['event' => 'message_start', 'data' => ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]]],
                ['event' => 'content_block_start', 'data' => ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
                ['event' => 'content_block_delta', 'data' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']]],
                ['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]],
                ['event' => 'message_delta', 'data' => ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]]],
                ['event' => 'message_stop', 'data' => ['type' => 'message_stop']],
            ])]
            : [json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', ...$with(['input' => ['q' => 'a']])]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
                json_encode(['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])],
        'gemini', 'vertex' => (function () use ($stream, $with): array {
            $first = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => $with(['args' => ['q' => 'a']])]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];
            $final = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];

            return $stream ? ['data: '.json_encode($first)."\n\n", 'data: '.json_encode($final)."\n\n"] : [json_encode($first), json_encode($final)];
        })(),
        'ollama' => (function () use ($with): array {
            $done = ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1];
            $first = $done + ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => $with(['arguments' => ['q' => 'a']])]]]];
            $final = $done + ['message' => ['role' => 'assistant', 'content' => 'done']];

            return [json_encode($first)."\n", json_encode($final)."\n"];
        })(),
        'openai-responses' => (function () use ($stream, $with, $sse): array {
            $item = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', ...$with(['arguments' => '{"q":"a"}'])];
            $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
            $message = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]];
            $response = fn (string $id, array $output): array => ['id' => $id, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm', 'output' => $output, 'usage' => $usage];

            if (! $stream) {
                return [json_encode($response('resp_1', [$item])), json_encode($response('resp_2', [$message]))];
            }

            return [$sse([
                ['event' => 'response.created', 'data' => ['type' => 'response.created', 'sequence_number' => 0, 'response' => [...$response('resp_1', []), 'status' => 'in_progress']]],
                ['event' => 'response.output_item.added', 'data' => ['type' => 'response.output_item.added', 'sequence_number' => 1, 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']]],
                ['event' => 'response.function_call_arguments.done', 'data' => ['type' => 'response.function_call_arguments.done', 'sequence_number' => 2, 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{"q":"a"}']],
                ['event' => 'response.output_item.done', 'data' => ['type' => 'response.output_item.done', 'sequence_number' => 3, 'output_index' => 0, 'item' => $item]],
                ['event' => 'response.completed', 'data' => ['type' => 'response.completed', 'sequence_number' => 4, 'response' => $response('resp_1', [$item])]],
            ]), $sse([
                ['event' => 'response.created', 'data' => ['type' => 'response.created', 'sequence_number' => 0, 'response' => [...$response('resp_2', []), 'status' => 'in_progress']]],
                ['event' => 'response.output_text.delta', 'data' => ['type' => 'response.output_text.delta', 'sequence_number' => 1, 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'done']],
                ['event' => 'response.completed', 'data' => ['type' => 'response.completed', 'sequence_number' => 2, 'response' => $response('resp_2', [$message])]],
            ])];
        })(),
        default => (function () use ($provider, $stream, $with): array {
            // The Chat Completions format, which Qwen wraps in an output object.
            $call = ['id' => 'call_1', 'type' => 'function', 'function' => $with(['arguments' => '{"q":"a"}'])];
            $wrap = fn (array $data): array => $provider === 'qwen'
                ? ['output' => ['choices' => $data['choices']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r']
                : ['id' => 'c', 'object' => $stream ? 'chat.completion.chunk' : 'chat.completion', 'model' => 'm', ...$data, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];

            if (! $stream) {
                return [
                    json_encode($wrap(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]], 'finish_reason' => 'tool_calls']]])),
                    json_encode($wrap(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']]])),
                ];
            }

            $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode($wrap(['choices' => [['index' => 0, $provider === 'qwen' ? 'message' : 'delta' => $delta, 'finish_reason' => $finish]]]))."\n\n";

            return [
                $chunk(['role' => 'assistant', 'content' => null, 'tool_calls' => [['index' => 0, ...$call]]], null).$chunk([], 'tool_calls').($provider === 'qwen' ? '' : "data: [DONE]\n\n"),
                $chunk(['role' => 'assistant', 'content' => 'done'], null).$chunk([], 'stop').($provider === 'qwen' ? '' : "data: [DONE]\n\n"),
            ];
        })(),
    };
}

const NAMELESS_ABSENT = "\0absent";

/** @return array{ran: list<string>, code: ?string, sent: int, error: ?string} */
function namelessRun(string $provider, string $path, mixed $name): array
{
    foreach (['anthropic', 'openai', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'gemini', 'azure'] as $key) {
        config()->set("prism.providers.{$key}.api_key", 'k');
    }
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');

    [$first, $final] = namelessBodies($provider, $path, $name);
    $type = $path === 'stream' ? 'text/event-stream' : 'application/json';
    Http::fake(['*' => Http::sequence()->push($first, 200, ['Content-Type' => $type])->whenEmpty(Http::response($final, 200, ['Content-Type' => $type]))]);

    $ran = [];
    $tool = function (string $toolName) use (&$ran): \Prism\Prism\Tool {
        return Tool::as($toolName)->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran, $toolName): string {
            $ran[] = "{$toolName}:{$q}";

            return 'ok';
        });
    };
    $code = null;
    $error = null;

    try {
        $pending = Prism::text()->using(str_starts_with($provider, 'openai') ? 'openai' : $provider, 'm')
            ->withTools([$tool('lookup'), $tool('unknown')])->withMaxSteps(3)->withPrompt('go');
        $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : null;
        $error = $e::class.': '.$e->getMessage();
    }

    return ['ran' => $ran, 'code' => $code, 'sent' => count(Http::recorded()), 'error' => $error];
}

$namelessCells = [];
foreach (['anthropic', 'openai-chat', 'openai-responses', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure', 'gemini', 'vertex', 'ollama'] as $provider) {
    foreach (['text', 'stream'] as $path) {
        $namelessCells["{$provider}/{$path}"] = [$provider, $path];
    }
}

it('runs a call that names an offered tool', function (string $provider, string $path): void {
    expect(namelessRun($provider, $path, 'lookup'))->toMatchArray(['ran' => ['lookup:a'], 'code' => null, 'error' => null]);
})->with($namelessCells);

it('refuses a call that names no tool, running nothing', function (string $provider, string $path, mixed $name): void {
    $run = namelessRun($provider, $path, $name);

    expect([$run['code'], $run['ran'], $run['sent']])->toBe(['invalid_tool_call_id', [], 1]);
})->with($namelessCells)->with([
    'no name' => [NAMELESS_ABSENT],
    'an empty name' => [''],
    'a name of invisible characters only' => ["\u{200B}"],
]);
