<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Ollama\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StreamStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Ollama\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Ollama\Concerns\MapsUsage;
use Prism\Prism\Providers\Ollama\Maps\MessageMap;
use Prism\Prism\Providers\Ollama\Maps\ToolMap;
use Prism\Prism\Providers\Ollama\ValueObjects\OllamaStreamState;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ThinkingStartEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream implements StreamStepHandler
{
    use MapsFinishReason, MapsUsage;

    protected OllamaStreamState $state;

    protected ?Usage $stepUsage = null;

    public function __construct(protected PendingRequest $client)
    {
        $this->state = new OllamaStreamState;
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        if ($request->maxSteps() < 1) {
            throw new PrismException('Maximum tool call chain depth exceeded');
        }

        return (new GenerationLoop)->stream($this, $request);
    }

    /**
     * @return Generator<int, StreamEvent, mixed, StepResult>
     */
    #[\Override]
    public function step(Request $request, StepContext $context): Generator
    {
        $response = $this->sendRequest($request);

        $this->state->reset()->withMessageId(EventID::generate());
        $this->stepUsage = null;

        $text = '';
        $toolCalls = [];
        $executableToolCalls = [];
        $finishReason = FinishReason::Stop;
        $started = false;

        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            if ($data === null) {
                continue;
            }

            if (! $started) {
                $started = true;

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: $request->model(),
                    provider: 'ollama'
                );
            }

            $this->captureStepUsage($data);

            if ($this->hasError($data)) {
                yield $this->errorEvent($data);

                $finishReason = FinishReason::Error;

                break;
            }

            // Handle thinking content first
            $thinking = data_get($data, 'message.thinking', '');
            if ($thinking !== '') {
                if ($this->state->shouldEmitThinkingStart()) {
                    $this->state->withReasoningId(EventID::generate())->markThinkingStarted();
                    yield new ThinkingStartEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        reasoningId: $this->state->reasoningId()
                    );
                }

                yield new ThinkingEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    delta: $thinking,
                    reasoningId: $this->state->reasoningId()
                );
            }

            // A chunk without thinking means thinking has stopped
            if ($thinking === '') {
                yield from $this->completeThinking();
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);
            }

            // Handle text content
            $content = data_get($data, 'message.content', '');
            if ($content !== '') {
                yield from $this->completeThinking();

                if ($this->state->shouldEmitTextStart()) {
                    $this->state->markTextStarted();
                    yield new TextStartEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        messageId: $this->state->messageId()
                    );
                }

                $text .= $content;

                yield new TextDeltaEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    delta: $content,
                    messageId: $this->state->messageId()
                );
            }

            if ((bool) data_get($data, 'done', false)) {
                $finishReason = $this->mapFinishReason($data);

                if ($toolCalls !== [] && $this->isToolCallFinish($finishReason)) {
                    $finishReason = FinishReason::ToolCalls;
                    $executableToolCalls = $this->mapToolCalls($toolCalls);
                }

                break;
            }
        }

        yield from $this->completeOpenBlocks();

        foreach ($executableToolCalls as $toolCall) {
            yield new ToolCallEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolCall: $toolCall,
                messageId: $this->state->messageId()
            );
        }

        return new StepResult(
            message: new AssistantMessage($text, $executableToolCalls),
            finishReason: $finishReason,
            continuation: $executableToolCalls === [] ? Continuation::Stop : Continuation::Continue,
            text: $text,
            toolCalls: $executableToolCalls,
            executableToolCalls: $executableToolCalls,
            usage: $this->stepUsage,
            messageId: $this->state->messageId(),
        );
    }

    /**
     * Closes the thinking and text this step started, each exactly once, before
     * the step's tool calls or its StepFinishEvent.
     *
     * @return Generator<StreamEvent>
     */
    protected function completeOpenBlocks(): Generator
    {
        yield from $this->completeThinking();

        if ($this->state->hasTextStarted()) {
            $this->state->markTextCompleted();

            yield new TextCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                messageId: $this->state->messageId()
            );
        }
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function completeThinking(): Generator
    {
        if (! $this->state->hasThinkingStarted()) {
            return;
        }

        $this->state->markThinkingCompleted();

        yield new ThinkingCompleteEvent(
            id: EventID::generate(),
            timestamp: time(),
            reasoningId: $this->state->reasoningId()
        );
    }

    /**
     * Ollama keeps the 200 status when a request fails mid-stream and sends a
     * final line with an `error` instead.
     *
     * @link https://docs.ollama.com/api/errors
     *
     * @param  array<string, mixed>  $data
     */
    protected function hasError(array $data): bool
    {
        return isset($data['error']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function errorEvent(array $data): ErrorEvent
    {
        return new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: 'stream_error',
            message: is_string($data['error']) ? $data['error'] : (string) data_get($data, 'error.message', 'No error message provided'),
            recoverable: false,
        );
    }

    /**
     * Ollama reports a response's counters once, on the final chunk.
     *
     * @param  array<string, mixed>  $data
     */
    protected function captureStepUsage(array $data): void
    {
        if (array_key_exists('prompt_eval_count', $data) || array_key_exists('eval_count', $data)) {
            $this->stepUsage = $this->mapUsage($data);
        }
    }

    /**
     * @return array<string, mixed>|null Parsed JSON data or null if line should be skipped
     */
    protected function parseNextDataLine(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);

        if (in_array(trim($line), ['', '0'], true)) {
            return null;
        }

        try {
            return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new PrismStreamDecodeException('Ollama', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        foreach (data_get($data, 'message.tool_calls', []) as $toolCall) {
            $name = data_get($toolCall, 'function.name');

            // Ollama sends each call whole, so a named call is always a new one. Its function.index
            // can't tell calls apart: some versions up to 0.20.5 number every call 0
            $index = $name ? count($toolCalls) : (data_get($toolCall, 'function.index') ?? array_key_last($toolCalls) ?? 0);

            if ($name) {
                $toolCalls[$index]['name'] = $name;
                $toolCalls[$index]['arguments'] = '';
                $toolCalls[$index]['id'] = data_get($toolCall, 'id');
            }

            if ($arguments = data_get($toolCall, 'function.arguments')) {

                $argumentValue = is_array($arguments) ? json_encode($arguments) : $arguments;
                $toolCalls[$index]['arguments'] .= $argumentValue;
            }
        }

        return $toolCalls;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasToolCalls(array $data): bool
    {
        return (bool) data_get($data, 'message.tool_calls');
    }

    protected function sendRequest(Request $request): Response
    {
        /** @var Response $response */
        $response = $this
            ->client
            ->withOptions(['stream' => true])
            ->post('api/chat', [
                'model' => $request->model(),
                'messages' => (new MessageMap(array_merge(
                    $request->systemPrompts(),
                    $request->messages()
                )))->map(),
                'tools' => ToolMap::map($request->tools()),
                'stream' => true,
                ...Arr::whereNotNull([
                    'think' => $request->providerOptions('thinking'),
                    'keep_alive' => $request->providerOptions('keep_alive'),
                ]),
                'options' => Arr::whereNotNull(array_merge([
                    'temperature' => $request->temperature(),
                    'num_predict' => $request->maxTokens() ?? 2048,
                    'top_p' => $request->topP(),
                ], $request->providerOptions())),
            ]);

        return $response;
    }

    protected function readLine(StreamInterface $stream): string
    {
        $buffer = '';

        while (! $stream->eof()) {
            $byte = $stream->read(1);

            if ($byte === '') {
                return $buffer;
            }

            $buffer .= $byte;

            if ($byte === "\n") {
                break;
            }
        }

        return $buffer;
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: data_get($toolCall, 'id') ?: EventID::generate('ol'),
            name: data_get($toolCall, 'name') ?? '',
            arguments: data_get($toolCall, 'arguments'),
        ), $toolCalls);
    }
}
