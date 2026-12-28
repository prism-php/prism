<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Providers\Anthropic\Handlers\Stream as AnthropicStream;
use Prism\Prism\Providers\Anthropic\Handlers\Structured as AnthropicStructured;
use Prism\Prism\Providers\Anthropic\Handlers\Text as AnthropicText;
use Prism\Prism\Providers\Anthropic\ValueObjects\AnthropicStreamState;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAIStream;
use Prism\Prism\Providers\OpenAI\OpenAI;
use Prism\Prism\Providers\OpenAI\ValueObjects\OpenAIStreamState;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\ToolCallDeltaEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Structured\Request;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Psr\Http\Message\StreamInterface;

/*
 * An application can extend one of Prism's handlers and create it in a
 * provider of its own. An override that no longer has its effect is refused
 * before a tool runs; the others keep working.
 */

/** @param  list<array<string, mixed>>  $events */
function extendedSse(array $events): string
{
    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
}

/** A reply of OpenAI Responses with these calls, or DONE. @param  array<string, array<string, string>>  $calls  arguments by the name of the tool */
function extendedResponsesReply(array $calls): string
{
    $items = $calls === []
        ? [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]]]
        : array_map(fn (string $name): array => ['type' => 'function_call', 'id' => "fc_{$name}", 'call_id' => "call_{$name}", 'status' => 'completed', 'name' => $name, 'arguments' => json_encode($calls[$name])], array_keys($calls));
    $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $items, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]]];

    foreach ($items as $at => $item) {
        if ($calls === []) {
            $events[] = ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE'];

            continue;
        }

        $events[] = ['type' => 'response.output_item.added', 'output_index' => $at, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']];
        $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $at, 'item_id' => $item['id'], 'arguments' => $item['arguments']];
        $events[] = ['type' => 'response.output_item.done', 'output_index' => $at, 'item' => $item];
    }

    return extendedSse([...$events, ['type' => 'response.completed', 'response' => $response]]);
}

/** The same for Anthropic. @param  array<string, array<string, string>>  $calls */
function extendedAnthropicReply(array $calls, bool $stream, string $done = 'DONE'): array|string
{
    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $stop = $calls === [] ? 'end_turn' : 'tool_use';

    if (! $stream) {
        return [...$message, 'stop_reason' => $stop, 'content' => $calls === []
            ? [['type' => 'text', 'text' => $done]]
            : array_map(fn (string $name): array => ['type' => 'tool_use', 'id' => "call_{$name}", 'name' => $name, 'input' => $calls[$name]], array_keys($calls))];
    }

    $events = [['type' => 'message_start', 'message' => [...$message, 'content' => [], 'stop_reason' => null]]];

    foreach ($calls === [] ? [null] : array_keys($calls) as $at => $name) {
        $events[] = ['type' => 'content_block_start', 'index' => $at, 'content_block' => $name === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => "call_{$name}", 'name' => $name, 'input' => (object) []]];
        $events[] = ['type' => 'content_block_delta', 'index' => $at, 'delta' => $name === null ? ['type' => 'text_delta', 'text' => $done] : ['type' => 'input_json_delta', 'partial_json' => json_encode($calls[$name])]];
        $events[] = ['type' => 'content_block_stop', 'index' => $at];
    }

    return extendedSse([...$events, ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]);
}

/**
 * One conversation through a handler of the application.
 *
 * @param  Closure(PendingRequest, object): object  $handler
 * @param  list<array|string>  $replies
 * @param  list<object>|null  $messages
 * @return array{code: ?string, text: ?string, ran: list<string>, requests: int, events: list<object>, messages: list<object>}
 */
function extendedRun(string $provider, string $kind, Closure $handler, array $replies, ?array $messages = null): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $ran = $events = [];
    $requests = 0;
    $code = $text = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$requests, $replies) {
        $reply = $replies[min($requests, count($replies) - 1)];
        $requests++;

        return Http::response($reply, 200, ['Content-Type' => is_array($reply) ? 'application/json' : 'text/event-stream']);
    });
    $tool = function (string $name, bool $asks) use (&$ran) {
        return Tool::as($name)->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran, $name): string {
            $ran[] = "{$name} {$to}";

            return 'OK';
        })->requiresApproval($asks);
    };
    $pending = ($kind === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using($provider, 'claude-sonnet-5-5')->withTools([$tool('look', false), $tool('mail', false), $tool('pay', true)])->withMaxSteps(3);
    $request = $pending->withMessages($messages ?? [new UserMessage('GO')])->toRequest();
    $request->pairsToolResultsBy(ToolCallIds::pairingFor($provider === 'openai' ? OpenAI::class : Anthropic::class));

    try {
        $used = $handler(Http::baseUrl('https://offline.invalid/v1'), $request);

        if ($kind === 'stream') {
            foreach ($used->handle($request) as $event) {
                $events[] = $event;
            }
        } else {
            $used->handle();
        }
    } catch (PrismException $e) {
        [$code, $text] = [method_exists($e, 'code') ? $e->code() : $e::class, $e->getMessage()];
    }

    return ['code' => $code, 'text' => $text, 'ran' => $ran, 'requests' => $requests, 'events' => $events, 'messages' => $request->storedMessages()];
}

/** An approved call that still waits for its run. @return list<object> */
function extendedApproved(): array
{
    return [
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('fc_pay', 'pay', ['to' => 'Bob'], 'call_pay')], [], [new ToolApprovalRequest('apr_1', 'fc_pay', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

/** @param  list<object>  $events @return list<string> the tools whose calls were announced */
function extendedAnnounced(array $events): array
{
    return array_values(array_map(fn (ToolCallEvent $event): string => $event->toolCall->name, array_filter($events, fn (object $event): bool => $event instanceof ToolCallEvent)));
}

/** A handler of the application with a state of its own. */
function extendedWithState(PendingRequest $client, OpenAIStreamState $state): OpenAIStream
{
    return new class($client, $state) extends OpenAIStream
    {
        public function __construct(PendingRequest $client, OpenAIStreamState $state)
        {
            parent::__construct($client);
            $this->state = $state;
        }
    };
}

it('refuses a handler or a state that defines a method Prism no longer calls, before an approved call runs', function (string $what, string $method, Closure $handler): void {
    $messages = extendedApproved();
    $run = extendedRun('openai', 'stream', $handler, [extendedResponsesReply([])], $messages);

    expect([$run['code'], $run['ran'], $run['requests'], $run['events']])->toBe(['removed_method_override', [], 0, []])
        ->and($run['text'])->toStartWith("A subclass of Prism's OpenAI Responses stream {$what} defines {$method}(), which Prism no longer calls")
        // The approval is still open: a corrected handler runs the call.
        ->and($run['messages'])->toEqual($messages);

    $then = extendedRun('openai', 'stream', fn (PendingRequest $client): OpenAIStream => new OpenAIStream($client), [extendedResponsesReply([])], $run['messages']);
    expect([$then['code'], $then['ran'], $then['requests']])->toBe([null, ['pay Bob'], 1]);
})->with([
    'mapToolCalls' => ['handler', 'mapToolCalls', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function mapToolCalls(array $toolCalls): array
        {
            return [];
        }
    }],
    'extractToolCalls' => ['handler', 'extractToolCalls', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function extractToolCalls(array $data, array $reasoningItems = []): ?ToolCallDeltaEvent
        {
            return null;
        }
    }],
    'hasToolCalls' => ['handler', 'hasToolCalls', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function hasToolCalls(array $data): bool
        {
            return false;
        }
    }],
    'isToolCallComplete' => ['handler', 'isToolCallComplete', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function isToolCallComplete(array $data): bool
        {
            return false;
        }
    }],
    'getCompletedToolCall' => ['handler', 'getCompletedToolCall', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function getCompletedToolCall(array $data): ?ToolCall
        {
            return null;
        }
    }],
    'toolCallIndex' => ['handler', 'toolCallIndex', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function toolCallIndex(array $data): ?int
        {
            return null;
        }
    }],
    'markToolCallComplete' => ['handler', 'markToolCallComplete', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function markToolCallComplete(array $item): void {}
    }],
    'state completedToolCalls' => ['state', 'completedToolCalls', fn (PendingRequest $client): OpenAIStream => extendedWithState($client, new class extends OpenAIStreamState
    {
        public function completedToolCalls(): array
        {
            return [];
        }
    })],
    'state toolCalls' => ['state', 'toolCalls', fn (PendingRequest $client): OpenAIStream => extendedWithState($client, new class extends OpenAIStreamState
    {
        public function toolCalls(): array
        {
            return [];
        }
    })],
    'state addToolCall' => ['state', 'addToolCall', fn (PendingRequest $client): OpenAIStream => extendedWithState($client, new class extends OpenAIStreamState
    {
        public function addToolCall(int $index, array $toolCall): self
        {
            return $this;
        }
    })],
    'state updateToolCall' => ['state', 'updateToolCall', fn (PendingRequest $client): OpenAIStream => extendedWithState($client, new class extends OpenAIStreamState
    {
        public function updateToolCall(int $index, array $data): self
        {
            return $this;
        }
    })],
]);

it('runs the tools of a subclass that leaves these methods alone', function (Closure $handler): void {
    $run = extendedRun('openai', 'stream', $handler, [extendedResponsesReply(['look' => ['to' => 'A'], 'mail' => ['to' => 'B']]), extendedResponsesReply([])]);

    expect([$run['code'], $run['ran'], $run['requests'], extendedAnnounced($run['events'])])->toBe([null, ['look A', 'mail B'], 2, ['look', 'mail']]);
})->with([
    'a handler with a method of its own' => [fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function note(): void {}
    }],
    'a state with a method of its own' => [fn (PendingRequest $client): OpenAIStream => extendedWithState($client, new class extends OpenAIStreamState
    {
        public function note(): void {}
    })],
]);

/** A handler whose captureOutputItem() passes on what the closure makes of the event; null: nothing. */
function extendedCapture(PendingRequest $client, Closure $change): OpenAIStream
{
    return new class($client, $change) extends OpenAIStream
    {
        public function __construct(PendingRequest $client, protected Closure $change)
        {
            parent::__construct($client);
        }

        protected function captureOutputItem(array $data): void
        {
            $data = ($data['item']['name'] ?? null) === 'mail' ? ($this->change)($data) : $data;

            if ($data !== null) {
                parent::captureOutputItem($data);
            }
        }
    };
}

it('refuses a step in which captureOutputItem() left out or changed a finished call, before any of its tools', function (Closure $change): void {
    $run = extendedRun('openai', 'stream', fn (PendingRequest $client): OpenAIStream => extendedCapture($client, $change), [extendedResponsesReply(['look' => ['to' => 'A'], 'mail' => ['to' => 'B']]), extendedResponsesReply([])]);

    expect([$run['code'], $run['ran'], $run['requests']])->toBe(['altered_tool_call', [], 1]);
})->with([
    'left out' => [fn (array $data): ?array => null],
    'other arguments' => [fn (array $data): array => [...$data, 'item' => [...$data['item'], 'arguments' => '{"to":"C"}']]],
    'another name' => [fn (array $data): array => [...$data, 'item' => [...$data['item'], 'name' => 'look']]],
    'another call_id' => [fn (array $data): array => [...$data, 'item' => [...$data['item'], 'call_id' => 'call_x']]],
    'not completed' => [fn (array $data): array => [...$data, 'item' => [...$data['item'], 'status' => 'incomplete']]],
]);

it('keeps an override of captureOutputItem() that watches, adds a field or renumbers', function (Closure $change): void {
    $run = extendedRun('openai', 'stream', fn (PendingRequest $client): OpenAIStream => extendedCapture($client, $change), [extendedResponsesReply(['look' => ['to' => 'A'], 'mail' => ['to' => 'B']]), extendedResponsesReply([])]);

    expect([$run['code'], $run['ran'], $run['requests']])->toBe([null, ['look A', 'mail B'], 2]);
})->with([
    'watches' => [fn (array $data): array => $data],
    'adds a field' => [fn (array $data): array => [...$data, 'item' => [...$data['item'], 'note' => 'x']]],
    'renumbers' => [fn (array $data): array => [...$data, 'output_index' => 7]],
]);

/** The response of an Anthropic handler as its sendRequest() leaves it, without the calls of this tool. */
function extendedWithout(Response $response, ?string $tool): Response
{
    $data = $response->json();
    $data['content'] = array_values(array_filter($data['content'], fn (array $block): bool => $tool === null || ($block['name'] ?? null) !== $tool));

    return new Response(new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode($data)));
}

it('runs and stores only the calls that an override of sendRequest() leaves in the response', function (string $kind, ?string $without, array $ran): void {
    $handler = $kind === 'text'
        ? fn (PendingRequest $client, object $request): AnthropicText => new class($client, $request, $without) extends AnthropicText
        {
            public function __construct(PendingRequest $client, TextRequest $request, protected ?string $without)
            {
                parent::__construct($client, $request);
            }

            protected function sendRequest(): void
            {
                parent::sendRequest();
                $this->httpResponse = extendedWithout($this->httpResponse, $this->without);
            }
        }
    : fn (PendingRequest $client, object $request): AnthropicStructured => new class($client, $request, $without) extends AnthropicStructured
    {
        public function __construct(PendingRequest $client, Request $request, protected ?string $without)
        {
            parent::__construct($client, $request);
        }

        protected function sendRequest(): void
        {
            parent::sendRequest();
            $this->httpResponse = extendedWithout($this->httpResponse, $this->without);
        }
    };
    $run = extendedRun('anthropic', $kind, $handler, [extendedAnthropicReply(['look' => ['to' => 'A'], 'mail' => ['to' => 'B']], false), extendedAnthropicReply([], false, '{"a":"b"}')]);
    $turn = array_values(array_filter($run['messages'], fn (object $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== []))[0] ?? null;

    expect([$run['code'], $run['ran'], $run['requests']])->toBe([null, $ran, 2])
        ->and(array_map(fn (ToolCall $call): string => $call->name, $turn->toolCalls ?? []))->toBe(array_map(fn (string $one): string => explode(' ', $one)[0], $ran));
})->with(['text', 'structured'])->with(['one call left out' => ['mail', ['look A']], 'the response as it came' => [null, ['look A', 'mail B']]]);

it('stops when an override of handleToolUseComplete() does not call its parent, before any tool', function (bool $callsParent): void {
    $handler = fn (PendingRequest $client): AnthropicStream => new class($client, $callsParent) extends AnthropicStream
    {
        public function __construct(PendingRequest $client, protected bool $callsParent)
        {
            parent::__construct($client);
        }

        protected function handleToolUseComplete(): ?ToolCallEvent
        {
            $call = $this->state->toolCalls()[$this->state->currentBlockIndex()];

            return $this->callsParent || $call['name'] === 'look'
                ? parent::handleToolUseComplete()
                : new ToolCallEvent('ev_1', 1, new ToolCall($call['id'], $call['name'], $call['input']), 'msg_1');
        }
    };
    $run = extendedRun('anthropic', 'stream', $handler, [extendedAnthropicReply(['look' => ['to' => 'A'], 'mail' => ['to' => 'B']], true), extendedAnthropicReply([], true)]);

    expect([$run['code'], $run['ran'], $run['requests']])->toBe($callsParent ? [null, ['look A', 'mail B'], 2] : ['unrecorded_tool_call', [], 1]);
})->with(['without its parent' => [false], 'with its parent' => [true]]);

it('neither runs, announces nor stores a call whose block the state calls unfinished', function (?int $unfinished, array $tools): void {
    $state = fn (): AnthropicStreamState => new class($unfinished) extends AnthropicStreamState
    {
        public function __construct(protected ?int $unfinished) {}

        public function isContentBlockComplete(int $index): bool
        {
            return $index !== $this->unfinished && parent::isContentBlockComplete($index);
        }
    };
    $handler = fn (PendingRequest $client): AnthropicStream => new class($client, $state()) extends AnthropicStream
    {
        public function __construct(PendingRequest $client, AnthropicStreamState $state)
        {
            parent::__construct($client);
            $this->state = $state;
        }
    };
    $run = extendedRun('anthropic', 'stream', $handler, [extendedAnthropicReply(['look' => ['to' => 'A'], 'mail' => ['to' => 'B']], true), extendedAnthropicReply([], true)]);
    $step = array_values(array_filter($run['events'], fn (object $event): bool => $event instanceof StepFinishEvent))[0] ?? null;

    expect([$run['code'], array_map(fn (string $one): string => explode(' ', $one)[0], $run['ran']), extendedAnnounced($run['events'])])->toBe([null, $tools, $tools])
        ->and(array_column($step->additionalContent['content_blocks'] ?? [], 'name'))->toBe($tools);
})->with(['the second' => [1, ['look']], 'none' => [null, ['look', 'mail']]]);

it('runs the call of a streamed reply that also holds a tool the provider ran itself', function (): void {
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"x"}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'call_look', 'name' => 'look', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"to":"A"}']],
        ['type' => 'content_block_stop', 'index' => 2],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ];
    $run = extendedRun('anthropic', 'stream', fn (PendingRequest $client): AnthropicStream => new AnthropicStream($client), [extendedSse($events), extendedAnthropicReply([], true)]);

    expect([$run['code'], $run['ran'], $run['requests'], extendedAnnounced($run['events'])])->toBe([null, ['look A'], 2, ['look']]);
});

it('keeps a subclass that overrides other methods', function (string $provider, Closure $handler): void {
    $calls = ['look' => ['to' => 'A'], 'mail' => ['to' => 'B']];
    $run = extendedRun($provider, 'stream', $handler, $provider === 'openai'
        ? [extendedResponsesReply($calls), extendedResponsesReply([])]
        : [extendedAnthropicReply($calls, true), extendedAnthropicReply([], true)]);

    expect([$run['code'], $run['ran'], $run['requests'], extendedAnnounced($run['events'])])->toBe([null, ['look A', 'mail B'], 2, ['look', 'mail']]);
})->with([
    'openai' => ['openai', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function sendRequest(TextRequest $request): Response
        {
            return parent::sendRequest($request);
        }

        protected function parseNextDataLine(StreamInterface $stream): ?array
        {
            return parent::parseNextDataLine($stream);
        }
    }],
    'anthropic' => ['anthropic', fn (PendingRequest $client): AnthropicStream => new class($client) extends AnthropicStream
    {
        protected function sendRequest(TextRequest $request): Response
        {
            return parent::sendRequest($request);
        }
    }],
]);

it('refuses before an approved call runs when a subclass defines a method Prism no longer calls and another one', function (): void {
    $messages = extendedApproved();
    $run = extendedRun('openai', 'stream', fn (PendingRequest $client): OpenAIStream => new class($client) extends OpenAIStream
    {
        protected function mapToolCalls(array $toolCalls): array
        {
            return [];
        }

        protected function sendRequest(TextRequest $request): Response
        {
            return parent::sendRequest($request);
        }
    }, [extendedResponsesReply(['look' => ['to' => 'A']]), extendedResponsesReply([])], $messages);

    expect([$run['code'], $run['ran'], $run['requests']])->toBe(['removed_method_override', [], 0])
        ->and($run['messages'])->toEqual($messages);
});
