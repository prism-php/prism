<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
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

// A request is JSON, which cannot hold text that is not UTF-8. A tool result
// with such text is replaced by a sentence that says so, the request goes out,
// and the conversation can go on. Read from what ran and from what was sent.

const UNWRITABLE_TEXT = 'The tool ran, but its result could not be written as JSON, so it is not shown. Running it again may repeat what it did.';

/** Serves the Azure v1 stream from memory; it never opens a connection. */
class UnwritableAzureV1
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

/** A whole reply: a call of `look`, or the text of a final answer. */
function unwritableReply(string $format, bool $call): array
{
    $text = '{"answer":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    return match ($format) {
        'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage, 'stop_reason' => $call ? 'tool_use' : 'end_turn',
            'content' => [$call ? ['type' => 'tool_use', 'id' => 'call_1', 'name' => 'look', 'input' => ['q' => 'a']] : ['type' => 'text', 'text' => $text]]],
        'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [$call
            ? ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'look', 'arguments' => '{"q":"a"}', 'status' => 'completed']
            : ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]]],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [$call ? ['functionCall' => ['name' => 'look', 'args' => ['q' => 'a']]] : ['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        default => ['id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1], 'choices' => [['index' => 0, 'finish_reason' => $call ? 'tool_calls' : 'stop', 'message' => $call
            ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{"q":"a"}']]]]
            : ['role' => 'assistant', 'content' => $text]]]],
    };
}

/** The same reply as a stream. */
function unwritableStream(string $format, bool $call): string
{
    $whole = unwritableReply($format, $call);
    $line = fn (array $data): string => (isset($data['type']) ? "event: {$data['type']}\n" : '').'data: '.json_encode($data)."\n\n";

    if ($format === 'gemini') {
        return $line($whole);
    }

    if ($format === 'anthropic') {
        $block = $whole['content'][0];

        return implode('', array_map($line, [
            ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $call ? [...$block, 'input' => (object) []] : ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $call ? ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}'] : ['type' => 'text_delta', 'text' => $block['text']]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $whole['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]));
    }

    if ($format === 'responses') {
        $item = $whole['output'][0];

        return implode('', array_map($line, [
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => $call ? [...$item, 'arguments' => '', 'status' => 'in_progress'] : [...$item, 'content' => [], 'status' => 'in_progress']],
            $call
                ? ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{"q":"a"}']
                : ['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'item_id' => 'msg_1', 'delta' => $item['content'][0]['text']],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => $whole],
        ]));
    }

    $message = $whole['choices'][0]['message'];
    $chunk = fn (array $delta, ?string $finish): string => $line(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]);

    return $chunk($call ? ['tool_calls' => [['index' => 0, ...$message['tool_calls'][0]]]] : ['content' => $message['content']], null)
        .$chunk([], $whole['choices'][0]['finish_reason'])."data: [DONE]\n\n";
}

/** What the model reads as the result of the call, or null when the request holds none. */
function unwritableRead(string $format, string $body): mixed
{
    $data = json_decode($body, true) ?? [];

    return match ($format) {
        'anthropic' => collect($data['messages'] ?? [])->pluck('content')->filter(fn (mixed $content): bool => is_array($content))->flatten(1)->firstWhere('type', 'tool_result')['content'] ?? null,
        'responses' => collect($data['input'] ?? [])->firstWhere('type', 'function_call_output')['output'] ?? null,
        'gemini' => (fn (mixed $content): mixed => is_string($content) ? json_decode($content, true) : $content)(collect($data['contents'] ?? [])->pluck('parts')->flatten(1)->pluck('functionResponse')->filter()->first()['response']['content'] ?? null),
        default => collect($data['messages'] ?? [])->firstWhere('role', 'tool')['content'] ?? null,
    };
}

/**
 * One call of a tool that returns `$result`, made by the model or approved by
 * a person, and then a second request with what the app holds.
 *
 * @return array{ran: int, thrown: ?string, sent: int, reads: mixed, stored: bool, later: array{ran: int, thrown: ?string, reads: mixed}|null}
 */
function unwritablePlay(string $format, string $way, bool $approved, string|Throwable $result): array
{
    $v1 = $format === 'azure v1';

    foreach (['openai', 'anthropic', 'gemini', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://offline.invalid/openai/v1');
    config()->set('prism.providers.azure.deployment_name', 'm');

    $sent = new ArrayObject;
    $calls = ! $approved;
    $answer = function (string $body) use ($sent, $calls, $format, $way): array|string {
        $sent[] = $body;
        $call = $calls && count($sent) === 1;

        return $way === 'stream' ? unwritableStream($format, $call) : unwritableReply($format, $call);
    };
    UnwritableAzureV1::$answer = $answer;
    Http::fake(fn ($request) => Http::response($answer($request->body()), 200, $way === 'stream' ? ['Content-Type' => 'text/event-stream'] : []));

    $ran = new ArrayObject;
    $tool = Tool::as('look')->for('l')->withStringParameter('q', 'q')->using(function (string $q) use ($ran, $result): string {
        $ran[] = $q;

        return $result instanceof Throwable ? throw $result : $result;
    });
    $tool = $approved ? $tool->requiresApproval() : $tool;
    $held = [];
    $ask = function (array $messages) use ($format, $way, $tool, $v1, &$held): ?string {
        $provider = ['anthropic' => 'anthropic', 'gemini' => 'gemini', 'azure v1' => 'azure'][$format] ?? 'openai';

        if ($v1) {
            stream_wrapper_unregister('https');
            stream_wrapper_register('https', UnwritableAzureV1::class);
        }

        try {
            if ($way === 'structured') {
                $last = Prism::structured()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages)
                    ->withSchema(new ObjectSchema('o', 'o', [new StringSchema('answer', 'a')], ['answer']))->asStructured()->steps->last();
                $held = [...$last->messages, new AssistantMessage($last->text)];
            } elseif ($way === 'stream') {
                $events = iterator_to_array(Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asStream(), false);
                $held = [...$messages, ...StreamedMessages::fromEvents($events)];
            } else {
                $held = Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asText()->messages->all();
            }
        } catch (Throwable $exception) {
            return class_basename($exception);
        } finally {
            if ($v1) {
                stream_wrapper_restore('https');
            }
        }

        return null;
    };

    $call = $format === 'responses' ? new ToolCall('fc_1', 'look', ['q' => 'a'], 'call_1') : new ToolCall('call_1', 'look', ['q' => 'a']);
    $thrown = $ask($approved ? [
        new UserMessage('go'),
        new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', $call->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ] : [new UserMessage('go')]);
    $seen = [
        'ran' => count($ran),
        'thrown' => $thrown,
        'sent' => count($sent),
        'reads' => unwritableRead($format, $sent[count($sent) - 1] ?? ''),
        'stored' => json_encode(array_map(fn (ToolResultMessage $message): array => $message->toArray(), array_values(array_filter($held, fn (object $message): bool => $message instanceof ToolResultMessage)))) !== false,
        'later' => null,
    ];

    if ($thrown === null) {
        $thrown = $ask([...$held, new UserMessage('and now')]);
        $seen['later'] = ['ran' => count($ran), 'thrown' => $thrown, 'reads' => unwritableRead($format, $sent[count($sent) - 1])];
    }

    return $seen;
}

/** The first line of a failure is what was seen. */
function unwritableExpect(array $seen, string $reads, bool $approved): void
{
    expect($seen)->toBe([
        'ran' => 1, 'thrown' => null, 'sent' => $approved ? 1 : 2, 'reads' => $reads, 'stored' => true,
        'later' => ['ran' => 1, 'thrown' => null, 'reads' => $reads],
    ], (string) json_encode($seen, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

$ways = [];

foreach (['text', 'structured', 'stream'] as $way) {
    // The OpenAI chat format runs no tools for a structured reply.
    foreach ($way === 'structured' ? ['anthropic', 'responses', 'gemini'] : ['anthropic', 'responses', 'chat', 'gemini'] as $format) {
        $ways["{$format}, {$way}"] = [$format, $way];
    }
}

$ways['azure v1, stream'] = ['azure v1', 'stream'];
$starts = ['asked for by the model' => [false], 'approved by a person' => [true]];

it('sends a sentence in place of a result that is not UTF-8', function (string $format, string $way, bool $approved): void {
    unwritableExpect(unwritablePlay($format, $way, $approved, "caf\xE9"), UNWRITABLE_TEXT, $approved);
})->with($ways)->with($starts);

it('sends a result that is UTF-8 as it is', function (string $format, string $way, bool $approved): void {
    unwritableExpect(unwritablePlay($format, $way, $approved, 'café'), 'café', $approved);
})->with($ways)->with($starts);

it('replaces only what cannot be written', function (string $result, string $reads): void {
    unwritableExpect(unwritablePlay('chat', 'text', false, $result), $reads, false);
})->with([
    'a character cut in the middle' => [substr('日本', 0, 4), UNWRITABLE_TEXT],
    'UTF-16' => ["\xFF\xFEa\x00", UNWRITABLE_TEXT],
    'a control character' => ["a\u{0000}b", "a\u{0000}b"],
    'the replacement character' => ["a\u{FFFD}", "a\u{FFFD}"],
    'nothing' => ['', ''],
]);

it('sends a sentence in place of an error text that is not UTF-8', function (string $format, string $way): void {
    unwritableExpect(unwritablePlay($format, $way, false, new RuntimeException("caf\xE9")), UNWRITABLE_TEXT, false);
})->with([['chat', 'text'], ['responses', 'structured'], ['chat', 'stream']]);
