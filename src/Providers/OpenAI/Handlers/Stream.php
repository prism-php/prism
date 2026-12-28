<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Exceptions\PrismUnsupportedOverride;
use Prism\Prism\Providers\OpenAI\Concerns\BuildsRequestBody;
use Prism\Prism\Providers\OpenAI\Concerns\MapsFinishReason;
use Prism\Prism\Providers\OpenAI\Concerns\MapsUsage;
use Prism\Prism\Providers\OpenAI\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Providers\OpenAI\Support\ResponsesEvent;
use Prism\Prism\Providers\OpenAI\ValueObjects\OpenAIStreamState;
use Prism\Prism\Streaming\EventID;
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
use Prism\Prism\Streaming\StreamFailureUsageTracker;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use Throwable;

class Stream
{
    use BuildsRequestBody;
    use CallsTools;
    use MapsFinishReason;
    use MapsUsage;
    use ProcessRateLimits;
    use TracksStreamFailureUsage;

    /** Methods this handler had: a subclass that still defines one relies on a call that no longer comes. */
    protected const REMOVED_METHODS = ['mapToolCalls', 'extractToolCalls', 'hasToolCalls', 'isToolCallComplete', 'getCompletedToolCall', 'toolCallIndex', 'markToolCallComplete'];

    /** The same for the state, which no longer holds the calls of these streams. */
    protected const UNUSED_STATE_METHODS = ['completedToolCalls', 'toolCalls', 'addToolCall', 'updateToolCall'];

    protected OpenAIStreamState $state;

    /** @var array<string, mixed>|null the finished call that captureOutputItem() has yet to receive */
    protected ?array $callToCapture = null;

    protected bool $callAltered = false;

    public function __construct(protected PendingRequest $client)
    {
        $this->state = new OpenAIStreamState;
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        // Before the approvals: nothing runs for a class whose check would be skipped.
        $this->refuseRemovedMethods();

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

        $this->state->reset()->withMessageId(EventID::generate());
        $this->callAltered = false;
        $reasoningItems = [];

        while (! (yield from $this->readStreamValue(fn (): bool => $response->getBody()->eof()))) {
            $data = yield from $this->readStreamValue(fn (): ?array => $this->parseNextDataLine($response->getBody()));

            if ($data === null) {
                continue;
            }

            if ($data['type'] === 'error') {
                $code = data_get($data, 'error.code', 'unknown_error');
                $message = data_get($data, 'error.message', 'No error message provided');

                if ($code === 'rate_limit_exceeded') {
                    throw (new PrismRateLimitedException([]))->withStreamFailureUsage($this->streamFailureUsage());
                }

                throw (new PrismException(sprintf(
                    'Sending to model %s failed. Code: %s. Message: %s',
                    $request->model(),
                    $code,
                    $message
                )))->withStreamFailureUsage($this->streamFailureUsage());
            }

            if ($data['type'] === 'response.created' && $this->state->shouldEmitStreamStart()) {
                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: $data['response']['model'] ?? 'unknown',
                    provider: 'openai',
                );

                $this->state->markStreamStarted();

                continue;
            }

            if ($this->state->shouldEmitStepStart()) {
                $this->state->markStepStarted();

                yield new StepStartEvent(
                    id: EventID::generate(),
                    timestamp: time()
                );
            }

            $this->callToCapture = $this->finishedCall($data);
            $this->captureOutputItem($data);
            $this->callAltered = $this->callAltered || $this->callToCapture !== null;

            if ($this->isToolCallData($data)) {
                yield from $this->handleToolCallData($data, $reasoningItems);

                continue;
            }

            if ($this->isRefusalEvent($data)) {
                $this->captureRefusal($data);

                continue;
            }

            if ($this->hasReasoningSummaryDelta($data)) {
                $reasoningDelta = $this->extractReasoningSummaryDelta($data);

                if ($reasoningDelta !== '') {
                    if ($this->state->reasoningId() === '') {
                        $this->state->withReasoningId(EventID::generate());
                        yield new ThinkingStartEvent(
                            id: EventID::generate(),
                            timestamp: time(),
                            reasoningId: $this->state->reasoningId()
                        );
                    }

                    $this->state->appendThinking($reasoningDelta);

                    yield new ThinkingEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        delta: $reasoningDelta,
                        reasoningId: $this->state->reasoningId()
                    );
                }

                continue;
            }

            if (data_get($data, 'type') === 'response.output_item.done') {
                $item = data_get($data, 'item', []);
                $itemType = data_get($item, 'type', '');

                if ($itemType !== 'function_call' && str_ends_with((string) $itemType, '_call')) {
                    yield new ProviderToolEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        toolType: $itemType,
                        status: 'completed',
                        itemId: data_get($item, 'id', ''),
                        data: $item
                    );

                    continue;
                }
            }

            if ($this->hasReasoningItems($data)) {
                $reasoningItems = $this->extractReasoningItems($data, $reasoningItems);

                if ($this->state->reasoningId() !== '') {
                    yield new ThinkingCompleteEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        reasoningId: $this->state->reasoningId()
                    );
                    $this->state->withReasoningId('');
                }

                continue;
            }

            $type = (string) data_get($data, 'type', '');

            if (str_starts_with($type, 'response.') && str_contains($type, '_call.')) {
                $parts = explode('.', $type, 3);

                if (count($parts) === 3 && str_ends_with($parts[1], '_call')) {
                    $toolType = $parts[1];
                    $status = $parts[2];

                    yield new ProviderToolEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        toolType: $toolType,
                        status: $status,
                        itemId: data_get($data, 'item_id', ''),
                        data: $data
                    );

                    continue;
                }
            }

            $content = $this->extractOutputTextDelta($data);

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

            if (data_get($data, 'type') === 'response.output_text.done' && $this->state->hasTextStarted()) {
                $this->state->markTextCompleted();

                yield new TextCompleteEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    messageId: $this->state->messageId()
                );
            }

            if ($this->isTerminalEvent($data)) {
                yield from $this->handleTerminalEvent($data);
            }
        }

        yield from $this->completeOpenBlocks();

        if ($this->shouldExecuteToolCalls()) {
            if ($this->callAltered) {
                throw PrismUnsupportedOverride::alteredToolCall()->withStreamFailureUsage($this->streamFailureUsage());
            }

            $this->refuseUnsendable($this->state->functionCalls()->toolCalls());

            yield from $this->handleToolCalls($request, $depth);

            return;
        }

        $this->refuseUnsendable([]);

        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->finishStepUsage(),
            additionalContent: $this->stepAdditionalContent(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            droppedToolCallIds: $this->state->functionCalls()->droppedIds(),
        );

        yield $this->emitStreamEndEvent();
    }

    /**
     * @param  ToolCall[]  $toolCalls
     *
     * @throws PrismException
     */
    protected function refuseUnsendable(array $toolCalls): void
    {
        try {
            MessageMap::refuseUnsendable(new AssistantMessage($this->state->currentText(), $toolCalls, $this->stepAdditionalContent()));
        } catch (PrismException $e) {
            throw $e->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * A response that fails or a stream that drops before its `.done` events
     * still closes the reasoning and text it started.
     *
     * @return Generator<StreamEvent>
     */
    protected function completeOpenBlocks(): Generator
    {
        if ($this->state->reasoningId() !== '') {
            yield new ThinkingCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                reasoningId: $this->state->reasoningId()
            );

            $this->state->withReasoningId('');
        }

        if ($this->state->hasTextStarted()) {
            $this->state->markTextCompleted();

            yield new TextCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                messageId: $this->state->messageId()
            );
        }
    }

    protected function emitStreamEndEvent(): StreamEndEvent
    {
        $terminalResponse = $this->state->terminalResponse();

        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage() ?? new Usage(0, 0),
            additionalContent: Arr::whereNotNull([
                'response_id' => $this->state->metadata()['response_id'] ?? null,
                'reasoningSummaries' => $this->state->thinkingSummaries() === [] ? null : $this->state->thinkingSummaries(),
                'phase' => OutputItems::phase($this->state->outputItems()),
                'refusal' => $this->state->refusal(),
                'status' => $terminalResponse['status'] ?? null,
                'incomplete_details' => $terminalResponse['incomplete_details'] ?? null,
            ])
        );
    }

    /**
     * The usage this step's terminal event reported, for its StepFinishEvent.
     *
     * Also advances the state's step snapshot, so the client-executed tool path
     * (yieldToolCallsFinishEvents, which reads takeStepUsage()) hands its step
     * only that step's usage rather than every earlier step's as well.
     */
    protected function finishStepUsage(): ?Usage
    {
        $this->state->takeStepUsage();

        return $this->state->stepUsage();
    }

    /**
     * @return array<string, mixed>
     */
    protected function stepAdditionalContent(): array
    {
        return [
            ...OutputItems::replayContent($this->state->outputItems(), $this->state->finishReason() ?? FinishReason::Stop),
            ...Arr::whereNotNull(['refusal' => $this->state->refusal()]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function isTerminalEvent(array $data): bool
    {
        return in_array(data_get($data, 'type'), [
            'response.completed',
            'response.incomplete',
            'response.failed',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Generator<StreamEvent>
     */
    protected function handleTerminalEvent(array $data): Generator
    {
        /** @var array<string, mixed> $response */
        $response = data_get($data, 'response') ?? [];

        $this->state->withTerminalResponse($response);
        $this->state->withMetadata(['response_id' => data_get($response, 'id')]);

        if (is_array(data_get($response, 'usage'))) {
            $stepUsage = $this->mapUsage($response);

            $this->state->withStepUsage($stepUsage);
            $this->state->addUsage($stepUsage);
        }

        if (OutputItems::isUnfinished($response['status'] ?? null) && ($this->state->functionCalls()->inOrder() !== [] || OutputItems::hasFunctionCall(is_array($response['output'] ?? null) ? $response['output'] : []))) {
            throw PrismStreamDecodeException::unfinishedToolCall('OpenAI')->withStreamFailureUsage($this->streamFailureUsage());
        }

        $completed = data_get($data, 'type') === 'response.completed' && ($response['status'] ?? 'completed') === 'completed';
        $toolCalls = $completed ? $this->finishToolCalls($response) : [];
        $this->state->withFinishReason($this->mapTerminalFinishReason($response, $completed));

        foreach ($toolCalls as $toolCall) {
            yield $this->toolCallEvent($toolCall);
        }

        if (data_get($data, 'type') === 'response.failed') {
            yield new ErrorEvent(
                id: EventID::generate(),
                timestamp: time(),
                errorType: (string) data_get($response, 'error.code', 'response_failed'),
                message: (string) data_get($response, 'error.message', 'The response failed.'),
                recoverable: false,
                metadata: Arr::whereNotNull(['response_id' => data_get($response, 'id')]),
                failureUsage: $this->streamFailureUsage(),
            );
        }
    }

    /**
     * Every call of a completed response is finished, or the stream fails. In
     * one that leaves its status out, each needs a finished item of its own,
     * and a completed call must be listed last. One in which the model declined
     * or that names the token limit has only the finished calls and, with a
     * status, those it lists.
     *
     * @param  array<string, mixed>  $response
     * @return list<ToolCall> the calls that were not reported before
     */
    protected function finishToolCalls(array $response): array
    {
        $calls = $this->state->functionCalls();
        $output = is_array($response['output'] ?? null) ? $response['output'] : [];
        $endedEarly = $this->state->refusal() !== null || OutputItems::refusal($output) !== null || OutputItems::namesTokenLimit($response);

        try {
            // Without a status of the response, the item it lists last says
            // whether its calls are finished, and each by its own item.
            $statusLeftOut = ($response['status'] ?? null) === null;
            $given = ! $statusLeftOut || $this->mapFinishReason($response) === FinishReason::ToolCalls;

            if (! $given && ! $endedEarly) {
                $calls->refuseOpened();

                if ($calls->inOrder() !== []) {
                    throw PrismStreamDecodeException::toolCallNotLast('OpenAI');
                }

                $calls->refuseLost($output);

                return [];
            }

            $calls->finishListed($given ? $output : [], $endedEarly, $statusLeftOut);

            if ($endedEarly) {
                $calls->cutOffLast();
            }

            return $given ? $calls->settle() : [];
        } catch (PrismException $e) {
            throw $e->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * @param  array<string, mixed>  $response
     */
    protected function mapTerminalFinishReason(array $response, bool $completed): FinishReason
    {
        // Some servers leave the status out; the event itself says it then.
        $statusLeftOut = $completed && ($response['status'] ?? null) === null;
        $finishReason = $this->mapFinishReason($response);
        $calls = $this->state->functionCalls()->toolCalls() !== [];

        if ($statusLeftOut && ! $calls && $finishReason === FinishReason::Unknown) {
            $finishReason = FinishReason::Stop;
        }

        if (($statusLeftOut || data_get($response, 'status') === 'completed') && $this->state->refusal() !== null) {
            return FinishReason::Refusal;
        }

        if ($finishReason === FinishReason::Refusal) {
            return $finishReason;
        }

        if (! $calls) {
            return $completed && OutputItems::namesTokenLimit($response) && $this->state->functionCalls()->droppedIds() !== []
                ? FinishReason::Length
                : $finishReason;
        }

        // The calls the stream finished run whether or not the completed
        // response lists them, and never when it did not complete. One without
        // a status must list a finished call last.
        return match (true) {
            $statusLeftOut => $finishReason,
            $completed => FinishReason::ToolCalls,
            $finishReason === FinishReason::ToolCalls => FinishReason::Unknown,
            default => $finishReason,
        };
    }

    protected function shouldExecuteToolCalls(): bool
    {
        return $this->state->finishReason() === FinishReason::ToolCalls
            && $this->state->functionCalls()->toolCalls() !== [];
    }

    /** @throws PrismUnsupportedOverride */
    protected function refuseRemovedMethods(): void
    {
        foreach (self::REMOVED_METHODS as $method) {
            if (method_exists($this, $method)) {
                throw PrismUnsupportedOverride::removedMethod('handler', $method);
            }
        }

        foreach (self::UNUSED_STATE_METHODS as $method) {
            if (method_exists($this->state, $method) && ! in_array((new ReflectionMethod($this->state, $method))->getDeclaringClass()->getName(), [OpenAIStreamState::class, StreamState::class], true)) {
                throw PrismUnsupportedOverride::removedMethod('state', $method);
            }
        }
    }

    /**
     * What decides whether and how a finished call runs; null for any other event.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    protected function finishedCall(array $data): ?array
    {
        $item = $data['item'] ?? null;

        if (($data['type'] ?? null) !== 'response.output_item.done' || ! is_array($item) || ($item['type'] ?? null) !== 'function_call' || ($item['status'] ?? 'completed') !== 'completed') {
            return null;
        }

        return ['name' => $item['name'] ?? null, 'arguments' => $item['arguments'] ?? null, 'call_id' => $item['call_id'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function captureOutputItem(array $data): void
    {
        if ($this->callToCapture !== null && $this->finishedCall($data) === $this->callToCapture) {
            $this->callToCapture = null;
        }

        if (is_array($data['item'] ?? null) && ($data['item']['type'] ?? null) !== 'function_call') {
            try {
                $this->state->functionCalls()->otherItem($data['item']['id'] ?? null);
            } catch (PrismException $e) {
                throw $e->withStreamFailureUsage($this->streamFailureUsage());
            }
        }

        if (data_get($data, 'type') !== 'response.output_item.done') {
            return;
        }

        $item = data_get($data, 'item');

        if (! OutputItems::isReplayable($item)) {
            return;
        }

        /** @var array<string, mixed> $item */
        if ($item['type'] === 'function_call') {
            // Kept by the call it finishes, which replays it with its own values.
            return;
        }

        $this->state->addOutputItem(
            (int) data_get($data, 'output_index', count($this->state->outputItems())),
            OutputItems::normalize($item),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function isRefusalEvent(array $data): bool
    {
        return in_array(data_get($data, 'type'), [
            'response.refusal.delta',
            'response.refusal.done',
        ], true);
    }

    /**
     * Deltas accumulate per content part; the done event replaces them, so the
     * final refusal text is never counted twice.
     *
     * @param  array<string, mixed>  $data
     */
    protected function captureRefusal(array $data): void
    {
        $partKey = sprintf('%s:%s', data_get($data, 'item_id', ''), data_get($data, 'content_index', 0));

        if (data_get($data, 'type') === 'response.refusal.done') {
            $this->state->withRefusal($partKey, (string) data_get($data, 'refusal', ''));

            return;
        }

        $this->state->appendRefusal($partKey, (string) data_get($data, 'delta', ''));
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

        if ($line === '[DONE]') {
            return null;
        }

        try {
            return ResponsesEvent::readable(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('OpenAI', $e))->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * Everything the stream says about a function call goes to the step's one
     * record of its calls. The event is given once, when the arguments are
     * certain; nothing runs before the response is complete.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $reasoningItems
     * @return Generator<StreamEvent>
     */
    protected function handleToolCallData(array $data, array $reasoningItems): Generator
    {
        $calls = $this->state->functionCalls();
        // The most recent reasoning item, if any, is the one that led to a new call.
        $reasoning = $reasoningItems === [] ? null : end($reasoningItems);

        try {
            switch ($data['type']) {
                case 'response.output_item.added':
                    $calls->open($data, $reasoning);

                    return;
                case 'response.function_call_arguments.delta':
                    $call = $calls->placeArguments($data);
                    $delta = ToolCall::appendArgumentFragment('', $data['delta'] ?? '');
                    $call->append($delta);

                    yield new ToolCallDeltaEvent(
                        id: EventID::generate(), timestamp: time(), toolId: $call->id, toolName: $call->name(),
                        delta: $delta, messageId: $this->state->messageId()
                    );

                    return;
                case 'response.function_call_arguments.done':
                    $call = $calls->placeArguments($data);
                    $call->finish($data['arguments'] ?? null);
                    break;
                case 'response.output_item.done':
                    if (($data['item']['status'] ?? 'completed') !== 'completed') {
                        $calls->leaveUnfinished($data);

                        return;
                    }

                    $call = $calls->placeFinishedItem($data, $reasoning);
                    $call->finish(data_get($data, 'item.arguments'), $data['item']);
                    break;
                default:
                    return;
            }

            $toolCall = $call->settle();
        } catch (PrismException $e) {
            throw $e->withStreamFailureUsage($this->streamFailureUsage());
        }

        if ($toolCall instanceof ToolCall) {
            yield $this->toolCallEvent($toolCall);
        }
    }

    protected function toolCallEvent(ToolCall $toolCall): ToolCallEvent
    {
        return new ToolCallEvent(
            id: EventID::generate(),
            timestamp: time(),
            toolCall: $toolCall,
            messageId: $this->state->messageId()
        );
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function handleToolCalls(Request $request, int $depth): Generator
    {
        $mappedToolCalls = $this->state->functionCalls()->toolCalls();
        $toolResults = [];
        $hasPendingToolCalls = false;
        yield from $this->callToolsAndYieldEventsWithPending($request->tools(), $mappedToolCalls, $this->state->messageId(), $toolResults, $hasPendingToolCalls, $request);

        if ($hasPendingToolCalls) {
            // Client-executed or approval-required tool calls: end the stream
            // with FinishReason::ToolCalls so the consumer resolves and resumes.
            $this->state->markStepFinished();
            yield from $this->yieldToolCallsFinishEvents($this->state, $this->state->functionCalls()->droppedIds());

            return;
        }

        // Emit step finish after tool calls
        $this->state->markStepFinished();
        $stepAdditionalContent = $this->stepAdditionalContent();

        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $this->finishStepUsage(),
            additionalContent: $stepAdditionalContent,
            finishReason: FinishReason::ToolCalls,
            droppedToolCallIds: $this->state->functionCalls()->droppedIds(),
        );

        $request->addMessage(new AssistantMessage(
            content: $this->state->currentText(),
            toolCalls: $mappedToolCalls,
            additionalContent: $stepAdditionalContent,
        ));
        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        $depth++;

        if ($depth < $request->maxSteps()) {
            $nextResponse = $this->sendRequest($request);

            yield from $this->processStream($nextResponse, $request, $depth);
        } else {
            yield $this->emitStreamEndEvent();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function isToolCallData(array $data): bool
    {
        return data_get($data, 'item.type') === 'function_call' || in_array(data_get($data, 'type'), [
            'response.function_call_arguments.delta',
            'response.function_call_arguments.done',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasReasoningItems(array $data): bool
    {
        $type = data_get($data, 'type', '');

        return $type === 'response.output_item.done' && data_get($data, 'item.type') === 'reasoning';
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $reasoningItems
     * @return array<int, array<string, mixed>>
     */
    protected function extractReasoningItems(array $data, array $reasoningItems): array
    {
        if (data_get($data, 'type') === 'response.output_item.done' && data_get($data, 'item.type') === 'reasoning') {
            $index = (int) data_get($data, 'output_index', count($reasoningItems));

            $reasoningItems[$index] = [
                'id' => data_get($data, 'item.id'),
                'summary' => data_get($data, 'item.summary', []),
            ];
        }

        return $reasoningItems;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasReasoningSummaryDelta(array $data): bool
    {
        $type = data_get($data, 'type', '');

        return $type === 'response.reasoning_summary_text.delta';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractReasoningSummaryDelta(array $data): string
    {
        if (data_get($data, 'type') === 'response.reasoning_summary_text.delta') {
            return (string) data_get($data, 'delta', '');
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractOutputTextDelta(array $data): string
    {
        if (data_get($data, 'type') === 'response.output_text.delta') {
            return (string) data_get($data, 'delta', '');
        }

        return '';
    }

    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        /** @var Response $response */
        $response = $this
            ->client
            ->withOptions(['stream' => true])
            ->post(
                'responses',
                array_merge(['stream' => true], $this->buildRequestBody($request)),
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
}
