<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\OpenAI\Handlers\ChatCompletions\Stream as ChatCompletionsStream;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingStartEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// A reply the provider reported an error in is over: no tool call of it runs,
// nobody is asked about one, and of what comes after the error only usage
// counts. Azure, Qwen and Vertex act on a reply only when the provider said why
// it ended. Read from what ran, who was asked, what the app sees and what is sent.

/** The providers that send a call in pieces; `azure v1` reads its stream without the HTTP client. */
const STREAM_ERROR_PIECES = ['azure', 'azure v1', 'deepseek', 'qwen', 'xai', 'z', 'mistral', 'requesty', 'openai chat'];

/** The providers that send a call's arguments whole. */
const STREAM_ERROR_WHOLE = ['gemini', 'vertex'];

/** Serves the Azure v1 stream from memory; it never opens a connection. */
class StreamErrorAzureV1
{
    public $context;

    /** @var list<string> */
    public static array $bodies = [];

    /** @var list<string> */
    public static array $requests = [];

    private string $body = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            return false;
        }

        $this->body = self::$bodies[count(self::$requests)] ?? streamErrorBody('azure v1', [['text' => 'done'], ['finish' => 'stop']]);
        self::$requests[] = (string) stream_context_get_options($this->context)['http']['content'];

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

/** The error a provider reports in a stream. */
function streamErrorReported(string $provider): array
{
    return match ($provider) {
        'gemini', 'vertex' => ['code' => 503, 'message' => 'The server had an error', 'status' => 'UNAVAILABLE'],
        'qwen' => ['code' => 'InternalError', 'message' => 'The server had an error'],
        default => ['type' => 'server_error', 'code' => '500', 'message' => 'The server had an error'],
    };
}

/** How the app sees that error. */
function streamErrorShown(string $provider): string
{
    return (['gemini' => 'UNAVAILABLE', 'vertex' => 'UNAVAILABLE', 'qwen' => 'InternalError'][$provider] ?? 'server_error').': The server had an error';
}

/**
 * One chunk: `text`, `thinking`, `call` (whole, name, part), `piece` (a raw
 * piece of a call), `error` (true for the provider's usual one), `finish`,
 * `usage`, or `raw` (the chunk itself).
 */
function streamErrorChunk(string $provider, string $kind, mixed $value): string
{
    $line = fn (array $data): string => 'data: '.json_encode($data)."\n\n";

    if ($kind === 'raw') {
        return $line($value);
    }

    if ($kind === 'error') {
        $value = $value === true ? streamErrorReported($provider) : $value;

        return $line($provider === 'qwen' ? [...$value, 'request_id' => 'r'] : ['error' => $value]);
    }

    if (in_array($provider, STREAM_ERROR_WHOLE, true)) {
        $chunk = fn (array $part, ?string $finish = null): string => $line(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], ...($finish === null ? [] : ['finishReason' => $finish])]]]);

        return match ($kind) {
            'text' => $chunk(['text' => $value]),
            'thinking' => $chunk(['text' => $value, 'thought' => true]),
            'call' => $chunk(['functionCall' => ['name' => 'f', ...($value === 'whole' ? ['args' => ['q' => 'a']] : [])]]),
            'finish' => $chunk(['text' => ''], ['tool_calls' => 'STOP', 'stop' => 'STOP', 'length' => 'MAX_TOKENS', 'content_filter' => 'SAFETY', 'another' => 'OTHER'][$value]),
            'usage' => $line(['usageMetadata' => ['promptTokenCount' => $value[0], 'candidatesTokenCount' => $value[1]]]),
        };
    }

    $wrap = fn (array $delta, ?string $finish = null): string => $line($provider === 'qwen'
        ? ['output' => ['choices' => [['message' => $delta, 'finish_reason' => $finish]]], 'request_id' => 'r']
        : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]);

    return match ($kind) {
        'text' => $wrap(['content' => $value]),
        'thinking' => $wrap([$provider === 'requesty' ? 'reasoning' : 'reasoning_content' => $value]),
        'call' => $wrap(['tool_calls' => [['index' => 0, 'id' => 'call0000a', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => ['whole' => '{"q":"a"}', 'name' => '', 'part' => '{"q":"a'][$value]]]]]),
        'piece' => $wrap(['tool_calls' => [['index' => 0, ...$value]]]),
        'finish' => $wrap([], $value),
        'usage' => $line($provider === 'qwen'
            ? ['output' => ['choices' => []], 'usage' => ['input_tokens' => $value[0], 'output_tokens' => $value[1]], 'request_id' => 'r']
            : ['id' => 'c', 'model' => 'm', 'choices' => [], 'usage' => ['prompt_tokens' => $value[0], 'completion_tokens' => $value[1], 'total_tokens' => $value[0] + $value[1]]]),
    };
}

/** @param  list<array<string, mixed>>  $chunks  each with one kind and its value */
function streamErrorBody(string $provider, array $chunks): string
{
    return implode('', array_map(fn (array $chunk): string => streamErrorChunk($provider, (string) array_key_first($chunk), reset($chunk)), $chunks));
}

/**
 * Asks once, with `$chunks` as the reply; every further reply is the text "done".
 *
 * @param  list<array<string, mixed>>  $chunks
 * @return array{seen: array<string, mixed>, open: int, ends: int, usage: ?string, next: array{text: bool, call: bool, thrown: ?string}|null}
 */
function streamErrorPlay(string $provider, array $chunks, bool $approval = false, bool $next = false): array
{
    $v1 = $provider === 'azure v1';

    foreach (['azure', 'deepseek', 'qwen', 'xai', 'z', 'mistral', 'requesty', 'gemini', 'openai'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', 'chat_completions');

    config()->set('prism.providers.azure.url', $v1 ? 'https://offline.invalid/openai/v1' : 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');

    $requests = new ArrayObject;
    StreamErrorAzureV1::$bodies = [streamErrorBody($provider, $chunks)];
    StreamErrorAzureV1::$requests = [];
    Http::fake(function ($request) use ($requests, $provider, $chunks) {
        $requests[] = $request->body();

        return Http::response(streamErrorBody($provider, count($requests) === 1 ? $chunks : [['text' => 'done'], ['finish' => 'stop']]), 200, ['Content-Type' => 'text/event-stream']);
    });

    $ran = new ArrayObject;
    $tool = Tool::as('f')->for('d')->withStringParameter('q', 'q', required: false)
        ->using(function (string $q = '-') use ($ran): string {
            $ran[] = "f({$q})";

            return 'ok';
        });
    $tool = $approval ? $tool->requiresApproval() : $tool;
    $ask = function (array $messages) use ($provider, $tool, $v1): array {
        $events = [];
        $thrown = null;

        if ($v1) {
            stream_wrapper_unregister('https');
            stream_wrapper_register('https', StreamErrorAzureV1::class);
        }

        try {
            foreach (Prism::text()->using(['azure v1' => 'azure', 'openai chat' => 'openai'][$provider] ?? $provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asStream() as $event) {
                $events[] = $event;
            }
        } catch (Throwable $exception) {
            $thrown = class_basename($exception);
        } finally {
            if ($v1) {
                stream_wrapper_restore('https');
            }
        }

        return [$events, $thrown];
    };
    $sent = fn (): array => $v1 ? StreamErrorAzureV1::$requests : $requests->getArrayCopy();

    [$events, $thrown] = $ask([new UserMessage('go')]);
    $of = fn (string ...$classes): array => array_values(array_filter($events, fn (object $event): bool => in_array($event::class, $classes, true)));
    $end = $of(StreamEndEvent::class)[0] ?? null;
    $seen = [
        'ran' => $ran->getArrayCopy(),
        'asked' => array_map(fn (ToolApprovalRequestEvent $event): string => 'f('.($event->toolCall->arguments()['q'] ?? '-').')', $of(ToolApprovalRequestEvent::class)),
        'errors' => array_map(fn (ErrorEvent $event): string => "{$event->errorType}: {$event->message}", $of(ErrorEvent::class)),
        'finish' => $end?->finishReason->name,
        'sent' => count($sent()),
        'thrown' => $thrown,
        'text' => implode('', array_map(fn (TextDeltaEvent $event): string => $event->delta, $of(TextDeltaEvent::class))),
    ];
    $after = null;

    if ($next) {
        [, $thrown] = $ask([new UserMessage('go'), ...StreamedMessages::fromEvents($events)->all(), new UserMessage('and now')]);
        $request = count($sent()) > $seen['sent'] ? $sent()[$seen['sent']] : '';
        $after = [
            'text' => str_contains($request, 'Hello'),
            'call' => str_contains($request, '"tool_calls"') || str_contains($request, '"functionCall"'),
            'thrown' => $thrown,
        ];
    }

    return [
        'seen' => $seen,
        // Starts without their complete.
        'open' => count($of(TextStartEvent::class, ThinkingStartEvent::class)) - count($of(TextCompleteEvent::class, ThinkingCompleteEvent::class)),
        'ends' => count($of(StreamEndEvent::class)),
        'usage' => $end?->usage === null ? null : "{$end->usage->promptTokens}/{$end->usage->completionTokens}",
        'next' => $after,
    ];
}

/** @return array<string, mixed> what an app sees of a reply nothing was done with */
function streamErrorStopped(string $error, string $text = ''): array
{
    return ['ran' => [], 'asked' => [], 'errors' => [$error], 'finish' => 'Error', 'sent' => 1, 'thrown' => null, 'text' => $text];
}

/** @return array<string, mixed> what an app sees of a reply whose call `f($q)` ran, or was asked about */
function streamErrorActed(bool $approval, string $q = 'a', string $text = ''): array
{
    return $approval
        ? ['ran' => [], 'asked' => ["f({$q})"], 'errors' => [], 'finish' => 'ToolCalls', 'sent' => 1, 'thrown' => null, 'text' => $text]
        : ['ran' => ["f({$q})"], 'asked' => [], 'errors' => [], 'finish' => 'Stop', 'sent' => 2, 'thrown' => null, 'text' => $text.'done'];
}

/** The first line of a failure is what was seen. */
function streamErrorExpect(array $seen, array $expected): void
{
    expect($seen)->toBe($expected, (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
}

$approvals = ['runs by itself' => [false], 'needs approval' => [true]];
$arrivals = [];

foreach ([...STREAM_ERROR_PIECES, ...STREAM_ERROR_WHOLE] as $provider) {
    foreach (in_array($provider, STREAM_ERROR_WHOLE, true) ? ['whole', 'name'] : ['whole', 'name', 'part'] as $arrived) {
        $arrivals["{$provider}, {$arrived}"] = [$provider, $arrived];
    }
}

it('acts on nothing once the provider reported an error', function (string $provider, string $arrived, array $rest, bool $approval): void {
    streamErrorExpect(streamErrorPlay($provider, [['call' => $arrived], ['error' => true], ...$rest], $approval)['seen'], streamErrorStopped(streamErrorShown($provider)));
})->with($arrivals)->with([
    'the stream ends' => [[]],
    'a finish follows' => [[['finish' => 'tool_calls']]],
])->with($approvals);

it('acts on the same reply without the error', function (string $provider, string $arrived, bool $approval): void {
    streamErrorExpect(streamErrorPlay($provider, [['call' => $arrived], ['finish' => 'tool_calls']], $approval)['seen'], $arrived === 'part'
        // Arguments that cannot be read: the model is told so.
        ? ['ran' => [], 'asked' => [], 'errors' => [], 'finish' => 'Stop', 'sent' => 2, 'thrown' => null, 'text' => 'done']
        : streamErrorActed($approval, $arrived === 'whole' ? 'a' : '-'));
})->with($arrivals)->with($approvals);

const STREAM_ERROR_FINISH_NEEDED = ['azure' => 'Azure', 'azure v1' => 'Azure', 'qwen' => 'Qwen', 'vertex' => 'Vertex'];

it('acts on nothing when the stream ends without a finish', function (string $provider, string $arrived, bool $approval): void {
    streamErrorExpect(
        streamErrorPlay($provider, [['text' => 'Hello'], ['call' => $arrived]], $approval)['seen'],
        streamErrorStopped('incomplete_stream: The stream ended before '.STREAM_ERROR_FINISH_NEEDED[$provider].' finished the message.', 'Hello'),
    );
})->with(array_keys(STREAM_ERROR_FINISH_NEEDED))->with(['whole', 'name'])->with($approvals);

it('reports a stream that ends without a finish and keeps its text', function (string $provider, array $chunks, string $text): void {
    streamErrorExpect(
        streamErrorPlay($provider, $chunks)['seen'],
        streamErrorStopped('incomplete_stream: The stream ended before '.STREAM_ERROR_FINISH_NEEDED[$provider].' finished the message.', $text),
    );
})->with([
    'azure, text' => ['azure', [['text' => 'Hello']], 'Hello'],
    'azure v1, text' => ['azure v1', [['text' => 'Hello']], 'Hello'],
    'qwen, text' => ['qwen', [['text' => 'Hello']], 'Hello'],
    'vertex, text' => ['vertex', [['text' => 'Hello']], 'Hello'],
    'qwen, nothing' => ['qwen', [], ''],
    'vertex, nothing' => ['vertex', [], ''],
]);

it('asks azure again when a stream holds nothing at all', function (): void {
    streamErrorExpect(streamErrorPlay('azure', [])['seen'], ['ran' => [], 'asked' => [], 'errors' => [], 'finish' => 'Stop', 'sent' => 2, 'thrown' => null, 'text' => 'done']);
});

it('leaves the calls of a reply that was cut off', function (string $provider, string $finish, bool $approval): void {
    streamErrorExpect(
        streamErrorPlay($provider, [['text' => 'Hello'], ['call' => 'whole'], ['finish' => $finish]], $approval)['seen'],
        ['ran' => [], 'asked' => [], 'errors' => [], 'finish' => ['length' => 'Length', 'content_filter' => 'ContentFilter', 'another' => $provider === 'vertex' ? 'Other' : 'Unknown'][$finish], 'sent' => 1, 'thrown' => null, 'text' => 'Hello'],
    );
})->with(array_keys(STREAM_ERROR_FINISH_NEEDED))->with(['length', 'content_filter', 'another'])->with($approvals);

it('acts on the calls of a reply that ended', function (string $provider, string $finish, bool $approval): void {
    streamErrorExpect(streamErrorPlay($provider, [['text' => 'Hello'], ['call' => 'whole'], ['finish' => $finish]], $approval)['seen'], streamErrorActed($approval, text: 'Hello'));
})->with(array_keys(STREAM_ERROR_FINISH_NEEDED))->with(['tool_calls', 'stop'])->with($approvals);

it('keeps the text of a failed reply, and the chat goes on without its call', function (string $provider, array $end, string $error): void {
    $played = streamErrorPlay($provider, [['text' => 'Hello'], ['call' => 'whole'], ...$end], next: true);

    streamErrorExpect(
        ['seen' => $played['seen'], 'open' => $played['open'], 'next' => $played['next']],
        ['seen' => streamErrorStopped($error, 'Hello'), 'open' => 0, 'next' => ['text' => true, 'call' => false, 'thrown' => null]],
    );
})->with(function () {
    foreach ([...STREAM_ERROR_PIECES, ...STREAM_ERROR_WHOLE] as $provider) {
        yield "{$provider}, an error" => [$provider, [['error' => true]], streamErrorShown($provider)];
    }

    foreach (STREAM_ERROR_FINISH_NEEDED as $provider => $name) {
        yield "{$provider}, no finish" => [$provider, [], "incomplete_stream: The stream ended before {$name} finished the message."];
    }
});

it('closes the thinking a failed reply left open', function (string $provider): void {
    $played = streamErrorPlay($provider, [['thinking' => 'Hm'], ['error' => true]]);

    streamErrorExpect(['seen' => $played['seen'], 'open' => $played['open']], ['seen' => streamErrorStopped(streamErrorShown($provider)), 'open' => 0]);
})->with(['qwen', 'requesty', 'vertex']);

it('counts the usage that comes after an error', function (string $provider): void {
    $played = streamErrorPlay($provider, [['call' => 'whole'], ['error' => true], ['usage' => [7, 3]]]);

    streamErrorExpect(['seen' => $played['seen'], 'usage' => $played['usage']], ['seen' => streamErrorStopped(streamErrorShown($provider)), 'usage' => '7/3']);
})->with([...STREAM_ERROR_PIECES, ...STREAM_ERROR_WHOLE]);

it('reads the forms an error comes in', function (string $provider, mixed $error, string $shown): void {
    streamErrorExpect(streamErrorPlay($provider, [['call' => 'whole'], ['error' => $error]])['seen'], streamErrorStopped($shown));
})->with([
    'z, a code without a type' => ['z', ['type' => null, 'code' => 500, 'message' => 'Down'], '500: Down'],
    'azure, a code without a type' => ['azure', ['type' => null, 'code' => 'server_error', 'message' => 'Down'], 'server_error: Down'],
    'deepseek, a text' => ['deepseek', 'Overloaded', 'unknown_error: Overloaded'],
    'openai chat, a code without a type' => ['openai chat', ['type' => null, 'code' => 500, 'message' => 'Down'], '500: Down'],
    'openai chat, a text' => ['openai chat', 'Overloaded', 'unknown_error: Overloaded'],
    'xai, an empty object' => ['xai', new stdClass, 'unknown_error: No error message provided'],
]);

it('throws the rate limit it is told of in the stream', function (string $provider, array $error): void {
    streamErrorExpect(
        streamErrorPlay($provider, [['call' => 'whole'], ['error' => $error]])['seen'],
        ['ran' => [], 'asked' => [], 'errors' => [], 'finish' => null, 'sent' => 1, 'thrown' => 'PrismRateLimitedException', 'text' => ''],
    );
})->with([
    'azure, the code' => ['azure', ['type' => null, 'code' => '429', 'message' => 'Slow down']],
    'gemini, the code' => ['gemini', ['code' => 429, 'message' => 'Slow down', 'status' => 'RESOURCE_EXHAUSTED']],
    'openai chat, the code' => ['openai chat', ['type' => null, 'code' => '429', 'message' => 'Slow down']],
    'openai chat, the type' => ['openai chat', ['type' => 'rate_limit_exceeded', 'message' => 'Slow down']],
    'deepseek, the type' => ['deepseek', ['type' => 'rate_limit_exceeded', 'message' => 'Slow down']],
]);

it('takes an empty error for none', function (string $provider, mixed $error): void {
    streamErrorExpect(streamErrorPlay($provider, [['call' => 'whole'], ['error' => $error], ['finish' => 'tool_calls']])['seen'], streamErrorActed(false));
})->with([
    'deepseek, null' => ['deepseek', null],
    'deepseek, false' => ['deepseek', false],
    'deepseek, no text' => ['deepseek', ''],
    'openai chat, null' => ['openai chat', null],
    'openai chat, false' => ['openai chat', false],
    'openai chat, no text' => ['openai chat', ''],
    'azure, null' => ['azure', null],
    'azure, no text' => ['azure', ''],
]);

it('keeps the name of a call when a later piece has an empty one', function (string $provider): void {
    streamErrorExpect(streamErrorPlay($provider, [
        ['piece' => ['id' => 'call0000a', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '{"q":']]],
        ['piece' => ['function' => ['name' => '', 'arguments' => '"a"}']]],
        ['finish' => 'tool_calls'],
    ])['seen'], streamErrorActed(false));
})->with(STREAM_ERROR_PIECES);

it('ends with Error when the error is the first thing the server sends', function (array $rest): void {
    $played = streamErrorPlay('openai chat', [['error' => true], ...$rest]);

    streamErrorExpect(['seen' => $played['seen'], 'ends' => $played['ends']], ['seen' => streamErrorStopped(streamErrorShown('openai chat')), 'ends' => 1]);
})->with([
    'the stream ends' => [[]],
    'the server goes on' => [[['text' => 'Hello'], ['finish' => 'stop']]],
]);

it('counts usage once when it comes with the error and again after it', function (): void {
    $played = streamErrorPlay('openai chat', [
        ['text' => 'Hello'],
        ['raw' => ['error' => streamErrorReported('openai chat'), 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]]],
        ['usage' => [7, 3]],
    ]);

    streamErrorExpect(['seen' => $played['seen'], 'usage' => $played['usage']], ['seen' => streamErrorStopped(streamErrorShown('openai chat'), 'Hello'), 'usage' => '7/3']);
});

it('reports the error and throws the refusal when the server refused before it', function (array $rest): void {
    streamErrorExpect(
        streamErrorPlay('openai chat', [['raw' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['refusal' => 'No.'], 'finish_reason' => null]]]], ['error' => true], ...$rest])['seen'],
        ['ran' => [], 'asked' => [], 'errors' => [streamErrorShown('openai chat')], 'finish' => null, 'sent' => 1, 'thrown' => 'PrismRefusalException', 'text' => ''],
    );
})->with([
    'the stream ends' => [[]],
    'a finish follows' => [[['finish' => 'stop']]],
]);

it('ends with Error when an app handles the error itself and sends no event', function (): void {
    $sent = $ran = 0;
    Http::fake(function () use (&$sent) {
        return Http::response(streamErrorBody('openai chat', ++$sent === 1 ? [['call' => 'whole'], ['error' => true], ['finish' => 'tool_calls']] : [['text' => 'done'], ['finish' => 'stop']]), 200, ['Content-Type' => 'text/event-stream']);
    });
    $handler = new class(Http::baseUrl('https://example.com/v1')) extends ChatCompletionsStream
    {
        public int $handled = 0;

        protected function handleErrors(array $data, Request $request): Generator
        {
            $this->handled++;

            yield from [];
        }
    };
    $tool = Tool::as('f')->for('d')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'ok';
    });
    $ends = $errors = [];

    foreach ($handler->handle(Prism::text()->using('openai', 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->toRequest()) as $event) {
        if ($event instanceof StreamEndEvent) {
            $ends[] = $event->finishReason->name;
        }

        if ($event instanceof ErrorEvent) {
            $errors[] = $event->errorType;
        }
    }

    streamErrorExpect(['handled' => $handler->handled, 'ran' => $ran, 'errors' => $errors, 'ends' => $ends, 'sent' => $sent], ['handled' => 1, 'ran' => 0, 'errors' => [], 'ends' => ['Error'], 'sent' => 1]);
});
