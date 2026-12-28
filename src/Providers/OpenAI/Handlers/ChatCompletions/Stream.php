<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Handlers\ChatCompletions;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\ReportsStreamErrors;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRefusalException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\OpenAI\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\OpenAI\Maps\ChatCompletionsCitationsMapper;
use Prism\Prism\Providers\OpenAI\Maps\ChatCompletionsFinishReasonMap;
use Prism\Prism\Providers\OpenAI\Maps\RequestPayloadMap;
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
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream
{
    use CallsTools, ProcessRateLimits;
    use ReportsStreamErrors;
    use TracksStreamFailureUsage;

    protected StreamState $state;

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
        $this->streamFailureTracker = new StreamFailureUsageTracker('openai', $depth);

        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        // Only reset state on the first call (depth 0)
        if ($depth === 0) {
            $this->state->reset();
        }

        $text = '';
        $refusal = '';
        $toolCalls = [];
        $failed = false;
        $lateUsage = null;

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
                    provider: 'openai'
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

            // An error ends the reply: of what comes after it, only usage counts.
            if ($failed) {
                $lateUsage = $this->extractUsage($data) ?? $lateUsage;

                continue;
            }

            if ($this->hasError($data)) {
                yield from $this->handleErrors($data, $request);

                $failed = true;
                $lateUsage = $this->extractUsage($data) ?? $lateUsage;

                continue;
            }

            $refusalDelta = data_get($data, 'choices.0.delta.refusal');
            if (is_string($refusalDelta)) {
                $refusal .= $refusalDelta;
            }

            // Earlier deltas remain provisional. Refuse before completing text
            // or executing tools, while retaining all refusal fragments.
            if ($refusal !== '' && data_get($data, 'choices.0.finish_reason') !== null) {
                throw (new PrismRefusalException($refusal))->withStreamFailureUsage($this->streamFailureUsage());
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);

                // Some servers send the last fragment and the finish reason in
                // one chunk; that chunk must still reach the finish handling.
                if (data_get($data, 'choices.0.finish_reason') === null) {
                    continue;
                }
            }

            if ($this->mapFinishReason($data) === FinishReason::ToolCalls) {
                // Complete any ongoing text
                if ($this->state->hasTextStarted() && $text !== '') {
                    $this->state->markTextCompleted();

                    yield new TextCompleteEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        messageId: $this->state->messageId()
                    );
                }

                yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                return;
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

            // Extract citations once from providers with search capabilities
            if ($this->state->citations() === [] && isset($data['citations'])) {
                $citationsPart = ChatCompletionsCitationsMapper::map(
                    $data['citations'],
                    $data['search_results'] ?? []
                );

                if ($citationsPart instanceof MessagePartWithCitations) {
                    $this->state->addCitation($citationsPart);
                }
            }

            // Only emit completion events when we actually have a finish reason (not null)
            $rawFinishReason = data_get($data, 'choices.0.finish_reason');
            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);

                if ($this->state->hasTextStarted() && $text !== '') {
                    $this->state->markTextCompleted();

                    yield new TextCompleteEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        messageId: $this->state->messageId()
                    );
                }

                $this->state->withFinishReason($finishReason);

                $usage = $this->extractUsage($data);
                if ($usage instanceof Usage) {
                    $this->state->addUsage($usage);
                }

                // `stop`: the text of its chunk comes before the calls.
                if (ToolCallPieces::endWith($finishReason, $toolCalls)) {
                    yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                    return;
                }
            }
        }

        // A truncated stream or [DONE] without a finish chunk cannot turn an
        // observed refusal into a successful empty completion.
        if ($refusal !== '') {
            throw (new PrismRefusalException($refusal))->withStreamFailureUsage($this->streamFailureUsage());
        }

        $failed = $failed || (yield from $this->otherChoicesOnly('OpenAI')) instanceof FinishReason;

        if ($failed) {
            yield from $this->completeFailedBlocks($this->state);

            if ($lateUsage instanceof Usage) {
                $this->state->addUsage($lateUsage);
            }

            $this->state->withFinishReason(FinishReason::Error);
        }

        // Emit step finish before stream end
        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->state->takeStepUsage(),
            finishReason: $failed ? FinishReason::Error : null,
        );

        yield $this->emitStreamEndEvent();
    }

    protected function emitStreamEndEvent(): StreamEndEvent
    {
        $citations = $this->state->citations();

        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage() ?? new Usage(0, 0),
            citations: $citations !== [] ? $citations : null,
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
            return $this->firstChoice(json_decode($line, true, flags: JSON_THROW_ON_ERROR), 'OpenAI');
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('OpenAI', $e))->withStreamFailureUsage($this->streamFailureUsage());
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
            $index = ToolCallPieces::place($toolCalls, $toolCall, 'OpenAI');

            if ($name = data_get($toolCall, 'function.name')) {
                $toolCalls[$index]['name'] = $name;
            }

            $toolCalls[$index]['id'] = ToolCallId::remember($toolCalls[$index]['id'], data_get($toolCall, 'id'));
            $toolCalls[$index]['arguments'] = RepeatedToolCall::arguments($toolCalls[$index]['arguments'], data_get($toolCall, 'function.name'), data_get($toolCall, 'function.arguments'));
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
        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->state->takeStepUsage(),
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
        return ! in_array($data['error'] ?? null, [null, false, ''], true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        return ChatCompletionsFinishReasonMap::map(data_get($data, 'choices.0.finish_reason'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractUsage(array $data): ?Usage
    {
        $usage = data_get($data, 'usage');

        if (! $usage) {
            return null;
        }

        return new Usage(
            promptTokens: max(0, (int) data_get($usage, 'prompt_tokens', 0) - (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0)),
            completionTokens: (int) data_get($usage, 'completion_tokens', 0),
            cacheReadInputTokens: (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0) ?: null,
        );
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
                    RequestPayloadMap::chatStream($request)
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
        $error = $this->streamErrorEvent($data['error'] ?? null);

        if ($error instanceof ErrorEvent) {
            yield $error;
        }
    }
}
