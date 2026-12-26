<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Tool as PrismTool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A provider can state one streamed call more than once. The call event, the
 * question a person answers, the stored call, the call that runs and the call
 * the next request carries are then all the same call, or the stream fails
 * before anyone is asked and before anything runs.
 *
 * Every row reads what left the process or was handed to the application: the
 * question as shown, the messages as stored, the input the tool received, and
 * the bodies of the requests. None reads the handler's state.
 */

/** @param list<array<string, mixed>> $events */
function oneCallEvents(array $events): string
{
    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event, JSON_UNESCAPED_SLASHES)."\n\n", $events));
}

/**
 * The parts of a Responses stream a shape states: the pieces, the finished arguments, the finished item and the item in the completed
 * response. Null leaves the finished arguments out; for an item, `'-'` leaves its arguments out and null sends null. A shape can also
 * change fields of the finished item and of the item in the completed response; the name `(other)` is the other tool of the row.
 *
 * @return array<string, array{0: list<string>, 1: ?string, 2: ?string, 3: ?string, 4: ?string, 5?: array<string, string>, 6?: array<string, string>}> pieces, finished arguments, finished item, completed response, the input everyone sees (null: the stream fails), fields the finished item changes, fields the completed response changes
 */
function oneCallResponsesShapes(): array
{
    $bob = '{"to":"Bob"}';
    $cat = '{"to":"Cat"}';
    $pieces = ['{"to":', '"Bob"}'];

    return [
        'the same bytes everywhere' => [$pieces, $bob, $bob, $bob, $bob],
        'finished item without arguments' => [$pieces, null, '-', '-', $bob],
        'finished item with null arguments' => [$pieces, null, null, null, $bob],
        'finished item with empty text' => [$pieces, null, '', '', $bob],
        'finished item with the same value in other spacing' => [$pieces, null, '{ "to" : "Bob" }', '{ "to" : "Bob" }', $bob],
        'finished item with another value' => [$pieces, null, $cat, $cat, null],
        'finished item with an empty object' => [$pieces, null, '{}', '{}', null],
        'finished item with text that is not JSON' => [$pieces, null, '{"to":', '{"to":', null],
        'no pieces, finished item only' => [[], null, $bob, $bob, $bob],
        'no pieces, finished item without arguments' => [[], null, '-', '-', '{}'],
        'no pieces, finished item with null arguments' => [[], null, null, null, '{}'],
        'no pieces, finished item with empty text' => [[], null, '', '', '{}'],
        'no pieces, finished arguments and finished item differ' => [[], $bob, $cat, $cat, null],
        'finished arguments differ' => [$pieces, $cat, $bob, $bob, null],
        'finished item differs' => [$pieces, $bob, $cat, $bob, null],
        'completed response differs' => [$pieces, $bob, $bob, $cat, null],
        'finished item names another tool' => [$pieces, $bob, $bob, $bob, null, ['name' => '(other)'], ['name' => '(other)']],
        'completed response names another tool' => [$pieces, $bob, $bob, $bob, null, [], ['name' => '(other)']],
        'finished item has another call id' => [$pieces, $bob, $bob, $bob, null, ['call_id' => 'call_b'], ['call_id' => 'call_b']],
        'completed response has another call id' => [$pieces, $bob, $bob, $bob, null, [], ['call_id' => 'call_b']],
    ];
}

function oneCallResponses(string $tool, string $shape): string
{
    $stated = oneCallResponsesShapes()[$shape];
    [$pieces, $finished, $itemArguments, $completedArguments] = $stated;
    $other = $tool === 'pay' ? 'mail' : 'pay';
    $item = fn (?string $arguments, array $changes = []): array => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_a', 'status' => 'completed', 'name' => $tool, ...($arguments === '-' ? [] : ['arguments' => $arguments]), ...str_replace('(other)', $other, $changes)];
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];

    return oneCallEvents([
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item(''), 'status' => 'in_progress']],
        ...array_map(fn (string $piece): array => ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => $piece], $pieces),
        ...($finished === null ? [] : [['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => $finished]]),
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item($itemArguments, $stated[5] ?? [])],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$item($completedArguments, $stated[6] ?? [])], 'usage' => $usage]],
    ]);
}

/** @return array<string, array{0: list<array{0: ?string, 1: string, 2: string, 3: bool, 4?: string}>, 1: ?string}> starts at index 0 (id, tool, input, closed, more input once closed), the input everyone sees (null: the stream fails) */
function oneCallAnthropicShapes(): array
{
    $bob = '{"to":"Bob"}';
    $cat = '{"to":"Cat"}';

    return [
        'one start' => [[['toolu_a', 'pay', $bob, true]], $bob],
        'one start without an id' => [[[null, 'pay', $bob, true]], $bob],
        'a second start with the id, another input, left open' => [[['toolu_a', 'pay', $bob, true], ['toolu_a', 'pay', $cat, false]], null],
        'a second start with the id, another input, closed' => [[['toolu_a', 'pay', $bob, true], ['toolu_a', 'pay', $cat, true]], null],
        'a second start with the id, another tool, left open' => [[['toolu_a', 'mail', $bob, true], ['toolu_a', 'pay', $cat, false]], null],
        'a second start with the id, a tool that runs by itself, left open' => [[['toolu_a', 'pay', $bob, true], ['toolu_a', 'mail', $cat, false]], null],
        'a second start with another id, left open' => [[['toolu_a', 'pay', $bob, true], ['toolu_b', 'pay', $cat, false]], null],
        'a second start with another id, closed' => [[['toolu_a', 'pay', $bob, true], ['toolu_b', 'pay', $cat, true]], null],
        'more input after the block closed' => [[['toolu_a', 'pay', $bob, true, ' ']], null],
    ];
}

/** @return array<string, array{0: list<array<string, mixed>>, 1: ?string}> the events of the content blocks, the input everyone sees (null: the stream fails) */
function oneCallAnthropicBlocks(): array
{
    $bob = '{"to":"Bob"}';
    $cat = '{"to":"Cat"}';
    $start = fn (int $index, string $id, string $tool, mixed $input = []): array => ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => $tool, 'input' => $input === [] ? (object) [] : $input]];
    $input = fn (int $index, string $json): array => ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $json]];
    $stop = fn (int $index): array => ['type' => 'content_block_stop', 'index' => $index];

    return [
        'a call left open' => [[$start(0, 'toolu_a', 'pay'), $input(0, $bob)], null],
        'a call started while another is open' => [[$start(0, 'toolu_a', 'pay'), $input(0, $bob), $start(1, 'toolu_b', 'mail'), $input(1, $cat), $stop(1), $stop(0)], null],
        'input for another block' => [[$start(0, 'toolu_a', 'pay'), $input(1, $bob), $stop(0)], null],
        'text inside a call' => [[$start(0, 'toolu_a', 'pay'), $input(0, $bob), ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'x']], $stop(0)], null],
        'a call closed at another index' => [[$start(0, 'toolu_a', 'pay'), $input(0, $bob), $stop(1)], null],
        'input given whole at the start' => [[$start(0, 'toolu_a', 'pay', ['to' => 'Bob']), $stop(0)], $bob],
        'the same input at start and in pieces' => [[$start(0, 'toolu_a', 'pay', ['to' => 'Bob']), $input(0, '{"to":'), $input(0, ' "Bob"}'), $stop(0)], $bob],
        'other input at start than in pieces' => [[$start(0, 'toolu_a', 'pay', ['to' => 'Bob']), $input(0, $cat), $stop(0)], null],
        'the same start twice' => [[$start(0, 'toolu_a', 'pay'), $start(0, 'toolu_a', 'pay'), $input(0, $bob), $stop(0)], null],
    ];
}

function oneCallAnthropic(string $shape): string
{
    $events = [['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]]];
    $events = [...$events, ...oneCallAnthropicBlocks()[$shape][0] ?? []];
    foreach (oneCallAnthropicShapes()[$shape][0] ?? [] as $start) {
        [$id, $tool, $input, $closed] = $start;
        $events[] = ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', ...($id === null ? [] : ['id' => $id]), 'name' => $tool, 'input' => (object) []]];
        $events[] = ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $input]];
        if ($closed) {
            $events[] = ['type' => 'content_block_stop', 'index' => 0];
        }
        if (isset($start[4])) {
            $events[] = ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $start[4]]];
        }
    }

    return oneCallEvents([...$events, ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
}

/** The formats read here in the Chat Completions form. */
const ONE_CALL_CHAT = ['openai chat', 'groq'];

/** @param list<array<string, mixed>> $deltas */
function oneCallChatChunks(array $deltas, string $finish): string
{
    $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]]], JSON_UNESCAPED_SLASHES)."\n\n";

    return implode('', array_map(fn (array $delta): string => $chunk($delta, null), $deltas)).$chunk([], $finish)."data: [DONE]\n\n";
}

/** @param list<string> $copies the arguments of each copy of the one call, each copy whole and in a chunk of its own */
function oneCallChat(string $tool, array $copies, bool $indexed): string
{
    return oneCallChatChunks(array_map(fn (string $arguments): array => ['tool_calls' => [[...($indexed ? ['index' => 0] : []), 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => $arguments]]]], $copies), 'tool_calls');
}

function oneCallFinalReply(string $format): string
{
    $message = ['type' => 'message', 'id' => 'msg_2', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]];

    if (in_array($format, ONE_CALL_CHAT, true)) {
        return oneCallChatChunks([['content' => 'done']], 'stop');
    }

    return $format === 'responses'
        ? oneCallEvents([
            ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_2', 'output_index' => 0, 'content_index' => 0, 'delta' => 'done'],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_2', 'model' => 'm', 'status' => 'completed', 'output' => [$message], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ])
        : oneCallEvents([
            ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]);
}

/** A call as `tool({"to":"Bob"})#id`, whichever way its arguments are held. */
function oneCallText(string $name, mixed $arguments, string $id): string
{
    $value = is_string($arguments) ? json_decode($arguments === '' ? '{}' : $arguments) : $arguments;

    return "{$name}(".($value === null ? 'unreadable: '.json_encode($arguments) : json_encode((object) $value)).")#{$id}";
}

/**
 * The calls one request carries, as the provider would read them.
 *
 * @return list<string>
 */
function oneCallSent(string $format, string $body): array
{
    $request = json_decode($body);
    $calls = [];

    if ($format === 'responses') {
        foreach ($request->input as $item) {
            if (($item->type ?? null) === 'function_call') {
                $calls[] = "{$item->name}({$item->arguments})";
            }
        }

        return array_map(fn (string $call): string => str_replace(' ', '', $call), $calls);
    }

    foreach ($request->messages as $message) {
        foreach ($message->tool_calls ?? [] as $call) {
            $calls[] = "{$call->function->name}({$call->function->arguments})";
        }
        foreach (is_array($message->content ?? null) ? $message->content : [] as $block) {
            if ($block->type === 'tool_use') {
                $calls[] = "{$block->name}(".json_encode($block->input).')';
            }
        }
    }

    return $calls;
}

/**
 * Sends the reply `$wire`, answers yes to every question, and resumes.
 *
 * @return array{told: list<string>, asked: list<string>, stored: list<string>, ran: list<string>, sent: list<string>, requests: int, failed: ?string}
 */
function oneCallTurn(string $format, string $wire, string $way, bool $stopAtTheCall = false): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'openai chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.groq.api_key', 'k');
    $provider = in_array($format, ['responses', 'openai chat'], true) ? 'openai' : $format;

    $bodies = [];
    $ran = [];
    Http::fake(function ($request) use (&$bodies, $wire, $format) {
        $bodies[] = $request->body();

        return Http::response(count($bodies) === 1 ? $wire : oneCallFinalReply($format), 200, ['Content-Type' => 'text/event-stream']);
    });

    $tool = function (string $name) use (&$ran): PrismTool {
        return Tool::as($name)->for('t')->withStringParameter('to', 't', required: false)->withNumberParameter('n', 't', required: false)->using(function (string $to = '(none)', int|float $n = 0) use (&$ran, $name): string {
            $ran[] = "{$name}({$to})";

            return 'ok';
        });
    };
    $ask = fn (array $messages) => Prism::text()->using($provider, 'm')->withTools([$tool('pay')->requiresApproval(), $tool('mail')])->withMaxSteps(3)->withMessages($messages);

    $events = [];
    $payload = '';
    $failed = null;
    $code = fn (Throwable $e): string => $e instanceof PrismException ? (string) $e->code() : $e::class;
    $question = [new UserMessage('go')];

    if (in_array($way, ['event stream response', 'data stream response'], true)) {
        $keep = function ($request, $all) use (&$events): void {
            $events = $all->all();
        };
        $level = ob_get_level();
        ob_start(function (string $bytes) use (&$payload): string {
            $payload .= $bytes;

            return '';
        });
        try {
            ($way === 'event stream response' ? $ask($question)->asEventStreamResponse($keep) : $ask($question)->asDataStreamResponse($keep))->sendContent();
        } catch (Throwable $e) {
            $failed = $code($e);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    } else {
        try {
            foreach ($ask($question)->asStream() as $event) {
                $events[] = $event;
                if ($stopAtTheCall && $event instanceof ToolCallEvent) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $failed = $code($e);
        }
    }

    // What the person is shown: the payload sent to the browser, or the event handed to the application.
    $asked = [];
    $approvals = [];
    foreach (explode("\n", $payload) as $line) {
        $data = str_starts_with($line, 'data: {') ? json_decode(substr($line, 6)) : null;
        if (($data->type ?? null) === 'error') {
            $failed = 'reported to the browser';
        }
        $data = ($data->type ?? null) === 'data-tool_approval_request' ? $data->data : $data;
        if (isset($data->approval_id)) {
            $asked[] = oneCallText($data->tool_name, $data->arguments, $data->tool_id);
        }
    }
    foreach ($events as $event) {
        if ($event instanceof ErrorEvent) {
            $failed ??= $event->errorType;
        }
        if ($event instanceof ToolApprovalRequestEvent) {
            $approvals[] = $event;
            if ($payload === '') {
                $asked[] = oneCallText($event->toolCall->name, $event->toolCall->arguments, $event->toolCall->id);
            }
        }
    }

    $messages = StreamedMessages::fromEvents($events)->all();
    if ($way === 'requests attached') {
        $messages = array_map(fn (Message $message): Message => $message instanceof AssistantMessage ? new AssistantMessage(
            content: $message->content,
            toolCalls: $message->toolCalls,
            additionalContent: $message->additionalContent,
            toolApprovalRequests: array_values(array_map(
                fn (ToolApprovalRequestEvent $event): ToolApprovalRequest => $event->approvalRequest(),
                array_filter($approvals, fn (ToolApprovalRequestEvent $event): bool => in_array($event->toolCall->id, array_map(fn (ToolCall $call): string => $call->id, $message->toolCalls), true)),
            )),
        ) : $message, $messages);
    }
    if ($way === 'call taken from the question' && $approvals !== []) {
        $messages = [new AssistantMessage('', array_map(fn (ToolApprovalRequestEvent $event): ToolCall => $event->toolCall, $approvals), [], array_map(
            fn (ToolApprovalRequestEvent $event): ToolApprovalRequest => ToolApprovalRequest::fromArray(json_decode((string) json_encode($event->approvalRequest()->toArray()), true)),
            $approvals,
        ))];
    }

    $stored = [];
    foreach ($messages as $message) {
        if ($message instanceof AssistantMessage) {
            foreach ($message->toolCalls as $call) {
                $record = json_decode((string) json_encode($call->toArray()));
                $stored[] = oneCallText($record->name, $record->arguments, $record->id);
            }
        }
    }

    if ($approvals !== []) {
        $yes = new ToolResultMessage([], array_map(fn (ToolApprovalRequestEvent $event): ToolApprovalResponse => new ToolApprovalResponse($event->approvalId, true), $approvals));
        try {
            iterator_to_array($ask([...$question, ...$messages, $yes])->asStream(), false);
        } catch (Throwable $e) {
            $failed = 'after the answer: '.$code($e);
        }
    }

    return [
        'told' => array_values(array_map(
            fn (ToolCallEvent $event): string => oneCallText($event->toolCall->name, $event->toolCall->arguments, $event->toolCall->id),
            array_filter($events, fn ($event): bool => $event instanceof ToolCallEvent),
        )),
        'asked' => $asked,
        'stored' => $stored,
        'ran' => $ran,
        'sent' => count($bodies) > 1 ? oneCallSent($format, $bodies[1]) : [],
        'requests' => count($bodies),
        'failed' => $failed,
    ];
}

function expectOneCall(array $turn, string $tool, ?string $input, bool $asks, string $way): void
{
    if ($input === null) {
        expect($turn['failed'])->toBe($way === 'data stream response' ? 'reported to the browser' : 'stream_decode_error')
            ->and($turn['asked'])->toBe([])
            ->and($turn['ran'])->toBe([])
            ->and($turn['stored'])->toBe([])
            ->and($turn['requests'])->toBe(1);

        return;
    }

    $to = json_decode($input)->to ?? '(none)';
    expect($turn['failed'])->toBeNull()
        ->and($turn['ran'])->toBe(["{$tool}({$to})"])
        ->and($turn['sent'])->toBe(["{$tool}({$input})"])
        ->and($turn['requests'])->toBe(2)
        ->and($turn['stored'])->toHaveCount(1)
        ->and($turn['stored'][0])->toStartWith("{$tool}({$input})#")
        ->and($turn['told'])->toBe($turn['stored'])
        ->and($turn['asked'])->toBe($asks ? $turn['stored'] : []);
}

/** @return array<string, array{events: list<array<string, mixed>>, expected: array<string, mixed>}> the shared list, one entry for each row and way */
function oneCallListed(): array
{
    $cases = [];
    foreach (json_decode((string) file_get_contents(__DIR__.'/../Fixtures/openai/responses-function-call-streams.json'), true, 512, JSON_THROW_ON_ERROR) as $row) {
        foreach ($row['ways'] as $way) {
            [$tool, $other] = $way === 'runs' ? ['mail', 'pay'] : ['pay', 'mail'];
            $cases["{$row['name']}, {$way}"] = json_decode(str_replace(['{tool}', '{other}'], [$tool, $other], json_encode(['events' => $row['events'], 'expected' => $row['expected']], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)), true, 512, JSON_THROW_ON_ERROR);
        }
    }

    return $cases;
}

const ONE_CALL_WAYS = ['messages from the events', 'requests attached', 'event stream response', 'data stream response', 'call taken from the question'];

it('uses one call for the question, the stored call and the run, responses', function (string $shape, string $way): void {
    expectOneCall(oneCallTurn('responses', oneCallResponses('pay', $shape), $way), 'pay', oneCallResponsesShapes()[$shape][4], true, $way);
})->with(array_keys(oneCallResponsesShapes()))->with(ONE_CALL_WAYS);

it('stores and sends back the call that ran, responses', function (string $shape): void {
    expectOneCall(oneCallTurn('responses', oneCallResponses('mail', $shape), 'messages from the events'), 'mail', oneCallResponsesShapes()[$shape][4], false, 'messages from the events');
})->with(array_keys(oneCallResponsesShapes()));

it('uses one call for the question, the stored call and the run, anthropic', function (string $shape, string $way): void {
    expectOneCall(oneCallTurn('anthropic', oneCallAnthropic($shape), $way), 'pay', oneCallAnthropicShapes()[$shape][1], true, $way);
})->with(array_keys(oneCallAnthropicShapes()))->with(ONE_CALL_WAYS);

it('reads one call from each block, anthropic', function (string $shape): void {
    expectOneCall(oneCallTurn('anthropic', oneCallAnthropic($shape), 'messages from the events'), 'pay', oneCallAnthropicBlocks()[$shape][1], true, 'messages from the events');
})->with(array_keys(oneCallAnthropicBlocks()));

/**
 * A Responses stream of one call, event by event. The finished item and the listed call follow, unless `not listed` leaves both out.
 *
 * @param  list<string>  $changes
 */
function oneCallStep(array $changes, string $tool): string
{
    $opening = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_a', 'status' => 'in_progress', 'name' => $tool, 'arguments' => ''];
    $added = fn (array $fields): array => ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$opening, ...$fields]];
    $piece = ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => '{"to":"Bob"}'];
    $item = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_a', 'status' => 'completed', 'name' => $tool, 'arguments' => '{"to":"Bob"}'];
    $events = [
        'opened' => $added([]),
        'opened with another name' => $added(['name' => $tool === 'pay' ? 'mail' : 'pay']),
        'opened with another call id' => $added(['call_id' => 'call_b']),
        'opened with arguments' => $added(['arguments' => '{"to":"Cat"}']),
        'opened with another status' => $added(['status' => 'completed']),
        'piece' => $piece,
        'empty piece' => [...$piece, 'delta' => ''],
        'item' => ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        'item with other arguments' => ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => [...$item, 'arguments' => '{"to":"Cat"}']],
        'item with another name' => ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => [...$item, 'name' => $tool === 'pay' ? 'mail' : 'pay']],
        'item with another call id' => ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => [...$item, 'call_id' => 'call_b']],
        'done' => ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{"to":"Bob"}'],
    ];
    $listed = ! in_array('not listed', $changes, true);

    return oneCallEvents([
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress', 'output' => []]],
        ...array_map(fn (string $event): array => $events[$event], array_values(array_diff($changes, ['not listed']))),
        ...($listed ? [['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item]] : []),
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $listed ? [$item] : [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
    ]);
}

it('fails when a later event would change a call, responses', function (array $changes, string $tool): void {
    expectOneCall(oneCallTurn('responses', oneCallStep($changes, $tool), 'messages from the events'), $tool, in_array('empty piece', $changes, true) ? '{"to":"Bob"}' : null, $tool === 'pay', 'messages from the events');
})->with([
    'a piece after the end' => [['opened', 'piece', 'done', 'piece']],
    'a piece after the end, call not listed' => [['opened', 'piece', 'done', 'piece', 'not listed']],
    'an empty piece after the end' => [['opened', 'piece', 'done', 'empty piece']],
    'opened again under another name' => [['opened with another name', 'opened', 'piece', 'done']],
    'opened again with another call id' => [['opened', 'opened with another call id', 'piece', 'done']],
    'opened again with arguments' => [['opened', 'opened with arguments', 'piece', 'done']],
    'opened again with another status' => [['opened', 'opened with another status', 'piece', 'done']],
])->with(['pay', 'mail']);

it('reads an identical second opening as the same call, responses', function (array $changes, string $tool): void {
    expectOneCall(oneCallTurn('responses', oneCallStep($changes, $tool), 'messages from the events'), $tool, '{"to":"Bob"}', $tool === 'pay', 'messages from the events');
})->with([
    'at once' => [['opened', 'opened', 'piece', 'done']],
    'after a piece' => [['opened', 'piece', 'opened', 'done']],
    'after the end' => [['opened', 'piece', 'done', 'opened']],
])->with(['pay', 'mail']);

it('reads an identical second finished item as the same call, responses', function (array $changes, string $tool, string $way): void {
    expectOneCall(oneCallTurn('responses', oneCallStep($changes, $tool), $way), $tool, '{"to":"Bob"}', $tool === 'pay', $way);
})->with([
    'after the pieces' => [['opened', 'piece', 'done', 'item']],
    'without an opening' => [['item']],
])->with(['pay', 'mail'])->with(ONE_CALL_WAYS);

it('fails when a second finished item differs from the first, responses', function (array $changes, string $tool): void {
    expectOneCall(oneCallTurn('responses', oneCallStep($changes, $tool), 'messages from the events'), $tool, null, $tool === 'pay', 'messages from the events');
})->with([
    'other arguments' => [['opened', 'piece', 'done', 'item', 'item with other arguments', 'not listed']],
    'another name' => [['opened', 'piece', 'done', 'item', 'item with another name', 'not listed']],
    'another call id' => [['opened', 'piece', 'done', 'item', 'item with another call id', 'not listed']],
    'other arguments, without an opening' => [['item', 'item with other arguments', 'not listed']],
])->with(['pay', 'mail']);

// These two formats read a named piece for a call they hold as the call stated anew: the last copy is the call.
it('uses one call for the question, the stored call and the run when a call is sent twice, chat', function (string $format, bool $indexed, array $copies, string $tool, string $way): void {
    expectOneCall(oneCallTurn($format, oneCallChat($tool, $copies, $indexed), $way), $tool, $copies[count($copies) - 1], $tool === 'pay', $way);
})->with(ONE_CALL_CHAT)->with(['with an index' => [true], 'without an index' => [false]])->with([
    'one copy' => [['{"to":"Bob"}']],
    'two equal copies' => [['{"to":"Bob"}', '{"to":"Bob"}']],
    'a second copy with other arguments' => [['{"to":"Bob"}', '{"to":"Cat"}']],
])->with(['pay', 'mail'])->with(ONE_CALL_WAYS);

// Only a piece that begins a JSON object states the call anew. Other text is added to the arguments, which then cannot
// be read: the call does not run and nobody is asked.
it('runs nothing and asks nothing when other text follows a whole call, chat', function (string $format, string $after, string $tool): void {
    $turn = oneCallTurn($format, oneCallChat($tool, ['{"to":"Bob"}', $after], true), 'messages from the events');

    expect([$turn['ran'], $turn['asked'], $turn['failed'], $turn['requests']])->toBe([[], [], null, 2])
        ->and($turn['told'])->toHaveCount(1);
})->with(ONE_CALL_CHAT)->with(['null', '[]', '0'])->with(['pay', 'mail']);

it('reads a piece that begins an object as the call, and keeps the call after an empty or blank one, chat', function (string $format, string $after, string $read, string $tool): void {
    expectOneCall(oneCallTurn($format, oneCallChat($tool, ['{"to":"Bob"}', $after], true), 'messages from the events'), $tool, $read, $tool === 'pay', 'messages from the events');
})->with(ONE_CALL_CHAT)->with([
    'a second copy' => ['{"to":"Cat"}', '{"to":"Cat"}'],
    'a second copy after white space' => [' {"to":"Cat"}', '{"to":"Cat"}'],
    'an empty piece' => ['', '{"to":"Bob"}'],
    'a blank piece' => [' ', '{"to":"Bob"}'],
])->with(['pay', 'mail']);

it('asks and runs nothing when the reader stops at the call event', function (string $tool): void {
    $turn = oneCallTurn('responses', oneCallResponses($tool, 'completed response differs'), 'messages from the events', stopAtTheCall: true);

    expect($turn['told'])->toBe(["{$tool}({\"to\":\"Bob\"})#fc_1"])
        ->and($turn['asked'])->toBe([])
        ->and($turn['ran'])->toBe([])
        ->and($turn['stored'])->toBe([])
        ->and($turn['requests'])->toBe(1);
})->with(['pay', 'mail']);

it('reads every listed stream of function calls as the calls it states', function (array $events, array $expected): void {
    $turn = oneCallTurn('responses', oneCallEvents($events), 'messages from the events');
    $calls = $expected['calls'] ?? [];

    if ($calls === []) {
        expect($turn['asked'])->toBe([])
            ->and($turn['ran'])->toBe([])
            ->and($turn['stored'])->toBe([])
            ->and($turn['requests'])->toBe(1);
        // The list leaves the error of a stream without an end to each package.
        if (isset($expected['fails']) && $expected['fails'] !== 'incomplete_stream') {
            expect($turn['failed'])->toBe($expected['fails']);
        }

        return;
    }

    $shown = array_map(fn (array $call): string => oneCallText($call['name'], $call['text'], $call['item_id']), $calls);
    $readable = array_values(array_filter($calls, fn (array $call): bool => ! ($call['unreadable'] ?? false)));
    $sorted = function (array $values): array {
        sort($values);

        return $values;
    };
    $runs = array_map(fn (array $call): string => "{$call['name']}(".($call['value']['to'] ?? '(none)').')', $readable);

    expect($turn['failed'])->toBeNull()
        ->and($turn['told'])->toBe($shown)
        ->and($turn['stored'])->toHaveCount(count($shown))
        ->and($turn['asked'])->toBe(array_values(array_filter($shown, fn (string $call): bool => $readable !== [] && str_starts_with($call, 'pay('))))
        ->and($sorted($turn['ran']))->toBe($sorted($runs))
        ->and($turn['requests'])->toBe(2);

    if ($readable === []) {
        // Stored as text that is not JSON, so nothing can read arguments into it later.
        expect($turn['stored'][0])->toStartWith("{$calls[0]['name']}(unreadable: ");
    } else {
        expect($turn['stored'])->toBe($shown);
        $read = fn (string $call): string => (string) preg_replace_callback('/\((.*)\)$/', fn (array $match): string => '('.json_encode(json_decode($match[1])).')', $call);
        expect($sorted(array_map($read, $turn['sent'])))->toBe($sorted(array_map(fn (string $call): string => (string) preg_replace('/#[^#]*$/', '', $call), $shown)));
    }
})->with(oneCallListed());
