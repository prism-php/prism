<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Gemini\Handlers;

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
use Prism\Prism\Providers\Gemini\Concerns\MapsUsage;
use Prism\Prism\Providers\Gemini\Maps\FinishReasonMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Providers\Gemini\Maps\ToolConfigMap;
use Prism\Prism\Providers\Gemini\Maps\ToolMap;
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
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream implements StreamStepHandler
{
    use MapsUsage;

    protected StreamState $state;

    protected ?string $currentThoughtSignature = null;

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
        // reset() keeps the thoughts, which add up across steps but must not carry over to the next request
        if ($context->number === 1) {
            $this->state = new StreamState;
        }

        $this->state->reset()->withMessageId(EventID::generate());
        $this->currentThoughtSignature = null;
        $this->stepUsage = null;

        $response = $this->sendRequest($request);

        $finishReason = FinishReason::Stop;
        $started = false;

        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            // Skip empty data
            if ($data === null) {
                continue;
            }

            // Debug: Log the data structure to understand thinking content
            if (isset($_ENV['PRISM_DEBUG_GEMINI_STREAM'])) {
                error_log('Gemini Stream Data: '.json_encode($data, JSON_PRETTY_PRINT));
            }

            if (! $started) {
                $started = true;

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: data_get($data, 'modelVersion', 'unknown'),
                    provider: 'gemini'
                );
            }

            // A failure after the response started comes as an error chunk, and the stream ends there
            if (isset($data['error'])) {
                yield from $this->completeOpenBlocks();

                $finishReason = FinishReason::Error;

                yield new ErrorEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    errorType: (string) data_get($data, 'error.status', 'unknown_error'),
                    message: (string) data_get($data, 'error.message', 'Unknown error occurred'),
                    recoverable: false,
                    metadata: Arr::whereNotNull(['code' => data_get($data, 'error.code')]),
                );

                break;
            }

            $this->captureStepUsage($data);

            // Process tool calls, after any text or thinking that shares their chunk
            if ($this->hasToolCalls($data)) {
                yield from $this->processContentParts($data);
                yield from $this->completeOpenBlocks();

                // Track existing indices before extraction
                $existingIndices = array_keys($this->state->toolCalls());

                $toolCalls = $this->extractToolCalls($data, $this->state->toolCalls());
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

                if ($chunkFinishReason !== FinishReason::Unknown) {
                    $finishReason = $chunkFinishReason;
                }

                if ($chunkFinishReason === FinishReason::ToolCalls) {
                    $this->drainStepUsage($response);

                    break;
                }

                continue;
            }

            yield from $this->processContentParts($data);

            $chunkFinishReason = $this->mapFinishReason($data);

            if ($chunkFinishReason !== FinishReason::Unknown) {
                yield from $this->completeOpenBlocks();

                $finishReason = $chunkFinishReason;
                $this->state->withMetadata([
                    'grounding_metadata' => $this->extractGroundingMetadata($data),
                ]);
            }
        }

        yield from $this->completeOpenBlocks();

        $endedInToolCalls = $finishReason === FinishReason::ToolCalls;
        $toolCalls = $endedInToolCalls ? array_values(array_map($this->mapToolCall(...), $this->state->toolCalls())) : [];

        return new StepResult(
            message: new AssistantMessage($this->state->currentText(), $toolCalls),
            finishReason: $finishReason,
            continuation: $endedInToolCalls ? Continuation::Continue : Continuation::Stop,
            text: $this->state->currentText(),
            toolCalls: $toolCalls,
            executableToolCalls: $toolCalls,
            usage: $this->stepUsage,
            messageId: $this->state->messageId(),
            streamEndContent: $this->streamEndContent(),
        );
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

    /**
     * @return array<string, mixed>
     */
    protected function streamEndContent(): array
    {
        return Arr::whereNotNull([
            'grounding_metadata' => $this->state->metadata()['grounding_metadata'] ?? null,
            'thoughtSummaries' => $this->state->thinkingSummaries() === [] ? null : $this->state->thinkingSummaries(),
        ]);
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

        $line = trim(substr($line, strlen('data: ')));

        if ($line === '' || $line === '[DONE]') {
            return null;
        }

        try {
            return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new PrismStreamDecodeException('Gemini', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);
        $nextIndex = $toolCalls === [] ? 0 : max(array_keys($toolCalls)) + 1;

        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                // Capture first thoughtSignature for this response
                if (isset($part['thoughtSignature'])) {
                    $this->currentThoughtSignature = $part['thoughtSignature'];
                }

                $toolCalls[$nextIndex] = [
                    'id' => data_get($part, 'functionCall.id') ?: EventID::generate('gm'),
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
     * Convert raw tool call data to ToolCall object.
     *
     * @param  array<string, mixed>  $toolCallData
     */
    protected function mapToolCall(array $toolCallData): ToolCall
    {
        $arguments = data_get($toolCallData, 'arguments', []);

        // If arguments is a string, try to decode it as JSON
        if (is_string($arguments) && $arguments !== '') {
            $decoded = json_decode($arguments, true);
            $arguments = json_last_error() === JSON_ERROR_NONE ? $decoded : ['input' => $arguments];
        }

        return new ToolCall(
            id: empty($toolCallData['id']) ? EventID::generate('gm') : $toolCallData['id'],
            name: data_get($toolCallData, 'name', 'unknown'),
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

    protected function drainStepUsage(Response $response): void
    {
        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            if ($data !== null) {
                $this->captureStepUsage($data);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        $finishReason = data_get($data, 'candidates.0.finishReason') ?? data_get($data, 'promptFeedback.blockReason');

        if (! $finishReason) {
            return FinishReason::Unknown;
        }

        $isToolCall = $this->hasToolCalls($data) || $this->state->hasToolCalls();

        return FinishReasonMap::fromResponse($data, $isToolCall);
    }

    protected function sendRequest(Request $request): Response
    {
        $providerOptions = $request->providerOptions();

        $hasSearchGrounding = (bool) ($providerOptions['searchGrounding'] ?? false);
        $hasBothToolTypes = $request->tools() !== [] && ($request->providerTools() !== [] || $hasSearchGrounding);

        $tools = [];

        if ($request->providerTools() !== []) {
            $tools = array_map(
                fn ($providerTool): array => [
                    $providerTool->type => $providerTool->options !== [] ? $providerTool->options : (object) [],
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

        $toolConfig = ToolConfigMap::map($request->toolChoice(), $hasBothToolTypes);

        /** @var Response $response */
        $response = $this->client
            ->withOptions(['stream' => true])
            ->post(
                "{$request->model()}:streamGenerateContent?alt=sse",
                Arr::whereNotNull([
                    ...(new MessageMap($request->messages(), $request->systemPrompts()))(),
                    'cachedContent' => $providerOptions['cachedContentName'] ?? null,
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
}
