<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A request is JSON, which cannot hold text that is not UTF-8. When some text
// of a conversation cannot be written, the request is refused before an
// approved tool of that conversation runs. Each row sends twice: after a
// failure the same messages again, after a reply what the app then holds. Read
// from what ran and from what arrived.

/** Serves the Azure v1 stream from memory; it never opens a connection. */
class UnwrittenAzureV1
{
    public $context;

    /** @var Closure(string): string the body that answers a request */
    public static Closure $answer;

    private string $body = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            return false;
        }

        $this->body = (self::$answer)((string) stream_context_get_options($this->context)['http']['content']);

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->body);
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

/** The text `done` as a whole reply, or as a stream. */
function unwrittenReply(string $format, bool $stream): array|string
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $item = ['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]];
    $whole = match ($format) {
        'anthropic' => ['id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage, 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'done']]],
        'responses' => ['id' => 'resp_9', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [$item]],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        default => ['id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1], 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'done']]]],
    };

    if (! $stream) {
        return $whole;
    }

    $chunk = fn (array $delta, ?string $finish): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];
    $events = match ($format) {
        'anthropic' => [
            ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ],
        'responses' => [
            ['type' => 'response.created', 'response' => ['id' => 'resp_9', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'content' => [], 'status' => 'in_progress']],
            ['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'item_id' => 'msg_9', 'delta' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => $whole],
        ],
        'gemini' => [$whole],
        default => [$chunk(['content' => 'done'], null), $chunk([], 'stop')],
    };
    $lines = array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events);

    return implode('', $lines).(in_array($format, ['chat', 'azure v1'], true) ? "data: [DONE]\n\n" : '');
}

/**
 * A stored conversation with an answered call, then a call that a person has
 * approved. The text at `$place` is not UTF-8, every other one is.
 *
 * @return array{string, list<object>} the system prompt and the messages
 */
function unwrittenConversation(string $format, string $place): array
{
    $text = fn (string $where): string => $where === $place ? "caf\xE9" : 'café';
    $id = $place === 'a stored call id' ? "call_1\xE9" : 'call_1';
    $responses = $format === 'responses';
    $earlier = $responses ? new ToolCall('fc_0', 'find', ['q' => 'a'], 'call_0') : new ToolCall('call_0', 'find', ['q' => 'a']);
    $approved = $responses ? new ToolCall('fc_1', 'pay', ['to' => 'Bob'], $id) : new ToolCall($id, 'pay', ['to' => 'Bob']);
    $stored = $text('a stored reply');
    $content = match ($format) {
        'anthropic' => ['content_blocks' => [['type' => 'text', 'text' => $stored], ['type' => 'tool_use', 'id' => 'call_0', 'name' => 'find', 'input' => ['q' => 'a']]]],
        'responses' => ['output_items' => [
            ['type' => 'message', 'id' => 'msg_0', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $stored, 'annotations' => []]]],
            ['type' => 'function_call', 'id' => 'fc_0', 'call_id' => 'call_0', 'name' => 'find', 'arguments' => '{"q":"a"}', 'status' => 'completed'],
        ]],
        default => [],
    };
    $found = $place === 'an earlier result that is a list' ? ["caf\xE9"] : $text('an earlier result');

    return [$text('a system prompt'), [
        new UserMessage($text('a user message')),
        new AssistantMessage($stored, [$earlier], $content),
        new ToolResultMessage([new ToolResult($earlier->id, 'find', ['q' => 'a'], $found, $earlier->resultId)]),
        new AssistantMessage('', [$approved], [], [new ToolApprovalRequest('apr_1', $approved->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
        ...str_contains($place, 'beside the approval') ? [new UserMessage($text('a text beside the approval'))] : [],
    ]];
}

/**
 * @return array{ran: int, sent: int, thrown: list<?string>, refused: list<bool>, result: bool}
 */
function unwrittenPlay(string $format, bool $stream, string $place): array
{
    foreach (['openai', 'anthropic', 'gemini', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://offline.invalid/openai/v1');
    config()->set('prism.providers.azure.deployment_name', 'm');

    $arrived = new ArrayObject;
    $answer = function (string $body, bool $streamed) use ($arrived, $format): array|string {
        $arrived[] = $body;

        return $body === '' ? '{"error":{"message":"The request has no body."}}' : unwrittenReply($format, $streamed);
    };
    UnwrittenAzureV1::$answer = fn (string $body): string => $answer($body, true);
    Http::fake(fn ($request) => Http::response($answer($request->body(), $stream), 200, $stream ? ['Content-Type' => 'text/event-stream'] : []));

    $ran = new ArrayObject;
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q')->using(fn (string $q): string => 'found');

    [$system, $messages] = unwrittenConversation($format, $place);
    $held = $messages;
    $thrown = $refused = [];

    foreach ([1, 2] as $send) {
        $given = $thrown === [null] ? [...$held, new UserMessage('and now')] : $messages;
        $request = Prism::text()->using(['anthropic' => 'anthropic', 'gemini' => 'gemini', 'azure v1' => 'azure'][$format] ?? 'openai', 'm')
            ->withSystemPrompt($system)->withTools([$pay, $find])->withMaxSteps(3)->withMessages($given);

        if ($format === 'azure v1') {
            stream_wrapper_unregister('https');
            stream_wrapper_register('https', UnwrittenAzureV1::class);
        }

        try {
            $held = $stream
                ? [...$given, ...StreamedMessages::fromEvents(iterator_to_array($request->asStream(), false))]
                : $request->asText()->messages->all();
            $thrown[] = null;
            $refused[] = false;
        } catch (Throwable $exception) {
            $thrown[] = class_basename($exception);
            $refused[] = $exception instanceof PrismException;
        } finally {
            if ($format === 'azure v1') {
                stream_wrapper_restore('https');
            }
        }
    }

    return [
        'ran' => count($ran),
        'sent' => count($arrived),
        'thrown' => $thrown,
        'refused' => $refused,
        'result' => str_contains($arrived[count($arrived) - 1] ?? '', 'paid Bob'),
    ];
}

/** The first line of a failure is what was seen. */
function unwrittenExpect(array $seen, bool $refused): void
{
    expect([$seen['ran'], $seen['sent'], $seen['refused'], $seen['result']])
        ->toBe($refused ? [0, 0, [true, true], false] : [1, 2, [false, false], true], (string) json_encode($seen));
}

$ways = [
    'anthropic, text' => ['anthropic', false], 'anthropic, stream' => ['anthropic', true],
    'responses, text' => ['responses', false], 'responses, stream' => ['responses', true],
    'chat, text' => ['chat', false], 'chat, stream' => ['chat', true],
    'gemini, text' => ['gemini', false], 'gemini, stream' => ['gemini', true],
    'azure v1, stream' => ['azure v1', true],
];
$unwritten = $elsewhere = $clean = [];

foreach ($ways as $way => [$format, $stream]) {
    foreach (['a stored call id', 'a user message', 'a system prompt', 'an earlier result', 'a stored reply', 'a text beside the approval'] as $place) {
        // Gemini is sent no call id, and `false` in place of a result that cannot be written.
        if ($format === 'gemini' && in_array($place, ['a stored call id', 'an earlier result'], true)) {
            $elsewhere["{$way}, {$place}"] = [$format, $stream, $place];
        } else {
            $unwritten["{$way}, {$place}"] = [$format, $stream, $place];
        }
    }

    foreach (['clean text', 'clean text beside the approval'] as $place) {
        $clean["{$way}, {$place}"] = [$format, $stream, $place];
    }
}

it('runs no approved tool when the request cannot be written', function (string $format, bool $stream, string $place): void {
    unwrittenExpect(unwrittenPlay($format, $stream, $place), true);
})->with($unwritten);

it('runs no approved tool when a stored list cannot be written', function (bool $stream): void {
    unwrittenExpect(unwrittenPlay('responses', $stream, 'an earlier result that is a list'), true);
})->with(['text' => [false], 'stream' => [true]]);

it('runs an approved tool once when the request goes out all the same', function (string $format, bool $stream, string $place): void {
    unwrittenExpect(unwrittenPlay($format, $stream, $place), false);
})->with($elsewhere);

it('runs an approved tool once and sends its result', function (string $format, bool $stream, string $place): void {
    unwrittenExpect(unwrittenPlay($format, $stream, $place), false);
})->with($clean);
