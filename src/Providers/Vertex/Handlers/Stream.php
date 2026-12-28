<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Vertex\Handlers;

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
use Prism\Prism\Providers\Gemini\Maps\FinishReasonMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Providers\Gemini\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Gemini\Maps\ToolMap;
use Prism\Prism\Providers\Vertex\Concerns\CachesStablePrefix;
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
    use CachesStablePrefix;
    use CallsTools;
    use ReportsStreamErrors;
    use TracksStreamFailureUsage;

    protected StreamState $state;

    protected ?string $currentThoughtSignature = null;

    public function __construct(
        protected PendingRequest $client,
        protected string $model,
        /** The provider's base URL: it knows the project and region a cached resource hangs off. */
        protected string $baseUrl = '',
        /** @var array{header: string, identity: string}|null The authorization value the provider minted, and the stable identity it was minted from. */
        #[\SensitiveParameter] protected ?array $mintedCredential = null,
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
        $this->streamFailureTracker = new StreamFailureUsageTracker('vertex', $depth);

        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        $stepFinishReason = null;
        $failed = false;
        $thinkingOpen = false;

        while (! (yield from $this->readStreamValue(fn (): bool => $response->getBody()->eof()))) {
            $data = yield from $this->readStreamValue(fn (): ?array => $this->parseNextDataLine($response->getBody()));

            if ($data === null) {
                continue;
            }

            if ($this->state->shouldEmitStreamStart()) {
                $this->state->withMessageId(EventID::generate());

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: data_get($data, 'modelVersion', 'unknown'),
                    provider: 'vertex'
                );
                $this->state->markStreamStarted();
            }

            if ($this->state->shouldEmitStepStart()) {
                $this->state->markStepStarted();

                yield new StepStartEvent(
                    id: EventID::generate(),
                    timestamp: time()
                );
            }

            // An error ends the reply: of what comes after it, only usage counts.
            if ($failed) {
                if (isset($data['usageMetadata'])) {
                    $this->state->withUsage($this->extractUsage($data));
                }

                continue;
            }

            if (($error = $this->streamErrorEvent($data['error'] ?? null)) instanceof ErrorEvent) {
                yield $error;

                $failed = true;

                if (isset($data['usageMetadata'])) {
                    $this->state->withUsage($this->extractUsage($data));
                }

                continue;
            }

            $this->state->withUsage($this->extractUsage($data));

            if (is_string($reason = data_get($data, 'candidates.0.finishReason')) && $reason !== '') {
                $stepFinishReason = $this->mapFinishReason($data);
            }

            if ($this->hasToolCalls($data)) {
                $existingIndices = array_keys($this->state->toolCalls());

                $toolCalls = $this->extractToolCalls($data, $this->state->toolCalls(), $request->messages());
                foreach ($toolCalls as $index => $toolCall) {
                    $this->state->addToolCall($index, $toolCall);
                }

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

                if ($this->mapFinishReason($data) === FinishReason::ToolCalls) {
                    yield from $this->handleToolCalls($request, $depth, $data);

                    return;
                }

                continue;
            }

            $parts = data_get($data, 'candidates.0.content.parts', []);

            foreach ($parts as $part) {
                if (isset($part['thought']) && $part['thought'] === true) {
                    $thinkingContent = $part['text'] ?? '';

                    if ($thinkingContent !== '') {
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

                        $thinkingOpen = true;
                    }
                } elseif (isset($part['text']) && (! isset($part['thought']) || $part['thought'] === false)) {
                    $content = $part['text'];

                    if ($content !== '') {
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

            $finishReason = $this->mapFinishReason($data);

            if ($finishReason !== FinishReason::Unknown) {
                if ($this->state->reasoningId() !== '') {
                    yield new ThinkingCompleteEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        reasoningId: $this->state->reasoningId()
                    );
                }

                if ($this->state->hasTextStarted()) {
                    $this->state->markTextCompleted();

                    yield new TextCompleteEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        messageId: $this->state->messageId()
                    );
                }

                $thinkingOpen = false;
                $this->state->withFinishReason($finishReason);
                $this->state->withMetadata([
                    'grounding_metadata' => $this->extractGroundingMetadata($data),
                ]);
            }
        }

        // Only a reply the server finished is acted on.
        if (! $failed && ! $stepFinishReason instanceof FinishReason) {
            yield $this->incompleteStreamEvent('Vertex');

            $failed = true;
        }

        if ($failed) {
            yield from $this->completeFailedBlocks($this->state, $thinkingOpen);

            $this->state->withFinishReason(FinishReason::Error);
        } elseif ($stepFinishReason instanceof FinishReason) {
            $this->state->withFinishReason($stepFinishReason);
        }

        if ($this->state->hasToolCalls() && ! $failed && in_array($stepFinishReason, [FinishReason::Stop, FinishReason::ToolCalls], true)) {
            yield from $this->handleToolCalls($request, $depth);

            return;
        }

        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->state->usage(),
            // Says that the calls already reported were not run.
            finishReason: $failed || $this->state->hasToolCalls() ? $this->state->finishReason() : null,
        );

        yield $this->emitStreamEndEvent();
    }

    protected function emitStreamEndEvent(): StreamEndEvent
    {
        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage(),
            additionalContent: Arr::whereNotNull([
                'grounding_metadata' => $this->state->metadata()['grounding_metadata'] ?? null,
                'thoughtSummaries' => $this->state->thinkingSummaries() === [] ? null : $this->state->thinkingSummaries(),
            ])
        );
    }

    /**
     * @return array<string, mixed>|null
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
            throw (new PrismStreamDecodeException('Vertex', $e))->withStreamFailureUsage($this->streamFailureUsage());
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
                if (isset($part['thoughtSignature'])) {
                    $this->currentThoughtSignature = $part['thoughtSignature'];
                }

                $toolCalls[$nextIndex] = [
                    // The provider's id when it gave a usable one no other call
                    // of the response has, otherwise one minted for the call.
                    'id' => ToolCallIds::received(
                        [data_get($part, 'functionCall.id')],
                        'vx',
                        [...$held, ...array_values(array_filter(array_column($toolCalls, 'id'), is_string(...)))],
                    )[0],
                    'name' => data_get($part, 'functionCall.name'),
                    'arguments' => data_get($part, 'functionCall.args', []),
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

        foreach ($this->state->toolCalls() as $toolCallData) {
            $mappedToolCalls[] = $this->mapToolCall($toolCallData);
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

        if ($toolResults !== []) {
            $this->state->markStepFinished();
            yield new StepFinishEvent(
                id: EventID::generate(),
                timestamp: time(),
                usage: $this->state->usage(),
            );

            $request->addMessage(new AssistantMessage($this->state->currentText(), $mappedToolCalls));
            $request->addMessage(new ToolResultMessage($toolResults));
            $request->resetToolChoice();

            $depth++;
            if ($depth < $request->maxSteps()) {
                $previousUsage = $this->state->usage();
                $this->state->reset();
                $this->currentThoughtSignature = null;
                $nextResponse = $this->sendRequest($request);
                yield from $this->processStream($nextResponse, $request, $depth);

                if ($previousUsage instanceof Usage && $this->state->usage() instanceof Usage) {
                    $this->state->withUsage(new Usage(
                        promptTokens: $previousUsage->promptTokens + $this->state->usage()->promptTokens,
                        completionTokens: $previousUsage->completionTokens + $this->state->usage()->completionTokens,
                        cacheWriteInputTokens: ($previousUsage->cacheWriteInputTokens ?? 0) + ($this->state->usage()->cacheWriteInputTokens ?? 0),
                        cacheReadInputTokens: ($previousUsage->cacheReadInputTokens ?? 0) + ($this->state->usage()->cacheReadInputTokens ?? 0),
                        thoughtTokens: ($previousUsage->thoughtTokens ?? 0) + ($this->state->usage()->thoughtTokens ?? 0)
                    ));
                }
            } else {
                yield $this->emitStreamEndEvent();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $toolCallData
     */
    protected function mapToolCall(array $toolCallData): ToolCall
    {
        $arguments = data_get($toolCallData, 'arguments', []);

        if (is_string($arguments) && $arguments !== '') {
            $arguments = ToolCall::fromStreamedArguments($arguments);
        }

        return new ToolCall(
            id: empty($toolCallData['id']) ? EventID::generate('vx') : $toolCallData['id'],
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
     * @param  array<string, mixed>  $data
     */
    protected function extractUsage(array $data): Usage
    {
        return new Usage(
            promptTokens: max(0, (int) data_get($data, 'usageMetadata.promptTokenCount', 0) - (int) data_get($data, 'usageMetadata.cachedContentTokenCount', 0)),
            completionTokens: data_get($data, 'usageMetadata.candidatesTokenCount', 0),
            cacheReadInputTokens: data_get($data, 'usageMetadata.cachedContentTokenCount'),
            thoughtTokens: data_get($data, 'usageMetadata.thoughtsTokenCount'),
        );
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

        $isToolCall = $this->hasToolCalls($data);

        return FinishReasonMap::map($finishReason, $isToolCall);
    }

    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        $providerOptions = $request->providerOptions();

        // The declared-stable prefix becomes a cached resource; only the rest
        // is sent. Opt-in -- see the trait.
        [$messages, $cachedContentName] = $this->resolveStablePrefix(
            $request->messages(),
            $providerOptions,
            $this->model,
        );

        $tools = [];

        if ($request->providerTools() !== []) {
            $tools = array_map(
                fn ($providerTool): array => [
                    $providerTool->type => $providerTool->optionsAsObject(),
                ],
                $request->providerTools()
            );
        } elseif ($providerOptions['searchGrounding'] ?? false) {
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

        /** @var Response $response */
        $response = $this->client
            ->withOptions(['stream' => true])
            ->post(
                "{$this->model}:streamGenerateContent?alt=sse",
                Arr::whereNotNull([
                    ...(new MessageMap($messages, $request->systemPrompts()))(),
                    'cachedContent' => $cachedContentName,
                    'generationConfig' => Arr::whereNotNull([
                        'temperature' => $request->temperature(),
                        'topP' => $request->topP(),
                        'maxOutputTokens' => $request->maxTokens(),
                        'thinkingConfig' => $thinkingConfig,
                    ]) ?: null,
                    'tools' => $tools !== [] ? $tools : null,
                    'tool_config' => $request->toolChoice() ? ToolChoiceMap::map($request->toolChoice()) : null,
                    'safetySettings' => $providerOptions['safetySettings'] ?? null,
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

    /**
     * Never false here: the handler is told how its token was obtained.
     *
     * @return array{header: string, identity: string}|false|null
     */
    protected function cacheMintedCredential(): array|false|null
    {
        return $this->mintedCredential;
    }
}
