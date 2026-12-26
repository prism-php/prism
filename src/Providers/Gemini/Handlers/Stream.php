<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Gemini\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\ReportsStreamErrors;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\Gemini\Concerns\CachesStablePrefix;
use Prism\Prism\Providers\Gemini\Concerns\MapsUsage;
use Prism\Prism\Providers\Gemini\Maps\FinishReasonMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Providers\Gemini\Maps\ToolConfigMap;
use Prism\Prism\Providers\Gemini\Maps\ToolMap;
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
    use CachesStablePrefix, CallsTools, MapsUsage;
    use ReportsStreamErrors;
    use TracksStreamFailureUsage;

    protected StreamState $state;

    protected ?string $currentThoughtSignature = null;

    protected ?Usage $stepUsage = null;

    public function __construct(
        protected PendingRequest $client,
        #[\SensitiveParameter] protected string $apiKey,
        /** The provider's base URL: the endpoint a cached resource is created on and scoped to. */
        protected string $baseUrl = '',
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

        $this->state->reset();
        $this->currentThoughtSignature = null;
        $response = $this->sendRequest($request);

        yield from $this->processStream($response, $request);
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function processStream(Response $response, Request $request, int $depth = 0): Generator
    {
        $this->streamFailureTracker = new StreamFailureUsageTracker('gemini', $depth);

        // Prevent infinite recursion with tool calls
        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        $stepFinishReason = null;
        $this->stepUsage = null;

        while (! (yield from $this->readStreamValue(fn (): bool => $response->getBody()->eof()))) {
            $data = yield from $this->readStreamValue(fn (): ?array => $this->parseNextDataLine($response->getBody()));

            // Skip empty data
            if ($data === null) {
                continue;
            }

            // Debug: Log the data structure to understand thinking content
            if (isset($_ENV['PRISM_DEBUG_GEMINI_STREAM'])) {
                error_log('Gemini Stream Data: '.json_encode($data, JSON_PRETTY_PRINT));
            }

            // Emit stream start event once
            if ($this->state->shouldEmitStreamStart()) {
                $this->state->withMessageId(EventID::generate());

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: data_get($data, 'modelVersion', 'unknown'),
                    provider: 'gemini'
                );
                $this->state->markStreamStarted();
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

            // An error ends the reply: of what comes after it, only usage counts.
            if ($stepFinishReason === FinishReason::Error) {
                continue;
            }

            if (($error = $this->streamErrorEvent($data['error'] ?? null)) instanceof ErrorEvent) {
                yield $error;

                $stepFinishReason = FinishReason::Error;

                continue;
            }

            // Process tool calls, after any text or thinking that shares their chunk
            if ($this->hasToolCalls($data)) {
                yield from $this->processContentParts($data);
                yield from $this->completeOpenBlocks();

                // Track existing indices before extraction
                $existingIndices = array_keys($this->state->toolCalls());

                $toolCalls = $this->extractToolCalls($data, $this->state->toolCalls(), $request->messages());
                foreach ($toolCalls as $index => $toolCall) {
                    $this->state->addToolCall($index, $toolCall);
                }

                // Emit tool call events only for NEWLY added tool calls
                foreach ($this->state->toolCalls() as $index => $toolCallData) {
                    if (! in_array($index, $existingIndices, true)) {
                        yield new ToolCallEvent(
                            id: EventID::generate(),
                            timestamp: time(),
                            toolCall: $this->mapToolCall($toolCallData),
                            messageId: $this->state->messageId()
                        );
                    }
                }

                // Check if this is the final part of the tool calls
                $chunkFinishReason = $this->mapFinishReason($data);

                if ($chunkFinishReason === FinishReason::ToolCalls) {
                    yield from $this->drainStepUsage($response);
                    $this->recordStepUsage();

                    yield from $this->handleToolCalls($request, $depth, $data);

                    return;
                }

                if ($chunkFinishReason !== FinishReason::Unknown) {
                    $stepFinishReason = $chunkFinishReason;
                    $this->state->withFinishReason($chunkFinishReason);
                }

                continue;
            }

            yield from $this->processContentParts($data);

            $finishReason = $this->mapFinishReason($data);

            if ($finishReason !== FinishReason::Unknown) {
                yield from $this->completeOpenBlocks();

                $this->state->withFinishReason($finishReason);
                $stepFinishReason = $finishReason;
                $this->state->withMetadata([
                    'grounding_metadata' => $this->extractGroundingMetadata($data),
                ]);
            }
        }

        yield from $this->completeOpenBlocks();

        $this->recordStepUsage();

        if ($this->state->hasToolCalls() && $stepFinishReason === FinishReason::ToolCalls) {
            yield from $this->handleToolCalls($request, $depth);

            return;
        }

        $this->state->withFinishReason($stepFinishReason ?? FinishReason::Stop);

        // Emit step finish before stream end
        $this->state->markStepFinished();
        $this->advanceStepUsageSnapshot();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->stepUsage,
            finishReason: $this->state->finishReason(),
        );

        yield $this->emitStreamEndEvent();
    }

    /**
     * Streams the text and thought parts of a chunk. Function call parts are
     * left for the tool call handling.
     *
     * @param  array<string, mixed>  $data
     * @return Generator<StreamEvent>
     */
    protected function processContentParts(array $data): Generator
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);

        foreach ($parts as $part) {
            // Check if this part is thinking content (based on Google's documentation)
            if (isset($part['thought']) && $part['thought'] === true) {
                // Handle thinking content - part has thought=true boolean field
                $thinkingContent = $part['text'] ?? '';

                if ($thinkingContent !== '') {
                    // Start thinking if not already started
                    if ($this->state->reasoningId() === '') {
                        $this->state->withReasoningId(EventID::generate());

                        yield new ThinkingStartEvent(
                            id: EventID::generate(),
                            timestamp: time(),
                            reasoningId: $this->state->reasoningId()
                        );
                    }

                    $this->state->appendThinking($thinkingContent);

                    yield new ThinkingEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        delta: $thinkingContent,
                        reasoningId: $this->state->reasoningId()
                    );
                }
            } elseif (isset($part['text']) && (! isset($part['thought']) || $part['thought'] === false)) {
                // Handle regular text content (only when thought is not true)
                $content = $part['text'];

                if ($content !== '') {
                    yield from $this->completeThinking();

                    // Emit text start event once when we first get text
                    if ($this->state->shouldEmitTextStart()) {
                        yield new TextStartEvent(
                            id: EventID::generate(),
                            timestamp: time(),
                            messageId: $this->state->messageId()
                        );
                        $this->state->markTextStarted();
                    }

                    $this->state->appendText($content);

                    yield new TextDeltaEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        delta: $content,
                        messageId: $this->state->messageId()
                    );
                }
            }
        }
    }

    /**
     * Closes the thinking and text started in this step, thinking first, before
     * the step moves on to tool calls or finishes.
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
        if ($this->state->reasoningId() === '') {
            return;
        }

        yield new ThinkingCompleteEvent(
            id: EventID::generate(),
            timestamp: time(),
            reasoningId: $this->state->reasoningId()
        );

        $this->state->withReasoningId('');
    }

    protected function emitStreamEndEvent(): StreamEndEvent
    {
        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage() ?? new Usage(0, 0),
            additionalContent: Arr::whereNotNull([
                'grounding_metadata' => $this->state->metadata()['grounding_metadata'] ?? null,
                'thoughtSummaries' => $this->state->thinkingSummaries() === [] ? null : $this->state->thinkingSummaries(),
            ])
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
            return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('Gemini', $e))->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @param  array<int, Message>  $history  the request's messages, whose ids a call's id must not repeat
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls, array $history = []): array
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);
        $nextIndex = $toolCalls === [] ? 0 : max(array_keys($toolCalls)) + 1;
        $held = ToolCallIds::held($history);

        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                // Capture first thoughtSignature for this response
                if (isset($part['thoughtSignature'])) {
                    $this->currentThoughtSignature = $part['thoughtSignature'];
                }

                $toolCalls[$nextIndex] = [
                    // The provider's id when it gave a usable one no other call
                    // of the response has, otherwise one minted for the call.
                    'id' => ToolCallIds::received(
                        [data_get($part, 'functionCall.id')],
                        'gm',
                        [...$held, ...array_values(array_filter(array_column($toolCalls, 'id'), is_string(...)))],
                    )[0],
                    'name' => data_get($part, 'functionCall.name'),
                    'arguments' => data_get($part, 'functionCall.args', []),
                    // Use part's signature if present, otherwise fall back to stored one
                    'reasoningId' => $part['thoughtSignature'] ?? $this->currentThoughtSignature,
                ];
                $nextIndex++;
            }
        }

        return $toolCalls;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Generator<StreamEvent>
     */
    protected function handleToolCalls(
        Request $request,
        int $depth,
        array $data = []
    ): Generator {
        $mappedToolCalls = [];

        // Convert tool calls to ToolCall objects
        foreach ($this->state->toolCalls() as $toolCallData) {
            $mappedToolCalls[] = $this->mapToolCall($toolCallData);
        }

        // Execute tools and emit results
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
        $this->advanceStepUsageSnapshot();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->stepUsage,
            finishReason: FinishReason::ToolCalls,
        );

        $request->addMessage(new AssistantMessage($this->state->currentText(), $mappedToolCalls));
        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        $depth++;
        if ($depth < $request->maxSteps()) {
            $this->state->reset()->withMessageId(EventID::generate());
            $this->currentThoughtSignature = null;
            $nextResponse = $this->sendRequest($request);
            yield from $this->processStream($nextResponse, $request, $depth);
        } else {
            yield $this->emitStreamEndEvent();
        }
    }

    /**
     * Convert raw tool call data to ToolCall object.
     *
     * @param  array<string, mixed>  $toolCallData
     */
    protected function mapToolCall(array $toolCallData): ToolCall
    {
        $arguments = data_get($toolCallData, 'arguments', []);

        if (is_string($arguments) && $arguments !== '') {
            $arguments = ToolCall::fromStreamedArguments($arguments);
        }

        return new ToolCall(
            id: empty($toolCallData['id']) ? EventID::generate('gm') : $toolCallData['id'],
            name: ToolCallIds::receivedName(data_get($toolCallData, 'name')),
            arguments: $arguments,
            reasoningId: data_get($toolCallData, 'reasoningId')
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasToolCalls(array $data): bool
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);

        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each chunk's usageMetadata is the running total for the response, so the
     * latest one replaces the snapshot and chunks without it leave it alone.
     *
     * @param  array<string, mixed>  $data
     */
    protected function captureStepUsage(array $data): void
    {
        if (is_array($data['usageMetadata'] ?? null) && $data['usageMetadata'] !== []) {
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

    protected function recordStepUsage(): void
    {
        if ($this->stepUsage instanceof Usage) {
            $this->state->addUsage($this->stepUsage);
        }
    }

    /**
     * This handler reports the step's own usage from `$stepUsage`, but a step
     * paused for client-executed or approval-gated tools finishes through
     * CallsTools::yieldToolCallsFinishEvents(), which reports
     * `StreamState::takeStepUsage()`: the running total minus the snapshot at
     * the previous step. Advancing the snapshot at every step finish here keeps
     * that paused step from being charged for every step before it.
     */
    protected function advanceStepUsageSnapshot(): void
    {
        $this->state->takeStepUsage();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        $finishReason = data_get($data, 'candidates.0.finishReason');

        if (! $finishReason) {
            return FinishReason::Unknown;
        }

        $isToolCall = $this->hasToolCalls($data) || $this->state->hasToolCalls();

        return FinishReasonMap::map($finishReason, $isToolCall);
    }

    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        $providerOptions = $request->providerOptions();

        // The declared-stable prefix becomes the cached resource, exactly as
        // it does for a plain text generation. See the trait: opt-in.
        [$messages, $cachedContentName] = $this->resolveStablePrefix(
            $request->messages(),
            $providerOptions,
            $request->model(),
        );

        $hasSearchGrounding = (bool) ($providerOptions['searchGrounding'] ?? false);
        $hasBothToolTypes = $request->tools() !== [] && ($request->providerTools() !== [] || $hasSearchGrounding);

        $tools = [];

        if ($request->providerTools() !== []) {
            $tools = array_map(
                fn ($providerTool): array => [
                    $providerTool->type => $providerTool->optionsAsObject(),
                ],
                $request->providerTools()
            );
        } elseif ($hasSearchGrounding) {
            $tools = [
                [
                    'google_search' => (object) [],
                ],
            ];
        }

        if ($request->tools() !== []) {
            $tools[] = ['function_declarations' => ToolMap::map($request->tools())];
        }

        $thinkingConfig = $providerOptions['thinkingConfig'] ?? null;

        if (isset($providerOptions['thinkingBudget'])) {
            $thinkingConfig = [
                'thinkingBudget' => $providerOptions['thinkingBudget'],
                'includeThoughts' => true,
            ];
        }

        if (isset($providerOptions['thinkingLevel'])) {
            $thinkingConfig = [
                'thinkingLevel' => $providerOptions['thinkingLevel'],
                'includeThoughts' => true,
            ];
        }

        if ($request->reasoningEnabled() === false && $thinkingConfig === null) {
            $thinkingConfig = ['thinkingBudget' => 0];
        }

        $toolConfig = ToolConfigMap::map($request->toolChoice(), $hasBothToolTypes);

        /** @var Response $response */
        $response = $this->client
            ->withOptions(['stream' => true])
            ->post(
                "{$request->model()}:streamGenerateContent?alt=sse",
                Arr::whereNotNull([
                    ...(new MessageMap($messages, $request->systemPrompts()))(),
                    'cachedContent' => $cachedContentName,
                    'generationConfig' => Arr::whereNotNull([
                        'temperature' => $request->temperature(),
                        'topP' => $request->topP(),
                        'topK' => $request->topK(),
                        'maxOutputTokens' => $request->maxTokens(),
                        'thinkingConfig' => $thinkingConfig,
                    ]) ?: null,
                    'tools' => $tools !== [] ? $tools : null,
                    'tool_config' => $toolConfig,
                    'safetySettings' => $providerOptions['safetySettings'] ?? null,
                    'service_tier' => $providerOptions['serviceTier'] ?? null,
                ])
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
     * Check if a part contains thinking content based on Gemini's structure
     *
     * @param  array<string, mixed>  $part
     */
    protected function isThinkingContent(array $part): bool
    {
        // According to Google's documentation, thinking content is marked with thought=true
        return isset($part['thought']) && $part['thought'] === true;
    }

    /**
     * Extract grounding metadata from Gemini API response
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    protected function extractGroundingMetadata(array $data): ?array
    {
        $groundingMetadata = data_get($data, 'candidates.0.groundingMetadata');

        if (! $groundingMetadata) {
            return null;
        }

        return $groundingMetadata;
    }

    protected function cacheBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
