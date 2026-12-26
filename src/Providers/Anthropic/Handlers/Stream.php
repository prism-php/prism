<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Exceptions\PrismUnsupportedOverride;
use Prism\Prism\Providers\Anthropic\Concerns\ExtractsAdditionalContent;
use Prism\Prism\Providers\Anthropic\Maps\CitationsMapper;
use Prism\Prism\Providers\Anthropic\Maps\FinishReasonMap;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap;
use Prism\Prism\Providers\Anthropic\Maps\RequestPayloadMap;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Providers\Anthropic\ValueObjects\AnthropicStreamState;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\CitationEvent;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\ProviderToolEvent;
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
use Prism\Prism\Streaming\Events\ToolCallDeltaEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StatedArguments;
use Prism\Prism\Streaming\StreamFailureUsageTracker;
use Prism\Prism\Support\MessageFields;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream
{
    use CallsTools, ExtractsAdditionalContent;
    use TracksStreamFailureUsage;

    protected const READ_EVENTS = ['message_start', 'content_block_start', 'content_block_delta', 'content_block_stop', 'message_delta', 'message_stop', 'error'];

    protected AnthropicStreamState $state;

    /**
     * The message's completed tool_use blocks, by block index, reported only
     * once the message is complete.
     *
     * @var array<int, ToolCallEvent>
     */
    protected array $heldToolCallEvents = [];

    /**
     * The tool_use blocks that one `message_start` holds, counted by id.
     * Calls without a usable id are counted together.
     *
     * @var array<string, int>
     */
    protected array $callsInStart = [];

    /**
     * The tool_use blocks that came in events of their own, counted the same way.
     *
     * @var array<string, int>
     */
    protected array $callsThatCame = [];

    public function __construct(protected PendingRequest $client)
    {
        $this->state = new AnthropicStreamState;
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        $this->streamFailureTracker = null;

        yield from $this->resolveToolApprovalsAndYieldEvents($request, EventID::generate());

        $this->state->reset();
        $response = $this->sendRequest($request);

        yield from $this->processStream($response, $request);
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function processStream(Response $response, Request $request, int $depth = 0): Generator
    {
        $this->streamFailureTracker = new StreamFailureUsageTracker('anthropic', $depth);
        $this->callsInStart = $this->callsThatCame = [];

        while (! (yield from $this->readStreamValue(fn (): bool => $response->getBody()->eof()))) {
            $event = yield from $this->readStreamValue(fn (): ?array => $this->parseNextSSEEvent($response->getBody()));

            if ($event === null) {
                continue;
            }

            $streamEvent = $this->processEvent($event);

            if ($streamEvent instanceof Generator) {
                foreach ($streamEvent as $event) {
                    yield $event;
                }
            } elseif ($streamEvent instanceof StreamEvent) {
                yield $streamEvent;
            }
        }

        $incomplete = $this->incompleteStreamError();

        if ($incomplete instanceof ErrorEvent) {
            yield $incomplete;
        }

        if (! $this->state->finalUsageReported()) {
            $this->state->markTurnUsageIncomplete();
        }

        $unfinishedBlockEvent = $this->completeUnfinishedBlock();

        if ($unfinishedBlockEvent instanceof StreamEvent) {
            yield $unfinishedBlockEvent;
        }

        $this->finalizeStepUsage();

        $additionalContent = $this->stepAdditionalContent();
        $toolCalls = $this->executableToolCalls();

        // A reply that broke off has reported its error and stores what it had.
        if (! $incomplete instanceof ErrorEvent) {
            try {
                MessageMap::refuseUnsendable(new AssistantMessage($this->state->currentText(), $this->state->finishReason() === FinishReason::ToolCalls ? $toolCalls : [], $additionalContent));
            } catch (PrismException $e) {
                throw $e->withStreamFailureUsage($this->streamFailureUsage());
            }
        }

        if ($this->state->finishReason() === FinishReason::ToolCalls && $toolCalls !== []) {
            yield from $this->handleToolCalls($request, $depth, $toolCalls, $additionalContent);

            return;
        }

        if ($this->state->finishReason() === FinishReason::Pause) {
            yield from $this->handlePause($request, $depth, $additionalContent);

            return;
        }

        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->state->stepUsage(),
            additionalContent: $additionalContent,
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
        );

        yield $this->emitStreamEndEvent($additionalContent);
    }

    /**
     * A body that ends without `message_stop` (a dropped connection, a proxy
     * cutting it short) is not a finished message, and is reported the way
     * Anthropic's own `error` event is: never as Stop. An `error` event already
     * reported it, so it is not reported twice.
     */
    protected function incompleteStreamError(): ?ErrorEvent
    {
        if ($this->state->messageStopped() || $this->state->finishReason() === FinishReason::Error) {
            return null;
        }

        $this->state->withFinishReason(FinishReason::Error);

        return new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: 'incomplete_stream',
            message: 'The stream ended before Anthropic finished the message.',
            recoverable: false,
            failureUsage: $this->streamFailureUsage(),
        );
    }

    /**
     * A stream that ends inside a text or thinking block (an `error` event or a
     * dropped connection) still closes it, so every start has its complete.
     * The block stays out of the step's replay content.
     */
    protected function completeUnfinishedBlock(): TextCompleteEvent|ThinkingCompleteEvent|null
    {
        $event = match ($this->state->currentBlockType()) {
            'text' => $this->handleTextComplete(),
            'thinking' => new ThinkingCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                reasoningId: $this->state->reasoningId()
            ),
            default => null,
        };

        $this->state->resetBlockContext();

        return $event;
    }

    protected function finalizeStepUsage(): void
    {
        if ($this->state->stepUsage() instanceof Usage) {
            $this->state->addUsage($this->state->stepUsage());
        }
    }

    /**
     * The step's replay metadata, built from the streamed content blocks with
     * the same extraction the non-streaming handlers use, filtered by the
     * finish reason the step actually ended with: a step that ended with Error
     * never runs its tools, whatever `stop_reason` arrived after the error, so
     * its replay content leaves out the tool use it never answered.
     *
     * @return array<string, mixed>
     */
    protected function stepAdditionalContent(): array
    {
        return $this->extractAdditionalContent([
            'content' => array_values($this->state->replayableContentBlocks()),
            'stop_reason' => $this->state->stopReason(),
            'stop_details' => $this->state->stopDetails(),
            'usage' => ['iterations' => $this->state->usageIterations()],
        ], $this->state->finishReason());
    }

    /**
     * The calls of the complete `tool_use` blocks produced by the serving
     * model, the same ones its events reported. Tool calls declined before a
     * fallback, or left open by an interrupted stream, are never executed.
     *
     * @return ToolCall[]
     */
    protected function executableToolCalls(): array
    {
        $blocks = $this->state->contentBlocks();
        $lastFallback = ContentBlocks::lastFallbackIndex($blocks);
        $positions = array_keys($blocks);
        $toolCalls = [];

        foreach (array_values($blocks) as $position => $block) {
            $index = $positions[$position];
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }
            if ($lastFallback !== null && $position < $lastFallback) {
                continue;
            }

            if (! $this->state->isContentBlockComplete($index)) {
                continue;
            }

            $toolCall = $this->state->completedToolCall($index);

            if ($toolCall instanceof ToolCall) {
                $toolCalls[] = $toolCall;
            } elseif ($this->state->finishReason() === FinishReason::ToolCalls) {
                throw PrismUnsupportedOverride::unrecordedToolCall()->withStreamFailureUsage($this->streamFailureUsage());
            }
        }

        return $toolCalls;
    }

    /**
     * @return string|array<string, mixed>
     */
    protected function normalizeToolInput(mixed $input): string|array
    {
        if (is_string($input) && $input !== '') {
            return ToolCall::fromStreamedArguments($input);
        }

        return $input === '' || $input === null ? [] : ToolCall::storableArguments($input);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return StreamEvent|Generator<StreamEvent>|null
     */
    protected function processEvent(array $event): StreamEvent|Generator|null
    {
        $this->refuseUnreadable($event);

        return match ($event['type'] ?? null) {
            'message_start' => $this->handleMessageStart($event),
            'content_block_start' => $this->handleContentBlockStart($event),
            'content_block_delta' => $this->handleContentBlockDelta($event),
            'content_block_stop' => $this->handleContentBlockStop($event),
            'message_delta' => $this->handleMessageDelta($event),
            'message_stop' => $this->handleMessageStop($event),
            'error' => $this->handleError($event),
            'ping' => null, // Ignore ping events
            default => null,
        };
    }

    /**
     * What an event brings has to stand where it is read. Elsewhere it would
     * be left out, and a tool call would lack what the provider sent.
     *
     * @param  array<string, mixed>  $event
     *
     * @throws PrismStreamDecodeException
     */
    protected function refuseUnreadable(array $event): void
    {
        if (MessageFields::hidesField($event, ['type']) || MessageFields::misspells($event['type'] ?? null, self::READ_EVENTS)) {
            throw $this->unreadablePiece();
        }

        [$holds, $fields] = match ($event['type'] ?? null) {
            'content_block_start' => ['content_block', ['type', 'id', 'name', 'input']],
            'content_block_delta' => ['delta', ['type', 'partial_json']],
            'message_delta' => ['delta', ['stop_reason']],
            default => [null, []],
        };

        if ($holds === null) {
            return;
        }

        $piece = $event[$holds] ?? [];

        // A block that says nothing could be a call, or take the input of one.
        $emptyBlock = $holds === 'content_block' && is_array($piece) && array_is_list($piece);

        if ($emptyBlock || MessageFields::hidesField($event, [$holds, 'index']) || ! is_array($piece) || MessageFields::misspells($piece['type'] ?? null, [...ContentBlocks::READ_TYPES, 'text_delta', 'thinking_delta', 'signature_delta', 'input_json_delta', 'citations_delta']) || MessageFields::hasForeignKey($piece) || MessageFields::hidesField($piece, $fields)) {
            throw $this->unreadablePiece();
        }
    }

    protected function unreadablePiece(): PrismException
    {
        return PrismStreamDecodeException::unreadablePiece('Anthropic')->withStreamFailureUsage($this->streamFailureUsage());
    }

    /**
     * @param  array<string, mixed>  $event
     * @return Generator<StreamEvent>
     */
    protected function handleMessageStart(array $event): Generator
    {
        $message = $event['message'] ?? [];
        $this->state->withMessageId($message['id'] ?? EventID::generate());
        $this->heldToolCallEvents = [];
        $calls = [];

        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'tool_use') {
                $key = $this->callKey($block);
                $calls[$key] = ($calls[$key] ?? 0) + 1;
            }
        }

        foreach ($calls as $key => $count) {
            $this->callsInStart[$key] = max($count, $this->callsInStart[$key] ?? 0);
        }

        $usageData = $message['usage'] ?? [];

        // The step's usage lives on the state, which is reset between steps,
        // so a start without a usage block never inherits the previous
        // message's numbers. message_delta reconciles it; finalizeStepUsage
        // adds it to the turn's running total once, at the step's end.
        if (! empty($usageData)) {
            $this->state->withStepUsage(new Usage(
                promptTokens: $usageData['input_tokens'] ?? 0,
                completionTokens: $usageData['output_tokens'] ?? 0,
                cacheWriteInputTokens: $usageData['cache_creation_input_tokens'] ?? null,
                cacheReadInputTokens: $usageData['cache_read_input_tokens'] ?? null,
                thoughtTokens: data_get($usageData, 'output_tokens_details.thinking_tokens'),
                cacheWrite5mInputTokens: data_get($usageData, 'cache_creation.ephemeral_5m_input_tokens'),
                cacheWrite1hInputTokens: data_get($usageData, 'cache_creation.ephemeral_1h_input_tokens'),
            ));
        }

        // Only emit StreamStartEvent once per streaming session
        if ($this->state->shouldEmitStreamStart()) {
            $this->state->markStreamStarted();

            yield new StreamStartEvent(
                id: EventID::generate(),
                timestamp: time(),
                model: $message['model'] ?? 'unknown',
                provider: 'anthropic'
            );
        }

        if ($this->state->shouldEmitStepStart()) {
            $this->state->markStepStarted();

            yield new StepStartEvent(
                id: EventID::generate(),
                timestamp: time()
            );
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleContentBlockStart(array $event): ?StreamEvent
    {
        $contentBlock = $event['content_block'] ?? [];

        // A block has an index of its own, and a tool call's block is closed
        // before the next one starts.
        if ($this->state->blockType($event['index'] ?? 0) !== null || $this->state->currentBlockType() === 'tool_use') {
            throw $this->unplacedToolCallPiece();
        }

        if (($contentBlock['type'] ?? null) === 'tool_use') {
            $key = $this->callKey($contentBlock);
            $this->callsThatCame[$key] = ($this->callsThatCame[$key] ?? 0) + 1;
        }

        if (($contentBlock['type'] ?? null) === 'tool_use' && ToolCallIds::isEmpty($contentBlock['id'] ?? null)) {
            $contentBlock['id'] = EventID::generate();
        }

        $this->state->withBlockContext(
            $event['index'] ?? 0,
            $contentBlock['type'] ?? ''
        );
        $this->state->startContentBlock($event['index'] ?? 0, $contentBlock);

        return match ($this->state->currentBlockType()) {
            'text' => new TextStartEvent(
                id: EventID::generate(),
                timestamp: time(),
                messageId: $this->state->messageId()
            ),
            'thinking' => $this->handleThinkingStart(),
            'tool_use' => $this->handleToolUseStart($contentBlock),
            'server_tool_use' => $this->handleProviderToolUseStart($contentBlock),
            'web_search_tool_result' => $this->handleProviderToolResultStart($contentBlock),
            'web_fetch_tool_result' => $this->handleProviderToolResultStart($contentBlock),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleContentBlockDelta(array $event): ?StreamEvent
    {
        $delta = $event['delta'] ?? [];
        $deltaType = $delta['type'] ?? null;
        $index = $event['index'] ?? $this->state->currentBlockIndex() ?? 0;

        $this->refuseMisplacedDelta($index, $deltaType, ! in_array($delta['partial_json'] ?? null, [null, ''], true));

        if ($deltaType === 'input_json_delta' && $this->state->currentBlockType() === 'tool_use' && ! is_string($delta['partial_json'] ?? null)) {
            throw $this->unreadablePiece();
        }

        $this->recordContentBlockDelta($index, $delta);

        return match ([$this->state->currentBlockType(), $deltaType]) {
            ['text', 'text_delta'] => $this->handleTextDelta($delta),
            ['text', 'citations_delta'] => $this->handleCitationsDelta($delta),
            ['thinking', 'thinking_delta'] => $this->handleThinkingDelta($delta),
            ['thinking', 'signature_delta'] => $this->handleSignatureDelta($delta),
            ['tool_use', 'input_json_delta'] => $this->handleToolInputDelta($delta),
            ['server_tool_use', 'input_json_delta'] => $this->handleProviderToolInputDelta($delta),
            default => null,
        };
    }

    /**
     * Tool input belongs to the open block, at its index, and a tool call's
     * block takes nothing else. A piece that holds input and is of no kind
     * Prism knows is input too.
     *
     * @throws PrismStreamDecodeException
     */
    protected function refuseMisplacedDelta(int $index, mixed $deltaType, bool $holdsInput = false): void
    {
        $open = $this->state->currentBlockIndex() === $index;
        $known = in_array($deltaType, ['text_delta', 'thinking_delta', 'signature_delta', 'citations_delta'], true);
        $input = $deltaType === 'input_json_delta' || ($holdsInput && ! $known);
        $toolCall = 'tool_use' === ($open ? $this->state->currentBlockType() : $this->state->blockType($index));

        $misplaced = match (true) {
            $input => ! $open || $this->takesNoInput($this->state->currentBlockType()) || ($toolCall && $deltaType !== 'input_json_delta'),
            $known => $toolCall || (! $open && $this->state->currentBlockType() === 'tool_use'),
            // A piece of a kind Prism does not know, or of none.
            default => $toolCall,
        };

        if ($misplaced) {
            throw $this->unplacedToolCallPiece();
        }
    }

    /** Whether a block of this type never gets tool input. A type Prism does not know can. */
    protected function takesNoInput(?string $type): bool
    {
        return in_array($type, ['text', 'thinking', 'redacted_thinking', 'connector_text', 'fallback', 'compaction', 'container_upload', 'mcp_tool_listing', 'image', 'document', 'search_result'], true) || str_ends_with((string) $type, 'tool_result');
    }

    protected function unplacedToolCallPiece(): PrismException
    {
        return PrismStreamDecodeException::unplacedToolCallPiece('Anthropic')->withStreamFailureUsage($this->streamFailureUsage());
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function recordContentBlockDelta(int $index, array $delta): void
    {
        match ($delta['type'] ?? null) {
            'text_delta' => $this->state->appendContentBlockField($index, 'text', $delta['text'] ?? ''),
            'thinking_delta' => $this->state->appendContentBlockField($index, 'thinking', $delta['thinking'] ?? ''),
            'signature_delta' => $this->state->appendContentBlockField($index, 'signature', $delta['signature'] ?? ''),
            'input_json_delta' => $this->state->appendContentBlockInput($index, ToolCall::appendArgumentFragment('', $delta['partial_json'] ?? '')),
            'citations_delta' => is_array($delta['citation'] ?? null)
                ? $this->state->appendContentBlockCitation($index, $delta['citation'])
                : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleContentBlockStop(array $event): ?StreamEvent
    {
        $index = $event['index'] ?? $this->state->currentBlockIndex() ?? 0;

        if ($this->state->currentBlockType() === 'tool_use' && $this->state->currentBlockIndex() !== $index) {
            throw $this->unplacedToolCallPiece();
        }

        $this->state->completeContentBlock($index);

        $result = match ($this->state->currentBlockType()) {
            'text' => $this->handleTextComplete(),
            'thinking' => new ThinkingCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                reasoningId: $this->state->reasoningId()
            ),
            'tool_use' => $this->holdToolCall($event['index'] ?? $this->state->currentBlockIndex() ?? 0),
            'server_tool_use' => $this->handleProviderToolUseComplete(),
            default => null,
        };

        $this->state->resetBlockContext();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleMessageDelta(array $event): null
    {
        $stopReason = data_get($event, 'delta.stop_reason');

        if (is_string($stopReason)) {
            $this->state->withStopReason($stopReason, data_get($event, 'delta.stop_details'));

            if ($this->state->finishReason() !== FinishReason::Error) {
                $this->state->withFinishReason(FinishReasonMap::map($stopReason));
            }
        }

        $usageData = $event['usage'] ?? [];

        if (is_array($usageData['iterations'] ?? null)) {
            $this->state->withUsageIterations($usageData['iterations']);
        }

        $this->reconcileStepUsage($usageData);

        if (isset($usageData['output_tokens'])) {
            $this->state->markFinalUsageReported();
        }

        return null;
    }

    /**
     * `message_delta` usage is authoritative for every field it carries (after
     * a fallback it describes the serving attempt, not the declined one).
     *
     * @param  array<string, mixed>  $usageData
     */
    protected function reconcileStepUsage(array $usageData): void
    {
        if ($usageData === []) {
            return;
        }

        $current = $this->state->stepUsage() ?? new Usage(0, 0);
        $cacheWriteTotal = $usageData['cache_creation_input_tokens'] ?? $current->cacheWriteInputTokens;
        // A changed total cannot reuse an unreported split from an earlier report.
        $carryCacheWrites = $cacheWriteTotal === $current->cacheWriteInputTokens;

        $this->state->withStepUsage(new Usage(
            promptTokens: $usageData['input_tokens'] ?? $current->promptTokens,
            completionTokens: $usageData['output_tokens'] ?? $current->completionTokens,
            cacheWriteInputTokens: $cacheWriteTotal,
            cacheReadInputTokens: $usageData['cache_read_input_tokens'] ?? $current->cacheReadInputTokens,
            thoughtTokens: data_get($usageData, 'output_tokens_details.thinking_tokens') ?? $current->thoughtTokens,
            cacheWrite5mInputTokens: data_get($usageData, 'cache_creation.ephemeral_5m_input_tokens') ?? ($carryCacheWrites ? $current->cacheWrite5mInputTokens : null),
            cacheWrite1hInputTokens: data_get($usageData, 'cache_creation.ephemeral_1h_input_tokens') ?? ($carryCacheWrites ? $current->cacheWrite1hInputTokens : null),
        ));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    /**
     * @param  array<string, mixed>  $event
     * @return Generator<ToolCallEvent>
     */
    protected function handleMessageStop(array $event): Generator
    {
        $this->state->markMessageStopped();

        if (! $this->state->finishReason() instanceof FinishReason) {
            $this->state->withFinishReason(FinishReason::Stop);
        }

        // A call left open is a lost one, unless the reply reported an error,
        // reached the token limit or was declined: those drop it.
        if ($this->state->currentBlockType() === 'tool_use' && ! in_array($this->state->finishReason(), [FinishReason::Error, FinishReason::Length, FinishReason::Refusal], true)) {
            throw $this->unplacedToolCallPiece();
        }

        if ($this->state->finishReason() !== FinishReason::Error) {
            $this->refuseCallsLeftInStart();
        }

        yield from $this->releaseToolCalls();
    }

    /**
     * Some servers copy the reply into `message_start` and send its blocks as
     * well. A call that stands only there would be left out.
     *
     * @throws PrismStreamDecodeException
     */
    protected function refuseCallsLeftInStart(): void
    {
        foreach ($this->callsInStart as $key => $count) {
            if (($this->callsThatCame[$key] ?? 0) < $count) {
                throw PrismStreamDecodeException::unfinishedToolCall('Anthropic')->withStreamFailureUsage($this->streamFailureUsage());
            }
        }
    }

    /**
     * @param  array<string, mixed>  $block
     */
    protected function callKey(array $block): string
    {
        $id = $block['id'] ?? null;

        return is_string($id) && ! ToolCallIds::isEmpty($id) ? "id {$id}" : '';
    }

    /**
     * A completed tool_use block is reported once its message is complete, so
     * that a call a later fallback block declines is never announced.
     */
    protected function holdToolCall(int $index): null
    {
        $event = $this->handleToolUseComplete();

        if ($event instanceof ToolCallEvent) {
            $this->heldToolCallEvents[$index] = $event;
        }

        return null;
    }

    /**
     * The calls of the complete message: its tool_use blocks after the last
     * fallback block, the ones the serving model made, in block order. A
     * message that ends in an error or is cut short reports none.
     *
     * @return Generator<ToolCallEvent>
     */
    protected function releaseToolCalls(): Generator
    {
        $held = $this->heldToolCallEvents;
        $this->heldToolCallEvents = [];

        if ($this->state->finishReason() === FinishReason::Error) {
            return;
        }

        $blocks = $this->state->contentBlocks();
        $lastFallback = ContentBlocks::lastFallbackIndex($blocks);
        $position = array_flip(array_keys($blocks));
        ksort($held);

        foreach ($held as $index => $event) {
            if ($this->state->isContentBlockComplete($index) && ($lastFallback === null || ($position[$index] ?? -1) > $lastFallback)) {
                yield $event;
            }
        }
    }

    /**
     * Carries the final step's metadata without the replay blobs
     * (`content_blocks`, `thinking_blocks`), which are on `StepFinishEvent`.
     *
     * @param  array<string, mixed>  $stepAdditionalContent
     */
    protected function emitStreamEndEvent(array $stepAdditionalContent = []): StreamEndEvent
    {
        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            // Unknown is null, never zeros: a consumer billing on this must
            // not read a missing or partial total as a cheap call.
            usage: $this->state->turnUsageIncomplete() ? null : $this->state->usage(),
            citations: $this->state->citations() !== [] ? $this->state->citations() : null,
            additionalContent: [
                'thinking' => $stepAdditionalContent['thinking'] ?? null,
                'thinking_signature' => $stepAdditionalContent['thinking_signature'] ?? null,
                ...Arr::only($stepAdditionalContent, ['stop_reason', 'stop_details', 'fallbacks', 'usage_iterations']),
            ]
        );
    }

    /**
     * An `error` event ends Anthropic's stream, so the step ends with Error
     * rather than looking like a complete response.
     *
     * @param  array<string, mixed>  $event
     */
    protected function handleError(array $event): ErrorEvent
    {
        $this->state->withFinishReason(FinishReason::Error);

        return new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: $event['error']['type'] ?? 'unknown_error',
            message: $event['error']['message'] ?? 'Unknown error occurred',
            recoverable: false,
            failureUsage: $this->streamFailureUsage(),
        );
    }

    protected function handleThinkingStart(): ThinkingStartEvent
    {
        $this->state->withReasoningId(EventID::generate());

        return new ThinkingStartEvent(
            id: EventID::generate(),
            timestamp: time(),
            reasoningId: $this->state->reasoningId()
        );
    }

    protected function handleTextComplete(): TextCompleteEvent
    {
        $this->state->markTextCompleted();

        return new TextCompleteEvent(
            id: EventID::generate(),
            timestamp: time(),
            messageId: $this->state->messageId()
        );
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function handleTextDelta(array $delta): ?TextDeltaEvent
    {
        $text = $delta['text'] ?? '';

        if ($text === '') {
            return null;
        }

        $this->state->appendText($text);

        return new TextDeltaEvent(
            id: EventID::generate(),
            timestamp: time(),
            delta: $text,
            messageId: $this->state->messageId()
        );
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function handleCitationsDelta(array $delta): ?CitationEvent
    {
        $citationData = $delta['citation'] ?? null;

        if ($citationData === null) {
            return null;
        }

        // Map citation data using CitationsMapper
        $citation = CitationsMapper::mapCitationFromAnthropic($citationData);

        // Create MessagePartWithCitations for aggregation
        $messagePartWithCitations = new MessagePartWithCitations(
            outputText: $this->state->currentText(),
            citations: [$citation]
        );

        // Store for later aggregation
        $this->state->addCitation($messagePartWithCitations);

        return new CitationEvent(
            id: EventID::generate(),
            timestamp: time(),
            citation: $citation,
            messageId: $this->state->messageId(),
            blockIndex: $this->state->currentBlockIndex()
        );
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function handleThinkingDelta(array $delta): ?ThinkingEvent
    {
        $thinking = $delta['thinking'] ?? '';

        if ($thinking === '') {
            return null;
        }

        $this->state->appendThinking($thinking);

        return new ThinkingEvent(
            id: EventID::generate(),
            timestamp: time(),
            delta: $thinking,
            reasoningId: $this->state->reasoningId()
        );
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function handleSignatureDelta(array $delta): null
    {
        $this->state->appendThinkingSignature($delta['signature'] ?? '');

        return null;
    }

    /**
     * @param  array<string, mixed>  $contentBlock
     */
    protected function handleToolUseStart(array $contentBlock): null
    {
        if ($this->state->currentBlockIndex() !== null) {
            $this->state->addToolCall($this->state->currentBlockIndex(), [
                'id' => $contentBlock['id'],
                'name' => ToolCallIds::receivedName($contentBlock['name'] ?? null),
                // Empty input on the start is a placeholder for the pieces.
                'given' => in_array($contentBlock['input'] ?? null, [null, '', []], true) ? null : $contentBlock['input'],
                'input' => '',
            ]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function handleToolInputDelta(array $delta): ?ToolCallDeltaEvent
    {
        $partialJson = ToolCall::appendArgumentFragment('', $delta['partial_json'] ?? '');

        if ($this->state->currentBlockIndex() !== null && isset($this->state->toolCalls()[$this->state->currentBlockIndex()])) {
            $this->state->appendToolCallInput($this->state->currentBlockIndex(), $partialJson);

            $toolCall = $this->state->toolCalls()[$this->state->currentBlockIndex()];

            return new ToolCallDeltaEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolId: $toolCall['id'],
                toolName: $toolCall['name'],
                delta: $partialJson,
                messageId: $this->state->messageId()
            );
        }

        return null;
    }

    protected function handleToolUseComplete(): ?ToolCallEvent
    {
        if ($this->state->currentBlockIndex() === null || ! isset($this->state->toolCalls()[$this->state->currentBlockIndex()])) {
            return null;
        }

        $toolCall = $this->state->toolCalls()[$this->state->currentBlockIndex()];

        if ($toolCall['given'] !== null && $toolCall['input'] !== '' && ! StatedArguments::same($toolCall['given'], $toolCall['input'])) {
            throw $this->unplacedToolCallPiece();
        }

        $input = $this->normalizeToolInput($toolCall['input'] !== '' ? $toolCall['input'] : ($toolCall['given'] ?? ''));

        $toolCallObj = new ToolCall(
            id: $toolCall['id'],
            name: $toolCall['name'],
            arguments: $input,
            reasoningId: $this->state->reasoningId() !== '' ? $this->state->reasoningId() : null
        );
        $this->state->completeToolCall($this->state->currentBlockIndex(), $toolCallObj);

        return new ToolCallEvent(
            id: EventID::generate(),
            timestamp: time(),
            toolCall: $toolCallObj,
            messageId: $this->state->messageId()
        );
    }

    /**
     * @param  ToolCall[]  $toolCalls
     * @param  array<string, mixed>  $additionalContent
     * @return Generator<StreamEvent>
     */
    protected function handleToolCalls(Request $request, int $depth, array $toolCalls, array $additionalContent): Generator
    {
        $toolResults = [];
        $hasPendingToolCalls = false;
        yield from $this->callToolsAndYieldEventsWithPending($request->tools(), $toolCalls, $this->state->messageId(), $toolResults, $hasPendingToolCalls, $request);

        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->state->stepUsage(),
            additionalContent: $additionalContent,
            finishReason: FinishReason::ToolCalls,
        );

        if ($hasPendingToolCalls) {
            // Client-executed or approval-required tool calls: end the stream
            // with FinishReason::ToolCalls so the consumer resolves and resumes.
            // The step's own usage is already on the StepFinishEvent above;
            // the StreamEndEvent carries the turn's running total.
            yield $this->emitStreamEndEvent($additionalContent);

            return;
        }

        $request->addMessage(new AssistantMessage(
            content: $this->state->currentText(),
            toolCalls: $toolCalls,
            additionalContent: $additionalContent,
        ));

        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        yield from $this->continueOrEnd($request, $depth + 1, $additionalContent);
    }

    /**
     * A long-running server tool paused the turn (`pause_turn`). The paused
     * assistant content goes back unchanged so the model can resume the turn.
     *
     * @param  array<string, mixed>  $additionalContent
     * @return Generator<StreamEvent>
     */
    protected function handlePause(Request $request, int $depth, array $additionalContent): Generator
    {
        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->state->stepUsage(),
            additionalContent: $additionalContent,
            finishReason: FinishReason::Pause,
        );

        $request->addMessage(new AssistantMessage(
            content: $this->state->currentText(),
            additionalContent: $additionalContent,
        ));

        yield from $this->continueOrEnd($request, $depth + 1, $additionalContent);
    }

    /**
     * @param  array<string, mixed>  $additionalContent
     * @return Generator<StreamEvent>
     */
    protected function continueOrEnd(Request $request, int $depth, array $additionalContent): Generator
    {
        if ($depth < $request->maxSteps()) {
            $this->state->reset();
            $nextResponse = $this->sendRequest($request);
            yield from $this->processStream($nextResponse, $request, $depth);

            return;
        }

        yield $this->emitStreamEndEvent($additionalContent);
    }

    /**
     * @param  array<string, mixed>  $contentBlock
     */
    protected function handleProviderToolUseStart(array $contentBlock): ProviderToolEvent
    {
        if ($this->state->currentBlockIndex() !== null) {
            $this->state->addProviderToolCall($this->state->currentBlockIndex(), [
                'type' => $contentBlock['type'] ?? 'server_tool_use',
                'id' => $contentBlock['id'] ?? EventID::generate(),
                'name' => $contentBlock['name'] ?? 'unknown',
                'input' => '',
            ]);
        }

        return new ProviderToolEvent(
            id: EventID::generate(),
            timestamp: time(),
            toolType: $contentBlock['name'] ?? 'unknown',
            status: 'started',
            itemId: $contentBlock['id'],
            data: $contentBlock,
        );
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    protected function handleProviderToolInputDelta(array $delta): null
    {
        $partialJson = $delta['partial_json'] ?? '';

        if ($this->state->currentBlockIndex() !== null && isset($this->state->providerToolCalls()[$this->state->currentBlockIndex()])) {
            $this->state->appendProviderToolCallInput($this->state->currentBlockIndex(), $partialJson);
        }

        return null;
    }

    protected function handleProviderToolUseComplete(): ?ProviderToolEvent
    {
        if ($this->state->currentBlockIndex() === null || ! isset($this->state->providerToolCalls()[$this->state->currentBlockIndex()])) {
            return null;
        }

        $providerToolCall = $this->state->providerToolCalls()[$this->state->currentBlockIndex()];

        return new ProviderToolEvent(
            id: EventID::generate(),
            timestamp: time(),
            toolType: $providerToolCall['name'],
            status: 'completed',
            itemId: $providerToolCall['id'],
            data: $providerToolCall,
        );
    }

    /**
     * @param  array<string, mixed>  $contentBlock
     */
    protected function handleProviderToolResultStart(array $contentBlock): ?ProviderToolEvent
    {
        if ($this->state->currentBlockIndex() !== null) {
            $this->state->addProviderToolResult($this->state->currentBlockIndex(), $contentBlock);
        }

        return new ProviderToolEvent(
            id: EventID::generate(),
            timestamp: time(),
            toolType: $contentBlock['type'],
            status: 'result_received',
            itemId: $contentBlock['tool_use_id'] ?? EventID::generate(),
            data: $contentBlock,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseNextSSEEvent(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);
        $line = trim($line);

        if ($line === '' || $line === '0') {
            return null;
        }

        if (str_starts_with($line, 'event:')) {
            return $this->parseEventChunk($line, $stream);
        }

        if (str_starts_with($line, 'data:')) {
            return $this->parseDataChunk($line);
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseEventChunk(string $line, StreamInterface $stream): ?array
    {
        $eventType = trim(substr($line, strlen('event:')));

        if ($eventType === 'ping') {
            return ['type' => 'ping'];
        }

        $dataLine = $this->readLine($stream);
        $dataLine = trim($dataLine);

        if ($dataLine === '' || $dataLine === '0' || ! str_starts_with($dataLine, 'data:')) {
            return ['type' => $eventType];
        }

        return $this->parseJsonData($dataLine, $eventType);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseDataChunk(string $line): ?array
    {
        $jsonData = trim(substr($line, strlen('data:')));

        if (in_array($jsonData, ['', '0', '[DONE]', 'DONE'], true)) {
            return null;
        }

        return $this->parseJsonData($jsonData);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseJsonData(string $jsonDataLine, ?string $eventType = null): ?array
    {
        $jsonData = trim(str_starts_with($jsonDataLine, 'data:')
            ? substr($jsonDataLine, strlen('data:'))
            : $jsonDataLine);

        if ($jsonData === '' || $jsonData === '0') {
            return $eventType ? ['type' => $eventType] : null;
        }

        try {
            $data = json_decode($jsonData, true, flags: JSON_THROW_ON_ERROR);

            // An event that says nothing is none, or the one its name says.
            if (in_array($data, [null, '', []], true)) {
                return $eventType ? ['type' => $eventType] : null;
            }

            if (! is_array($data) || array_is_list($data)) {
                throw PrismStreamDecodeException::unreadablePiece('Anthropic');
            }

            if ($eventType) {
                $data['type'] = $eventType;
            }

            return $data;
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('Anthropic', $e))->withStreamFailureUsage($this->streamFailureUsage());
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

    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        /** @var Response $response */
        $response = $this->client
            ->withOptions(['stream' => true])
            ->post('messages', RequestPayloadMap::stream($request));

        return $response;
    }
}
