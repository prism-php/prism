<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Groq\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\ReportsStreamErrors;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\Groq\Concerns\MapsUsage;
use Prism\Prism\Providers\Groq\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\Groq\Concerns\ValidateResponse;
use Prism\Prism\Providers\Groq\Maps\FinishReasonMap;
use Prism\Prism\Providers\Groq\Maps\MessageMap;
use Prism\Prism\Providers\Groq\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Groq\Maps\ToolMap;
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
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\RepeatedToolCall;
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
    use CallsTools, MapsUsage, ProcessRateLimits, ValidateResponse;
    use ReportsStreamErrors;
    use TracksStreamFailureUsage;

    protected StreamState $state;

    protected ?Usage $stepUsage = null;

    public function __construct(protected PendingRequest $client)
    {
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
        $this->streamFailureTracker = new StreamFailureUsageTracker('groq', $depth);

        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        // Only reset state on the first call (depth 0)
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

            // Emit stream start event if not already started
            if ($this->state->shouldEmitStreamStart()) {
                $this->state->withMessageId(EventID::generate())->markStreamStarted();

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: $request->model(),
                    provider: 'groq'
                );
            }

            // Emit step start event once per step
            if ($this->state->shouldEmitStepStart()) {
                $this->state->markStepStarted();

                yield new StepStartEvent(
                    id: EventID::generate(),
                    timestamp: time()
                );
            }

            $this->captureStepUsage($data);

            // An unrecoverable error ends the response: later chunks only update usage.
            if ($stepFinishReason === FinishReason::Error) {
                continue;
            }

            if ($this->hasError($data)) {
                yield from $this->handleErrors($data, $request);

                $stepFinishReason = FinishReason::Error;
                $this->state->withFinishReason(FinishReason::Error);

                continue;
            }

            $content = data_get($data, 'choices.0.delta.content', '') ?? '';

            if ($content !== '') {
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

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);
            }

            if (ToolCallPieces::endWith($this->mapFinishReason($data), $toolCalls)) {
                yield from $this->completeText();

                yield from $this->drainStepUsage($response);
                $this->recordStepUsage();

                yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                return;
            }

            // Only emit completion events when we actually have a finish reason (not null)
            $rawFinishReason = data_get($data, 'choices.0.finish_reason');
            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);

                yield from $this->completeText();

                $this->state->withFinishReason($finishReason);
                $stepFinishReason = $finishReason;
            }
        }

        yield from $this->completeText();

        $this->recordStepUsage();
        $stepFinishReason ??= yield from $this->otherChoicesOnly('Groq');
        $this->state->withFinishReason($stepFinishReason ?? FinishReason::Stop);

        // Emit step finish before stream end
        $this->state->markStepFinished();

        // The step's own usage, null when it reported none (upstream #1043).
        // Advancing the snapshot keeps the fork's HITL finish in CallsTools,
        // which measures its step from the last finished one, from
        // counting this step's usage again.
        $this->state->takeStepUsage();

        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->stepUsage,
            finishReason: $this->state->finishReason(),
        );

        yield $this->emitStreamEndEvent();
    }

    /**
     * Closes the text this step started, once, before its tool calls or its
     * StepFinishEvent.
     *
     * @return Generator<StreamEvent>
     */
    protected function completeText(): Generator
    {
        if (! $this->state->hasTextStarted()) {
            return;
        }

        $this->state->markTextCompleted();

        yield new TextCompleteEvent(
            id: EventID::generate(),
            timestamp: time(),
            messageId: $this->state->messageId()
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
     * @return array<string, mixed>|null Parsed JSON data or null if line should be skipped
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
            return $this->firstChoice(json_decode($line, true, flags: JSON_THROW_ON_ERROR), 'Groq');
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('Groq', $e))->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        foreach (data_get($data, 'choices.0.delta.tool_calls') ?? [] as $toolCall) {
            // A position in a chunk is not a call's identity: each piece goes to the one
            // call its index or id names, or the stream fails.
            $index = ToolCallPieces::place($toolCalls, $toolCall, 'Groq');

            if ($name = data_get($toolCall, 'function.name')) {
                $toolCalls[$index]['name'] = $name;
            }
            $toolCalls[$index]['id'] = ToolCallId::remember($toolCalls[$index]['id'] ?? null, data_get($toolCall, 'id'));

            $arguments = data_get($toolCall, 'function.arguments');

            if (! is_null($arguments)) {
                if (! isset($toolCalls[$index]['arguments'])) {
                    $toolCalls[$index]['arguments'] = '';
                }
                $toolCalls[$index]['arguments'] = RepeatedToolCall::arguments($toolCalls[$index]['arguments'], data_get($toolCall, 'function.name'), $arguments);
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
        $mappedToolCalls = ToolCallIds::receivedOnChat($this->mapToolCalls($toolCalls), $request->messages());

        // Emit tool call events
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

        // Emit step finish after tool calls
        $this->state->withFinishReason(FinishReason::ToolCalls);
        $this->state->markStepFinished();

        // The step's own usage, null when it reported none (upstream #1043).
        // Advancing the snapshot keeps the fork's HITL finish in CallsTools,
        // which measures its step from the last finished one, from
        // counting this step's usage again.
        $this->state->takeStepUsage();

        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->stepUsage,
            finishReason: FinishReason::ToolCalls,
        );

        $request->addMessage(new AssistantMessage($text, $mappedToolCalls));
        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        // Reset text state for next response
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
        return (bool) data_get($data, 'choices.0.delta.tool_calls');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasError(array $data): bool
    {
        return data_get($data, 'error') !== null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        return FinishReasonMap::map(data_get($data, 'choices.0.finish_reason'));
    }

    /**
     * Groq reports usage at the top level (also repeated in a trailing chunk
     * without choices) or under `x_groq.usage`. Each is the response's total,
     * so a chunk's usage replaces the snapshot and the sources are never summed.
     *
     * @param  array<string, mixed>  $data
     */
    protected function captureStepUsage(array $data): void
    {
        $usage = $data['usage'] ?? null;

        if (! is_array($usage) || $usage === []) {
            $usage = data_get($data, 'x_groq.usage');
        }

        if (is_array($usage) && $usage !== []) {
            $this->stepUsage = $this->mapUsage($usage);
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

    protected function recordStepUsage(): void
    {
        if ($this->stepUsage instanceof Usage) {
            $this->state->addUsage($this->stepUsage);
        }
    }

    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        try {
            /** @var Response $response */
            $response = $this
                ->client
                ->withOptions(['stream' => true])
                ->throw()
                ->post('chat/completions',
                    array_merge([
                        'stream' => true,
                        'model' => $request->model(),
                        'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                        'max_tokens' => $request->maxTokens(),
                    ], Arr::whereNotNull([
                        'temperature' => $request->temperature(),
                        'top_p' => $request->topP(),
                        'tools' => ToolMap::map($request->tools()),
                        'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
                    ]))
                );

            return $response;
        } catch (RequestException $e) {
            if ($e->response->getStatusCode() === 429) {
                throw (new PrismRateLimitedException(
                    $this->processRateLimits($e->response),
                    (int) $e->response->header('retry-after')
                ))->withStreamFailureUsage($this->streamFailureUsage());
            }

            throw PrismException::providerRequestError($request->model(), $e);
        }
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
     * @param  array<string, mixed>  $data
     * @return Generator<StreamEvent>
     */
    protected function handleErrors(array $data, Request $request): Generator
    {
        $error = data_get($data, 'error', []);
        $type = data_get($error, 'type', 'unknown_error');
        $message = data_get($error, 'message', 'No error message provided');

        if ($type === 'rate_limit_exceeded') {
            throw (new PrismRateLimitedException([]))->withStreamFailureUsage($this->streamFailureUsage());
        }

        yield new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: $type,
            message: $message,
            recoverable: false,
            failureUsage: $this->streamFailureUsage(),
        );
    }
}
