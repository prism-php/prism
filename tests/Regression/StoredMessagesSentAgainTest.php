<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The conversation a response hands back, or that an application keeps with the
 * messages of a stream, is sent again with the next question. Every request is read the way its
 * provider reads it: which text stands under which call, and what the provider
 * would refuse.
 */

const AGAIN_REPLACED = 'Tool call was not run because a later step replaced it';
const AGAIN_UNDECIDED = 'No approval response provided';
const AGAIN_UNREADABLE = 'Tool call arguments for tool pay are not valid JSON';

/** A reply with one call of `pay`, or with text. */
function againReply(string $format, bool $stream, ?string $to = null): string
{
    $text = '{"a":"done"}';

    if ($stream && $format !== 'ollama') {
        $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
        $whole = json_decode(againReply($format, false, $to), true);

        if ($to !== null && ! in_array($format, ['gemini', 'vertex'], true)) {
            return againStreamedCall($format, $whole, $to, $sse);
        }

        return $sse(match ($format) {
            'gemini', 'vertex' => [$whole],
            'chat' => [
                [...$whole, 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null]]],
                [...$whole, 'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => 'stop']]],
            ],
            'responses' => [
                ['type' => 'response.created', 'response' => [...$whole, 'status' => 'in_progress', 'output' => []]],
                ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
                ['type' => 'response.completed', 'response' => $whole],
            ],
            default => [
                ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
                ['type' => 'message_stop'],
            ],
        }).($format === 'chat' ? "data: [DONE]\n\n" : '');
    }

    if ($to !== null) {
        $arguments = json_encode(['to' => $to]);

        return (string) json_encode(match ($format) {
            'chat' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => "id_{$to}", 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]]]], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
            'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'function_call', 'id' => "id_{$to}", 'call_id' => "call_{$to}", 'status' => 'completed', 'name' => 'pay', 'arguments' => $arguments]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            'gemini', 'vertex' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['id' => "id_{$to}", 'name' => 'pay', 'args' => ['to' => $to]]]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]],
            'ollama' => ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'pay', 'arguments' => ['to' => $to]]]]]],
            default => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'tool_use', 'id' => "id_{$to}", 'name' => 'pay', 'input' => ['to' => $to]]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        });
    }

    return (string) json_encode(match ($format) {
        'chat' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        'gemini', 'vertex' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]],
        'ollama' => ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1, 'message' => ['role' => 'assistant', 'content' => $text]],
        default => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
    });
}

/** @param  array<string, mixed>  $whole */
function againStreamedCall(string $format, array $whole, string $to, Closure $sse): string
{
    $arguments = json_encode(['to' => $to]);

    if ($format === 'chat') {
        $call = ['index' => 0, ...$whole['choices'][0]['message']['tool_calls'][0]];

        return $sse([
            [...$whole, 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]], 'finish_reason' => null]]],
            [...$whole, 'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => 'tool_calls']]],
        ])."data: [DONE]\n\n";
    }

    if ($format === 'responses') {
        $item = $whole['output'][0];

        return $sse([
            ['type' => 'response.created', 'response' => [...$whole, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => $item['id'], 'arguments' => $arguments],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => $whole],
        ]);
    }

    return $sse([
        ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => [...$whole['content'][0], 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $arguments]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ]);
}

/**
 * One send, and the conversation an application has after it. Calls for One
 * and Two need no decision.
 *
 * @param  list<object>  $messages
 * @param  list<?string>  $calls  the call of each reply; after these, text
 * @return array{code: ?string, ran: list<string>, read: list<mixed>, stored: list<object>}
 */
function againSend(string $format, string $mode, array $messages, array $calls = []): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    $ran = $bodies = $stored = [];
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $calls, $format, $mode) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(againReply($format, $mode === 'streamed', $calls[count($bodies) - 1] ?? null), 200, ['Content-Type' => $mode === 'streamed' ? 'text/event-stream' : 'application/json']);
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval(fn (array $arguments): bool => ! in_array($arguments['to'] ?? null, ['One', 'Two'], true));
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using(in_array($format, ['chat', 'responses'], true) ? 'openai' : $format, 'm')->withTools([$pay])->withMaxSteps(3)->withMessages($messages);

    try {
        $stored = array_values(match ($mode) {
            'structured' => $pending->asStructured()->steps->last()->messages,
            'streamed' => [...$messages, ...StreamedMessages::fromEvents(iterator_to_array($pending->asStream(), false))->all()],
            default => $pending->asText()->messages->all(),
        });
    } catch (PrismException $e) {
        $code = $e->code();
    }

    $last = $stored === [] ? null : $stored[count($stored) - 1];
    $waits = ($calls[count($bodies) - 1] ?? null) !== null;

    if ($stored !== [] && ! $waits && (! $last instanceof AssistantMessage || $last->toolCalls !== [])) {
        $stored[] = new AssistantMessage('DONE');
    }

    return ['code' => $code, 'ran' => $ran, 'read' => array_map(fn (array $body): array => againRead($format, $body), $bodies), 'stored' => $stored];
}

/**
 * What the provider reads: per call, the text under it. A call without a text,
 * a text without a call and an id used twice are listed as such, because the
 * provider refuses them.
 *
 * @param  array<string, mixed>  $body
 * @return list<array{string, ?string}>
 */
function againRead(string $format, array $body): array
{
    // Every turn as its calls [id, tool, argument] and its results [id, tool, text].
    $turns = [];
    $text = function (mixed $content): string {
        $content = is_array($content) ? implode('', array_column($content, 'text')) : (string) $content;
        $decoded = json_decode($content, true);

        return is_string($decoded) ? $decoded : $content;
    };
    $to = fn (mixed $arguments): string => (string) (((array) (is_string($arguments) ? json_decode($arguments, true) : $arguments))['to'] ?? 'NONE');

    foreach ($body['input']['messages'] ?? $body['input'] ?? $body['contents'] ?? $body['messages'] as $message) {
        $calls = $results = [];

        if (($message['type'] ?? null) === 'function_call') {
            $calls[] = [$message['call_id'], $message['name'], $to($message['arguments'])];
        } elseif (($message['type'] ?? null) === 'function_call_output') {
            $results[] = [$message['call_id'], null, $text($message['output'])];
        } elseif (($message['role'] ?? null) === 'tool') {
            $results[] = [$message['tool_call_id'] ?? null, $message['tool_name'] ?? null, $text($message['content'])];
        }

        foreach ($message['tool_calls'] ?? [] as $call) {
            $calls[] = [$call['id'] ?? null, $call['function']['name'], $to($call['function']['arguments'])];
        }

        foreach ($message['parts'] ?? (is_array($message['content'] ?? null) ? $message['content'] : []) as $part) {
            if (isset($part['functionCall'])) {
                $calls[] = [null, $part['functionCall']['name'], $to($part['functionCall']['args'] ?? [])];
            } elseif (isset($part['functionResponse'])) {
                $results[] = [null, $part['functionResponse']['name'], $text($part['functionResponse']['response']['content'])];
            } elseif (($part['type'] ?? null) === 'tool_use') {
                $calls[] = [$part['id'], $part['name'], $to($part['input'])];
            } elseif (($part['type'] ?? null) === 'tool_result') {
                $results[] = [$part['tool_use_id'], null, $text($part['content'])];
            }
        }

        $turns[] = [$calls, $results];
    }

    $byName = in_array($format, ['gemini', 'vertex', 'ollama'], true);
    $read = $open = $ids = [];

    foreach ($turns as [$calls, $results]) {
        // Responses reads an output wherever it stands after its call, the
        // other formats only directly after the step.
        if ($format !== 'responses' && $results === []) {
            $open = [];
        }

        foreach ($calls as [$id, $tool, $argument]) {
            if (! $byName && isset($ids[$id])) {
                $read[] = ['ID USED TWICE', $id];
            }

            $ids[$id ?? ''] = true;
            $open[] = [$byName ? $tool : $id, count($read)];
            $read[] = [$argument, null];
        }

        foreach ($results as [$id, $tool, $result]) {
            foreach ($open as $at => [$key, $place]) {
                if ($key === ($byName ? $tool : $id)) {
                    $read[$place][1] = $result;
                    unset($open[$at]);

                    continue 2;
                }
            }

            $read[] = ['NO CALL', $result];
        }
    }

    return $read;
}

/** @param  list<object>  $messages */
function againShape(array $messages): array
{
    return array_map(fn (object $message): array => [$message::class, json_decode((string) json_encode($message->toArray()), true)], $messages);
}

/** @param  array<string, mixed>|string|null  $arguments */
function againStep(string $format, array $ids, array|string|null $arguments = null): AssistantMessage
{
    $calls = $requests = [];

    foreach ($ids as $to => $id) {
        $calls[] = new ToolCall($id, 'pay', $arguments ?? ['to' => $to], $format === 'responses' ? "call_{$to}" : null);
        $requests[] = new ToolApprovalRequest("apr_{$to}", $id);
    }

    return new AssistantMessage('', $calls, [], $requests);
}

function againResult(string $format, string $id, string $to, string $text): ToolResult
{
    return new ToolResult($id, 'pay', ['to' => $to], $text, $format === 'responses' ? "call_{$to}" : null);
}

$formats = [
    'anthropic, text' => ['anthropic', 'text'],
    'anthropic, structured' => ['anthropic', 'structured'],
    'anthropic, streamed' => ['anthropic', 'streamed'],
    'responses, text' => ['responses', 'text'],
    'responses, structured' => ['responses', 'structured'],
    'responses, streamed' => ['responses', 'streamed'],
    'chat, text' => ['chat', 'text'],
    'chat, streamed' => ['chat', 'streamed'],
    'gemini, text' => ['gemini', 'text'],
    'gemini, structured' => ['gemini', 'structured'],
    'gemini, streamed' => ['gemini', 'streamed'],
    'vertex, text' => ['vertex', 'text'],
    'vertex, structured' => ['vertex', 'structured'],
    'vertex, streamed' => ['vertex', 'streamed'],
    'ollama, text' => ['ollama', 'text'],
    'ollama, streamed' => ['ollama', 'streamed'],
];

$decisions = [
    'approved' => [new ToolApprovalResponse('apr_Bob', true), ['Bob'], 'PAID_Bob'],
    'denied' => [new ToolApprovalResponse('apr_Bob', false, 'TOO_MUCH'), [], 'TOO_MUCH'],
    'not decided' => [null, [], AGAIN_UNDECIDED],
];

$between = [
    'a question and its answer' => [fn (): array => [new UserMessage('WAIT'), new AssistantMessage('OK')]],
    'a question' => [fn (): array => [new UserMessage('WAIT')]],
    'two questions and an answer' => [fn (): array => [new UserMessage('WAIT'), new AssistantMessage('OK'), new UserMessage('AND')]],
];

/**
 * Resumes, then asks twice more, each time with the messages handed back.
 *
 * @param  list<object>  $chat
 * @param  list<string>  $ran
 * @param  list<array{string, string}>  $read
 */
function againGoesOn(string $format, string $mode, array $chat, array $ran, array $read): void
{
    $sent = againSend($format, $mode, $chat);
    expect([$sent['code'], $sent['ran'], $sent['read']])->toBe([null, $ran, [$read]]);

    foreach (['NEXT', 'MORE'] as $question) {
        $before = [...$sent['stored'], new UserMessage($question)];
        $sent = againSend($format, $mode, $before);

        expect([$sent['code'], $sent['ran'], $sent['read']])->toBe([null, [], [$read]], $question)
            ->and(array_slice(againShape($sent['stored']), 0, count($before)))->toBe(againShape($before), $question);
    }
}

it('goes on after a decision that came after something else', function (string $format, string $mode, Closure $between, ?ToolApprovalResponse $decision, array $ran, string $text): void {
    $chat = [new UserMessage('GO'), againStep($format, ['Bob' => 'id_Bob']), ...$between(), $decision instanceof ToolApprovalResponse ? new ToolResultMessage([], [$decision]) : new UserMessage('NOW')];

    againGoesOn($format, $mode, $chat, $ran, [['Bob', $text]]);
})->with($formats)->with($between)->with($decisions);

it('goes on after a decision about one of two calls', function (string $format, string $mode, Closure $between, ?ToolApprovalResponse $decision, array $ran, string $text): void {
    $chat = [new UserMessage('GO'), againStep($format, ['Bob' => 'id_Bob', 'Ann' => 'id_Ann']), new ToolResultMessage([againResult($format, 'id_Ann', 'Ann', 'PAID_Ann')]), ...$between(), $decision instanceof ToolApprovalResponse ? new ToolResultMessage([], [$decision]) : new UserMessage('NOW')];

    againGoesOn($format, $mode, $chat, $ran, [['Bob', $text], ['Ann', 'PAID_Ann']]);
})->with($formats)->with([...$between, 'nothing' => [fn (): array => []]])->with($decisions);

// A stored call of these formats can be under its tool's name, or under no id.
it('goes on with a call stored under no id of its own', function (string $format, string $id, string $mode, Closure $between, ?ToolApprovalResponse $decision, array $ran, string $text): void {
    $chat = [new UserMessage('GO'), againStep($format, ['Bob' => $id]), ...$between(), $decision instanceof ToolApprovalResponse ? new ToolResultMessage([], [$decision]) : new UserMessage('NOW')];

    againGoesOn($format, $mode, $chat, $ran, [['Bob', $text]]);
})->with(['gemini' => ['gemini', 'pay'], 'vertex' => ['vertex', 'pay'], 'ollama' => ['ollama', '']])->with(['text', 'streamed'])->with($between)->with($decisions);

// A turn whose arguments could not be read, stored twice, is sent once. The
// step with the open call stands before it, between the two, or after it. On
// Chat Completions a copy after another step's call can be a call of its own,
// so that place is not a row there.
it('goes on when a turn is stored twice and an earlier call has no result', function (string $format, string $mode, string $place): void {
    $turn = fn (array|string $arguments): AssistantMessage => new AssistantMessage('', [new ToolCall('id_Old', 'pay', $arguments, $format === 'responses' ? 'call_Old' : null)], match ($format) {
        'anthropic' => ['content_blocks' => [['input' => [], 'type' => 'tool_use', 'id' => 'id_Old', 'name' => 'pay']], 'stop_reason' => 'tool_use'],
        'responses' => ['output_items' => [['id' => 'id_Old', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_Old', 'name' => 'pay', 'arguments' => ']']]],
        default => [],
    });
    $result = new ToolResultMessage([new ToolResult('id_Old', 'pay', [], AGAIN_UNREADABLE, $format === 'responses' ? 'call_Old' : null)]);
    $first = [$turn(']'), $result, new AssistantMessage('FINE'), new UserMessage('THEN')];
    $second = [$turn([]), $result, new AssistantMessage('FINE'), new UserMessage('THEN')];
    $open = [againStep($format, ['Bob' => 'id_Bob']), new UserMessage('WAIT')];
    $chat = [
        new UserMessage('GO'),
        ...match ($place) {
            'before both' => [...$open, ...$first, ...$second],
            'between them' => [...$first, ...$open, ...$second],
            'after both' => [...$first, ...$second, ...$open],
        },
        againStep($format, ['Cid' => 'id_Cid']),
        new ToolResultMessage([againResult($format, 'id_Cid', 'Cid', 'PAID_Cid')]),
        new AssistantMessage('PAID'),
        new UserMessage('LAST'),
    ];
    $bob = ['Bob', AGAIN_REPLACED];
    $old = ['NONE', AGAIN_UNREADABLE];

    againGoesOn($format, $mode, $chat, [], [...($place === 'before both' ? [$bob, $old] : [$old, $bob]), ['Cid', 'PAID_Cid']]);
})->with(array_merge(...array_map(fn (string $name): array => array_merge(...array_map(
    fn (string $place): array => str_starts_with($name, 'chat') && $place === 'between them' ? [] : ["{$name}, {$place}" => [...$formats[$name], $place]],
    ['before both', 'between them', 'after both'],
)), array_slice(array_keys($formats), 0, 8))));

// The same conversation in three stored orders: the result after the reply,
// after the question, or after both a question and its answer.
it('reads a stored result under its call on every provider', function (string $provider, Closure $stored, ?ToolApprovalResponse $decision, array $ran, string $text): void {
    foreach (['anthropic', 'openai', 'deepseek', 'openrouter', 'requesty', 'mistral', 'groq', 'xai', 'gemini', 'qwen', 'azure', 'z'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $provider === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $format = in_array($provider, ['anthropic', 'responses', 'gemini', 'vertex', 'ollama'], true) ? $provider : 'chat';
    $decided = $decision instanceof ToolApprovalResponse ? [$decision] : [];
    $messages = [new UserMessage('GO'), againStep($format, ['Bob' => 'id_Bob']), ...$stored(againResult($format, 'id_Bob', 'Bob', $text), $decided), new UserMessage('NEXT')];
    $bodies = [];
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response('{}', 500);
    });
    $called = false;
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$called): string {
        $called = true;

        return 'AGAIN';
    })->requiresApproval();

    try {
        Prism::text()->using(in_array($provider, ['chat', 'responses'], true) ? 'openai' : $provider, 'm')->withTools([$pay])->withMessages($messages)->asText();
    } catch (Throwable) {
        // Only what went out is read.
    }

    expect([$called, array_map(fn (array $body): array => againRead($format, $body), $bodies)])->toBe([false, [[['Bob', $text]]]]);
})->with(['anthropic', 'responses', 'chat', 'gemini', 'vertex', 'ollama', 'azure', 'deepseek', 'groq', 'mistral', 'openrouter', 'qwen', 'requesty', 'xai', 'z'])->with([
    'directly after the call' => [fn (ToolResult $result, array $decided): array => [new ToolResultMessage([$result], $decided), new UserMessage('WAIT'), new AssistantMessage('DONE')]],
    'after the question' => [fn (ToolResult $result, array $decided): array => [new UserMessage('WAIT'), new ToolResultMessage([], $decided), new ToolResultMessage([$result]), new AssistantMessage('DONE')]],
    'after the question, with the decision' => [fn (ToolResult $result, array $decided): array => [new UserMessage('WAIT'), new ToolResultMessage([$result], $decided), new AssistantMessage('DONE')]],
    'after the reply' => [fn (ToolResult $result, array $decided): array => [new UserMessage('WAIT'), new ToolResultMessage([], $decided), new AssistantMessage('DONE'), new ToolResultMessage([$result])]],
])->with($decisions);

// The whole conversation is played: earlier turns with a call each, then a call
// that waits while the person asks something else. A yes after that comes too
// late, because the model has been told that nobody decided.
it('goes on when something else is asked while a call waits', function (string $format, string $mode, int $turns, bool $lateYes): void {
    $read = $stored = [];

    foreach (array_slice(['One', 'Two'], 0, $turns - 1) as $to) {
        $sent = againSend($format, $mode, [...$stored, new UserMessage("GO {$to}")], [$to]);
        $after = [...$read, [$to, "PAID_{$to}"]];
        expect([$sent['code'], $sent['ran'], $sent['read']])->toBe([null, [$to], [$read, $after]], $to);
        [$read, $stored] = [$after, $sent['stored']];
    }

    $sent = againSend($format, $mode, [...$stored, new UserMessage('GO Bob')], ['Bob']);
    expect([$sent['code'], $sent['ran'], $sent['read']])->toBe([null, [], [$read]], 'Bob');
    $requests = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $sent['stored']));
    expect($requests)->toHaveCount(1);
    $read[] = ['Bob', AGAIN_UNDECIDED];

    foreach ([
        'WAIT' => new UserMessage('WAIT'),
        ...($lateYes ? ['yes' => new ToolResultMessage([], [new ToolApprovalResponse($requests[0]->approvalId, true)])] : []),
        'LAST' => new UserMessage('LAST'),
    ] as $said => $message) {
        $sent = againSend($format, $mode, [...$sent['stored'], $message]);
        expect([$sent['code'], $sent['ran'], $sent['read']])->toBe([null, [], [$read]], $said);
    }
})->with($formats)->with(['two turns' => [2], 'three turns' => [3]])->with(['no decision' => [false], 'a yes that comes too late' => [true]]);

// Two requests that start from the same stored conversation each act on what
// was stored, and each stores a result of its own.
it('gives each of two requests that overlap a result of its own', function (string $format, string $mode): void {
    $waiting = againSend($format, $mode, [new UserMessage('GO Bob')], ['Bob'])['stored'];
    $requests = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $waiting));
    expect($requests)->toHaveCount(1);
    $yes = new ToolResultMessage([], [new ToolApprovalResponse($requests[0]->approvalId, true)]);

    foreach ([[$yes, ['Bob'], 'PAID_Bob'], [$yes, ['Bob'], 'PAID_Bob'], [new UserMessage('WAIT'), [], AGAIN_UNDECIDED]] as $at => [$next, $ran, $text]) {
        $sent = againSend($format, $mode, [...$waiting, $next]);
        $stored = array_merge(...array_map(fn (object $message): array => $message instanceof ToolResultMessage ? array_map(fn (ToolResult $result): mixed => $result->result, $message->toolResults) : [], $sent['stored']));

        expect([$sent['code'], $sent['ran'], $sent['read'], $stored])->toBe([null, $ran, [[['Bob', $text]]], [$text]], "request {$at}");
    }
})->with($formats);

// One of Prism's own texts can be stored for a call that has a result already,
// and the same text can be stored twice.
it('sends one result when a text of its own is stored for the call as well', function (string $format, string $mode, ?string $result, string $text, Closure $between): void {
    $own = fn (string $said): ToolResult => againResult($format, 'id_Bob', 'Bob', $said);
    $chat = [
        new UserMessage('GO'),
        againStep($format, ['Bob' => 'id_Bob']),
        new ToolResultMessage([$own($result ?? $text)], $result === null ? [] : [new ToolApprovalResponse('apr_Bob', true)]),
        ...$between(),
        new ToolResultMessage([$own($text)]),
        new AssistantMessage('OK'),
        new UserMessage('NOW'),
    ];
    $sent = againSend($format, $mode, $chat);
    expect([$sent['code'], $sent['ran'], count($sent['read'])])->toBe([null, [], 1], 'one request');

    againGoesOn($format, $mode, $chat, [], [['Bob', $result ?? $text]]);
})->with($formats)->with(['a result' => ['PAID_Bob'], 'the same text' => [null]])->with(['nobody decided' => [AGAIN_UNDECIDED], 'replaced' => [AGAIN_REPLACED]])->with([
    'nothing' => [fn (): array => []],
    'a question' => [fn (): array => [new UserMessage('WAIT')]],
    'a question and its answer' => [fn (): array => [new UserMessage('WAIT'), new AssistantMessage('FINE')]],
]);
