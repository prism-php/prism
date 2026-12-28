<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Mistral\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\ReportsStreamErrors;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\Mistral\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Mistral\Concerns\MapsUsage;
use Prism\Prism\Providers\Mistral\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\Mistral\Concerns\ValidatesResponse;
use Prism\Prism\Providers\Mistral\Maps\MessageMap;
use Prism\Prism\Providers\Mistral\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Mistral\Maps\ToolMap;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ThinkingStartEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StreamFailureUsageTracker;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Streaming\ToolCallId;
use Prism\Prism\Streaming\ToolCallPieces;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream
{
    use CallsTools, MapsFinishReason, MapsUsage, ProcessRateLimits, ValidatesResponse;
    use ReportsStreamErrors;
    use TracksStreamFailureUsage;

    protected StreamState $state;

    protected ?Usage $stepUsage = null;

    public function __construct(
        protected PendingRequest $client,
        #[\SensitiveParameter] protected string $apiKey,
    ) {
        $this->state = new StreamState;
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        $this->streamFailureTracker = null;

        yield from $this->resolveToolApprovalsAndYieldEvents($request, EventID::generate());

        $response = $this->sendRequest($request);

        yield from $this->processStream($response, $request);
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function processStream(Response $response, Request $request, int $depth = 0): Generator
    {
        $this->streamFailureTracker = new StreamFailureUsageTracker('mistral', $depth);

        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        if ($depth === 0) {
            $this->state->reset();
        }

        $text = '';
        $toolCalls = [];
        $stepFinishReason = null;
        $this->stepUsage = null;

        while (! (yield from $this->readStreamValue(fn (): bool => $response->getBody()->eof()))) {
            $data = yield from $this->readStreamValue(fn (): ?array => $this->parseNextDataLine($response->getBody()));

            if ($data === null) {
                continue;
            }

            if ($this->state->shouldEmitStreamStart()) {
                $this->state->withMessageId(EventID::generate())->markStreamStarted();

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: $request->model(),
                    provider: 'mistral'
                );
            }

            if ($this->state->shouldEmitStepStart()) {
                $this->state->markStepStarted();

                yield new StepStartEvent(
                    id: EventID::generate(),
                    timestamp: time()
                );
            }

            $this->captureStepUsage($data);

            // An error ends the reply: of what comes after it, only usage counts.
            if ($stepFinishReason === FinishReason::Error) {
                continue;
            }

            if (($error = $this->streamErrorEvent($data['error'] ?? null)) instanceof ErrorEvent) {
                yield $error;

                $stepFinishReason = FinishReason::Error;

                continue;
            }

            $streamContent = $this->extractStreamContent($data);
            $thinkingContent = $streamContent['thinking'];
            $textContent = $streamContent['text'];

            // Handle thinking content (reasoning models)
            if ($thinkingContent !== '') {
                if ($this->state->shouldEmitThinkingStart()) {
                    $this->state
                        ->withReasoningId(EventID::generate())
                        ->markThinkingStarted();

                    yield new ThinkingStartEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        reasoningId: $this->state->reasoningId()
                    );
                }

                yield new ThinkingEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    delta: $thinkingContent,
                    reasoningId: $this->state->reasoningId()
                );
            }

            // Emit ThinkingCompleteEvent when we transition from thinking to text,
            // including when both arrive in the same chunk
            if ($this->state->hasThinkingStarted() && $textContent !== '') {
                yield from $this->completeOpenBlocks();
                $this->state->resetTextState();
                $this->state->withMessageId(EventID::generate());
            }

            // Handle text content
            if ($textContent !== '') {
                if ($this->state->shouldEmitTextStart()) {
                    $this->state->markTextStarted();

                    yield new TextStartEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        messageId: $this->state->messageId()
                    );
                }

                $text .= $textContent;

                yield new TextDeltaEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    delta: $textContent,
                    messageId: $this->state->messageId()
                );
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);
            }

            if (ToolCallPieces::endWith($this->mapFinishReason($data), $toolCalls)) {
                yield from $this->completeOpenBlocks();

                yield from $this->drainStepUsage($response);
                $this->recordStepUsage();

                yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                return;
            }

            $rawFinishReason = data_get($data, 'choices.0.finish_reason');
            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);

                yield from $this->completeOpenBlocks();

                $this->state->withFinishReason($finishReason);
                $stepFinishReason = $finishReason;
            }
        }

        yield from $this->completeOpenBlocks();

        $this->recordStepUsage();
        $stepFinishReason ??= yield from $this->otherChoicesOnly('Mistral');
        $this->state->withFinishReason($stepFinishReason ?? FinishReason::Stop);
        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->finishStepUsage(),
            finishReason: $this->state->finishReason(),
        );

        yield $this->emitStreamEndEvent();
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

    protected function emitStreamEndEvent(): StreamEndEvent
    {
        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage() ?? new Usage(0, 0),
        );
    }

    /**
     * @return array<string, mixed>|null Parsed JSON data or null if the line should be skipped
     */
    protected function parseNextDataLine(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);

        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $line = trim(substr($line, strlen('data:')));

        if ($line === '' || $line === '[DONE]') {
            return null;
        }

        try {
            return $this->firstChoice(json_decode($line, true, flags: JSON_THROW_ON_ERROR), 'Mistral');
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('Mistral', $e))->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        $parts = data_get($data, 'choices.0.delta.tool_calls', []);

        foreach ($parts as $part) {
            $index = ToolCallPieces::place($toolCalls, $part, 'Mistral');
            $toolCalls[$index]['id'] = ToolCallId::remember($toolCalls[$index]['id'] ?? null, data_get($part, 'id'));
            if (isset($part['function'])) {
                if ($name = data_get($part, 'function.name')) {
                    $toolCalls[$index]['name'] = $name;
                }
                $toolCalls[$index]['arguments'] = ToolCall::appendArgumentFragment($toolCalls[$index]['arguments'] ?? '', data_get($part, 'function.arguments'));
            }
        }

        return $toolCalls;
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return Generator<StreamEvent>
     */
    protected function handleToolCalls(
        Request $request,
        string $text,
        array $toolCalls,
        int $depth
    ): Generator {
        $mappedToolCalls = ToolCallIds::receivedOnChat($this->mapToolCalls($toolCalls), $request->messages(), ToolCallIds::mistralId(...));

        foreach ($mappedToolCalls as $toolCall) {
            yield new ToolCallEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolCall: $toolCall,
                messageId: $this->state->messageId()
            );
        }

        $toolResults = [];
        $hasPendingToolCalls = false;
        yield from $this->callToolsAndYieldEventsWithPending($request->tools(), $mappedToolCalls, $this->state->messageId(), $toolResults, $hasPendingToolCalls, $request);

        if ($hasPendingToolCalls) {
            // Client-executed or approval-required tool calls: end the stream
            // with FinishReason::ToolCalls so the consumer resolves and resumes.
            $this->state->markStepFinished();
            yield from $this->yieldToolCallsFinishEvents($this->state);

            return;
        }

        $this->state->withFinishReason(FinishReason::ToolCalls);
        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->finishStepUsage(),
            finishReason: FinishReason::ToolCalls,
        );

        $request->addMessage(new AssistantMessage($text, $mappedToolCalls));
        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        $this->state->resetTextState();
        $this->state->withMessageId(EventID::generate());

        $depth++;
        if ($depth < $request->maxSteps()) {
            $nextResponse = $this->sendRequest($request);
            yield from $this->processStream($nextResponse, $request, $depth);
        } else {
            yield $this->emitStreamEndEvent();
        }
    }

    /**
     * Convert raw tool call data to ToolCall objects.
     *
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return collect($toolCalls)
            ->map(function ($toolCall): ToolCall {
                $arguments = data_get($toolCall, 'arguments', '');

                if (is_string($arguments) && $arguments !== '') {
                    $arguments = ToolCall::fromStreamedArguments($arguments);
                }

                return new ToolCall(
                    ToolCallIds::receivedId(data_get($toolCall, 'id')),
                    ToolCallIds::receivedName(data_get($toolCall, 'name')),
                    $arguments,
                );
            })
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasToolCalls(array $data): bool
    {
        return ! empty(data_get($data, 'choices.0.delta.tool_calls', []));
    }

    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        /** @var Response $response */
        $response = $this
            ->client
            ->withOptions(['stream' => true])
            ->post('chat/completions',
                array_merge([
                    'stream' => true,
                    'model' => $request->model(),
                    'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                    'max_tokens' => $request->maxTokens(),
                ], Arr::whereNotNull([
                    'temperature' => $request->temperature(),
                    'top_p' => $request->topP(),
                    'reasoning_effort' => $request->providerOptions('reasoning_effort'),
                    'tools' => ToolMap::map($request->tools()),
                    'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
                ]))
            );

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
     * Extract content from streaming delta that handles both string and array formats.
     *
     * For standard models, content is a string.
     * For reasoning models (e.g., magistral-small-latest), content is an array of typed blocks.
     *
     * @param  array<string, mixed>  $data
     * @return array{text: string, thinking: string}
     */
    protected function extractStreamContent(array $data): array
    {
        $content = data_get($data, 'choices.0.delta.content');

        // Standard string content (non-reasoning models)
        if (is_string($content)) {
            return ['text' => $content, 'thinking' => ''];
        }

        // Array content (reasoning models)
        if (is_array($content)) {
            $text = '';
            $thinking = '';

            foreach ($content as $block) {
                if (data_get($block, 'type') === 'thinking') {
                    foreach (data_get($block, 'thinking') ?? [] as $thinkingBlock) {
                        $thinking .= data_get($thinkingBlock, 'text', '');
                    }
                }
                if (data_get($block, 'type') === 'text') {
                    $text .= data_get($block, 'text', '');
                }
            }

            return ['text' => $text, 'thinking' => $thinking];
        }

        return ['text' => '', 'thinking' => ''];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function captureStepUsage(array $data): void
    {
        if (is_array($data['usage'] ?? null) && $data['usage'] !== []) {
            $this->stepUsage = $this->mapUsage($data);
        }
    }

    /** @return Generator<int, ErrorEvent> */
    protected function drainStepUsage(Response $response): Generator
    {
        while (! (yield from $this->readStreamValue(fn (): bool => $response->getBody()->eof()))) {
            $data = yield from $this->readStreamValue(fn (): ?array => $this->parseNextDataLine($response->getBody()));

            if ($data !== null) {
                $this->captureStepUsage($data);
            }
        }
    }

    /**
     * The usage this step reported, for its StepFinishEvent.
     *
     * Also advances the state's step snapshot, so the client-executed tool path
     * (yieldToolCallsFinishEvents, which reads takeStepUsage()) hands its step
     * only that step's usage rather than every earlier step's as well.
     */
    protected function finishStepUsage(): ?Usage
    {
        $this->state->takeStepUsage();

        return $this->stepUsage;
    }

    protected function recordStepUsage(): void
    {
        if ($this->stepUsage instanceof Usage) {
            $this->state->addUsage($this->stepUsage);
        }
    }
}
