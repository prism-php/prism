<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * An Azure stream that says nothing is asked for again: once as a stream, on
 * the address that is read through the HTTP client, and then once whole.
 */

/** An `https` transport in this process. It opens no connection and refuses any other address. */
class AzureEmptyStreamTransport
{
    /** @var resource|null */
    public $context;

    public static string $reply = '';

    public static int $opened = 0;

    public static bool $refuses = false;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Another address was asked for.');
        }

        self::$opened++;

        return ! self::$refuses;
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
 * @param  array<string, mixed>  $whole  the first choice of the reply without streaming
 * @param  list<string>  $seen  calls, results, error events and the end, in order
 * @return array{ran: list<string>, text: string, opened: int, sent: list<bool>, results: list<list<mixed>>}
 */
function azureEmptyStreamSend(bool $v1, string $event, bool $resumed = false, array $whole = [], array &$seen = []): array
{
    config()->set('prism.providers.azure.api_key', 'k');
    config()->set('prism.providers.azure.url', $v1 ? 'https://offline.invalid/openai/v1' : 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');

    if ($v1) {
        config()->set('prism.providers.azure.api_version', 'v1');
    }

    $sent = $results = $ran = [];
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use (&$sent, &$results, $event, $whole) {
        $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $sent[] = $stream = ($body['stream'] ?? false) === true;
        $results[] = array_values(array_column(array_filter($body['messages'], fn (array $message): bool => $message['role'] === 'tool'), 'content'));

        return $stream
            ? Http::response("data: {$event}\n\ndata: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream'])
            : Http::response(['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [[...['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'WHOLE'], 'finish_reason' => 'stop'], ...$whole]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $request = Prism::text()->using('azure', 'm')->withTools([$resumed ? $tool->requiresApproval() : $tool])->withMaxSteps(3);
    $request = $resumed ? $request->withMessages([
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'Bob'])], [], [new ToolApprovalRequest('apr_1', 'call_1')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]) : $request->withPrompt('GO');
    $text = '';
    AzureEmptyStreamTransport::$opened = 0;
    AzureEmptyStreamTransport::$reply = "data: {$event}\n\ndata: [DONE]\n\n";

    if ($v1) {
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', AzureEmptyStreamTransport::class);
    }

    // PHP warns of an address that cannot be opened. The warning is no error here.
    if (AzureEmptyStreamTransport::$refuses) {
        set_error_handler(fn (): bool => true, E_WARNING);
    }

    try {
        foreach ($request->asStream() as $received) {
            $text .= $received instanceof TextDeltaEvent ? $received->delta : '';
            $seen = [...$seen, ...match (true) {
                $received instanceof ToolCallEvent => ['call'],
                $received instanceof ToolResultEvent => [$received->toolResult->result],
                $received instanceof ErrorEvent => [$received->errorType],
                $received instanceof StreamEndEvent => [$received->finishReason->name],
                default => [],
            }];
        }
    } finally {
        if ($v1) {
            stream_wrapper_restore('https');
        }

        if (AzureEmptyStreamTransport::$refuses) {
            restore_error_handler();
        }
    }

    return ['ran' => $ran, 'text' => $text, 'opened' => AzureEmptyStreamTransport::$opened, 'sent' => $sent, 'results' => $results];
}

it('asks again a fixed number of times when the stream says nothing, and runs no call', function (bool $v1, array $sent, string $event): void {
    expect(azureEmptyStreamSend($v1, $event))->toBe(['ran' => [], 'text' => 'WHOLE', 'opened' => $v1 ? 1 : 0, 'sent' => $sent, 'results' => array_fill(0, count($sent), [])]);
})->with(['through the HTTP client' => [false, [true, true, false]], 'v1' => [true, [false]]])->with(['{}', '[]']);

it('runs an approved call once, before the first request, and sends its result each time', function (bool $v1, array $sent, string $event): void {
    expect(azureEmptyStreamSend($v1, $event, true))->toBe(['ran' => ['Bob'], 'text' => 'WHOLE', 'opened' => $v1 ? 1 : 0, 'sent' => $sent, 'results' => array_fill(0, count($sent), ['PAID Bob'])]);
})->with(['through the HTTP client' => [false, [true, true, false]], 'v1' => [true, [false]]])->with(['{}', '[]']);

dataset('azure ways to a whole reply', [
    'through the HTTP client' => [false, false, 3, []],
    'v1' => [true, false, 1, []],
    'v1, the stream cannot be opened' => [true, true, 1, ['azure_v1_stream_open_failed']],
]);

dataset('azure whole replies with a call', [
    'a call' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Eve"}']]]], 'finish_reason' => 'tool_calls'], ''],
    'a call beside a text' => [['message' => ['role' => 'assistant', 'content' => 'WHOLE', 'tool_calls' => [['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Eve"}']]]], 'finish_reason' => 'stop'], 'WHOLE'],
    'only the finish reason' => [['message' => ['role' => 'assistant', 'content' => null], 'finish_reason' => 'tool_calls'], ''],
]);

it('reports a call in a reply without streaming, runs nothing and ends in an error', function (bool $v1, bool $refuses, int $requests, array $before, array $whole, string $text, bool $resumed): void {
    AzureEmptyStreamTransport::$refuses = $refuses;
    $seen = [];

    try {
        $sent = azureEmptyStreamSend($v1, '{}', $resumed, $whole, $seen);
    } finally {
        AzureEmptyStreamTransport::$refuses = false;
    }

    $results = $resumed ? ['PAID Bob'] : [];

    expect([$sent['ran'], $sent['text'], $sent['results'], $seen])
        ->toBe([$resumed ? ['Bob'] : [], $text, array_fill(0, $requests, $results), [...$results, ...$before, 'unread_tool_call', 'Error']]);
})->with('azure ways to a whole reply')->with('azure whole replies with a call')->with(['a new message' => [false], 'an approved call that ran first' => [true]]);

it('ends a reply without streaming and without a call as it says', function (bool $v1, bool $refuses, int $requests, array $before, mixed $calls): void {
    AzureEmptyStreamTransport::$refuses = $refuses;
    $seen = [];

    try {
        $sent = azureEmptyStreamSend($v1, '{}', false, ['message' => ['role' => 'assistant', 'content' => 'WHOLE', 'tool_calls' => $calls]], $seen);
    } finally {
        AzureEmptyStreamTransport::$refuses = false;
    }

    expect([$sent['ran'], $sent['text'], count($sent['sent']), $seen])->toBe([[], 'WHOLE', $requests, [...$before, 'Stop']]);
})->with('azure ways to a whole reply')->with(['null' => [null], 'an empty list' => [[]]]);
