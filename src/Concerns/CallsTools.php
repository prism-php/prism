<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use Generator;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Support\MultipleItemsFoundException;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Exceptions\PrismStepRefused;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ArtifactEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\CallsWithoutCallId;
use Prism\Prism\Support\ConcurrentToolFailure;
use Prism\Prism\Support\EmptyApprovalId;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\Support\ReplyAfterApproval;
use Prism\Prism\Support\ResultsOfCalls;
use Prism\Prism\Support\ShownStep;
use Prism\Prism\Support\StoredArguments;
use Prism\Prism\Support\StoredEntries;
use Prism\Prism\Support\StoredResults;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Support\ToolCallIdText;
use Prism\Prism\Support\ToolResultClassifier;
use Prism\Prism\Support\ToolResultText;
use Prism\Prism\Support\UnclearQuestion;
use Prism\Prism\Telemetry\Telemetry;
use Prism\Prism\Telemetry\TelemetryContext;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\StepContext;
use Prism\Prism\ValueObjects\StepRejection;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;
use ReflectionMethod;
use RuntimeException;
use Throwable;

trait CallsTools
{
    /**
     * The denial a gated call receives when its step repeats a call id.
     */
    protected const REPEATED_CALL_ID_REASON = 'Tool call was not run because another call in this step has the same id';

    /**
     * The denial a gated call of an earlier step receives when a later step
     * with tool calls follows it before it has a result. Only the newest step
     * is resumed, so a decision can never reach it.
     */
    protected const REPLACED_STEP_REASON = 'Tool call was not run because a later step replaced it';

    /** What an approved call of an earlier step receives when it has no result. */
    protected const NO_STORED_RESULT_REASON = 'Tool call has no stored result, it may have run';

    /** @var ToolApprovalRequest[] */
    private array $stepApprovalRequests = [];

    /**
     * Execute tools and return results (for non-streaming handlers).
     *
     * This path has no way to stop for a human, so it refuses a call to a
     * client-executed or approval-required tool rather than running it. Azure
     * streaming called it and ran approval-required tools unasked; any handler
     * that can meet a marked tool must use callToolsWithPending() or
     * callToolsAndYieldEventsWithPending() and end the turn on ToolCalls.
     *
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @return ToolResult[]
     *
     * @throws PrismException when a call targets a client-executed or approval-required tool
     */
    protected function callTools(array $tools, array $toolCalls, StructuredRequest|TextRequest|null $request = null): array
    {
        $hasPendingToolCalls = false;
        $approvalRequiredToolCalls = [];
        $this->filterServerExecutedToolCalls($tools, $toolCalls, $hasPendingToolCalls, $approvalRequiredToolCalls);

        if ($hasPendingToolCalls) {
            throw new PrismException('Refusing to run a client-executed or approval-required tool on a path that cannot pause for it; use callToolsWithPending().');
        }

        $toolResults = [];

        // Consume generator to execute all tools and collect results
        foreach ($this->callToolsAndYieldEvents($tools, $toolCalls, EventID::generate(), $toolResults, $request) as $event) {
            // Events are discarded for non-streaming handlers
        }

        return $toolResults;
    }

    /**
     * Execute tools honoring client-executed and approval-required markers.
     *
     * Marked tool calls are NOT executed: $hasPendingToolCalls is set so the
     * handler stops its loop, and approval requests are collected into
     * $approvalRequests for correlation on resume.
     *
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @param  ToolApprovalRequest[]  $approvalRequests
     * @return ToolResult[]
     */
    protected function callToolsWithPending(array $tools, array $toolCalls, bool &$hasPendingToolCalls, array &$approvalRequests, StructuredRequest|TextRequest|null $request = null): array
    {
        $toolResults = [];

        foreach ($this->callToolsAndYieldEventsWithPending($tools, $toolCalls, EventID::generate(), $toolResults, $hasPendingToolCalls, $request) as $event) {
            if ($event instanceof ToolApprovalRequestEvent) {
                $approvalRequests[] = $event->approvalRequest();
            }
        }

        $this->stepApprovalRequests = $approvalRequests;

        return $toolResults;
    }

    /**
     * The approval requests the last callToolsWithPending() issued, for the
     * Step the handler builds next. Taking them clears them, so a later step
     * of the same run cannot carry them again.
     *
     * A non-streaming response hands pending approvals back on its last step
     * (and, for text, on the assistant message the ResponseBuilder appends to
     * $response->messages). A handler that built its Step without them made
     * the documented resume find no request, so every approval was denied by
     * default and the approved tool never ran (G-352). Every non-streaming
     * handler that calls callToolsWithPending() passes this to its Step.
     *
     * @return ToolApprovalRequest[]
     */
    protected function approvalRequestsForStep(): array
    {
        $approvalRequests = $this->stepApprovalRequests;
        $this->stepApprovalRequests = [];

        return $approvalRequests;
    }

    /**
     * Generate tool execution events and collect results (for streaming handlers).
     *
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @param  ToolResult[]  $toolResults  Results are collected into this array by reference
     * @return Generator<ToolResultEvent|ArtifactEvent|ToolApprovalRequestEvent>
     */
    protected function callToolsAndYieldEvents(array $tools, array $toolCalls, string $messageId, array &$toolResults, StructuredRequest|TextRequest|null $request = null): Generator
    {
        $hasPendingToolCalls = false;

        yield from $this->yieldToolEvents($tools, $toolCalls, $messageId, $toolResults, $hasPendingToolCalls, filterPending: false, request: $request);
    }

    /**
     * Streaming variant honoring client-executed and approval-required markers.
     *
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @param  ToolResult[]  $toolResults  Results are collected into this array by reference
     * @return Generator<ToolResultEvent|ArtifactEvent|ToolApprovalRequestEvent>
     */
    protected function callToolsAndYieldEventsWithPending(array $tools, array $toolCalls, string $messageId, array &$toolResults, bool &$hasPendingToolCalls, StructuredRequest|TextRequest|null $request = null): Generator
    {
        yield from $this->yieldToolEvents($tools, $toolCalls, $messageId, $toolResults, $hasPendingToolCalls, filterPending: true, request: $request);
    }

    /**
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @param  ToolResult[]  $toolResults
     * @return Generator<ToolResultEvent|ArtifactEvent|ToolApprovalRequestEvent>
     */
    protected function yieldToolEvents(array $tools, array $toolCalls, string $messageId, array &$toolResults, bool &$hasPendingToolCalls, bool $filterPending, StructuredRequest|TextRequest|null $request = null): Generator
    {
        $approvalRequiredToolCalls = [];

        $rejection = $this->admitStep($toolCalls, $request);

        if ($rejection instanceof StepRejection) {
            yield from $this->rejectStep($toolCalls, $rejection, $messageId, $toolResults);

            return;
        }

        if ($this->malformedCallWithholdsStep($tools, $toolCalls)) {
            yield from $this->refuseStep($toolCalls, $messageId, $toolResults);

            return;
        }

        $executableToolCalls = $filterPending
            ? $this->filterServerExecutedToolCalls($tools, $toolCalls, $hasPendingToolCalls, $approvalRequiredToolCalls)
            : $toolCalls;

        $groupedToolCalls = $this->groupToolCallsByConcurrency($tools, $executableToolCalls);

        $executionResults = $this->executeToolsWithConcurrency($tools, $groupedToolCalls, $messageId);

        // This tool batch belongs to the current step; advance the telemetry
        // step cursor so the next step's tools are tagged one step later.
        Telemetry::advanceStep(Telemetry::current());

        foreach (collect($executionResults)->keys()->sort() as $index) {
            $result = $executionResults[$index];

            $toolResults[] = $result['toolResult'];

            foreach ($result['events'] as $event) {
                yield $event;
            }
        }

        foreach ($approvalRequiredToolCalls as $toolCall) {
            yield new ToolApprovalRequestEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolCall: $toolCall,
                messageId: $messageId,
                approvalId: EventID::generate('apr'),
                // Set here, where the call was parsed by this version, and
                // nowhere else.
                argumentsFormat: ToolApprovalRequest::ARGUMENTS_AS_SENT,
            );
        }
    }

    /**
     * Admit a step whole before any of its calls run. Prism refuses a call
     * whose name is empty, and, where the format pairs a result by an id, a
     * call whose id is empty (invalid_tool_call_id) or repeats another call's
     * (duplicate_tool_call_id), or one the conversation holds for a call
     * without its one result (duplicate_tool_call_id); a format pairing by name judges the name
     * alone. The caller's hook, if the request carries one, then admits the
     * step (null), refuses it (PrismStepRefused), or rejects it with results.
     *
     * @param  ToolCall[]  $toolCalls
     *
     * @throws PrismInvalidToolCallId
     * @throws PrismDuplicateToolCallId
     * @throws PrismStepRefused
     */
    protected function admitStep(array $toolCalls, StructuredRequest|TextRequest|null $request): ?StepRejection
    {
        $pairing = $request?->toolResultPairing() ?? ToolCallIds::BY_ID;
        $keys = [];

        foreach ($toolCalls as $toolCall) {
            if (ToolCallIds::isEmpty($toolCall->name)) {
                throw new PrismInvalidToolCallId;
            }

            if ($pairing === ToolCallIds::BY_NAME) {
                continue;
            }

            $key = $pairing === ToolCallIds::BY_CALL_ID ? ($toolCall->resultId ?? $toolCall->id) : $toolCall->id;

            if (ToolCallIds::isEmpty($key)) {
                throw new PrismInvalidToolCallId;
            }

            if (isset($keys[$key])) {
                throw new PrismDuplicateToolCallId;
            }

            $keys[$key] = true;
        }

        $held = $request?->messages() ?? [];

        // A stored call without a call_id holds the one it is sent under.
        if ($pairing === ToolCallIds::BY_CALL_ID) {
            $held = CallsWithoutCallId::pairedByTheirOwnId($held);
        }

        if ($request !== null && $pairing !== ToolCallIds::BY_NAME) {
            ToolCallIds::refuseHeldOnArrival($toolCalls, $held, $pairing, $request->endsWithAddedMessage());
        }

        ToolCallIdText::refuseAlikeOnArrival($toolCalls, $held);

        $admit = $request?->stepAdmission();

        if (! $admit instanceof Closure || $toolCalls === []) {
            return null;
        }

        $verdict = $admit(
            array_values(array_map(fn (ToolCall $toolCall): ToolCall => clone $toolCall, $toolCalls)),
            $request->copyForAdmission(),
            new StepContext($request->provider(), $request->model(), $request->nextStepIndex(), $pairing),
        );

        return match (true) {
            $verdict === null => null,
            $verdict instanceof StepRejection => $verdict,
            is_string($verdict) => throw new PrismStepRefused($verdict),
            default => throw new PrismStepRefused,
        };
    }

    /**
     * Answer every call of a rejected step with the result the rejection
     * gives it, without running any of them.
     *
     * @param  ToolCall[]  $toolCalls
     * @param  ToolResult[]  $toolResults
     * @return Generator<ToolResultEvent|ArtifactEvent>
     */
    protected function rejectStep(array $toolCalls, StepRejection $rejection, string $messageId, array &$toolResults): Generator
    {
        $telemetryContext = Telemetry::current();

        foreach (array_values($toolCalls) as $index => $toolCall) {
            $result = self::failedToolExecution($toolCall, new PrismException($rejection->resultFor($toolCall)), $messageId, microtime(true));

            if ($telemetryContext instanceof TelemetryContext) {
                $this->recordToolTelemetry($telemetryContext, $toolCall, $result, $index);
            }

            $toolResults[] = $result['toolResult'];

            yield from $result['events'];
        }

        Telemetry::advanceStep($telemetryContext);
    }

    /**
     * Whether an unparseable call targets a tool that holds back its whole
     * step. It cannot be handed over, and its siblings must still not run.
     *
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     */
    protected function malformedCallWithholdsStep(array $tools, array $toolCalls): bool
    {
        foreach ($toolCalls as $toolCall) {
            if (! $toolCall->hasMalformedArguments()) {
                continue;
            }

            try {
                if ($this->resolveTool($toolCall->name, $tools)->withholdsOtherCalls()) {
                    return true;
                }
            } catch (PrismException) {
                continue;
            }
        }

        return false;
    }

    /**
     * Report every call in the step as failed without running any of them.
     *
     * @param  ToolCall[]  $toolCalls
     * @param  ToolResult[]  $toolResults
     * @return Generator<ToolResultEvent|ArtifactEvent>
     */
    protected function refuseStep(array $toolCalls, string $messageId, array &$toolResults): Generator
    {
        $telemetryContext = Telemetry::current();

        foreach (array_values($toolCalls) as $index => $toolCall) {
            $failure = $toolCall->argumentsFailure()
                ?? new PrismException('Tool call was not run because another call in this step has invalid arguments');
            $result = self::failedToolExecution($toolCall, $failure, $messageId, microtime(true));

            if ($telemetryContext instanceof TelemetryContext) {
                $this->recordToolTelemetry($telemetryContext, $toolCall, $result, $index);
            }

            $toolResults[] = $result['toolResult'];

            yield from $result['events'];
        }

        Telemetry::advanceStep($telemetryContext);
    }

    /**
     * Split out client-executed and approval-required tool calls, setting the
     * pending flag when any are found.
     *
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @param  ToolCall[]  $approvalRequiredToolCalls  Collected by reference
     * @return array<int, ToolCall> Server-executed tool calls with original indices preserved
     */
    protected function filterServerExecutedToolCalls(array $tools, array $toolCalls, bool &$hasPendingToolCalls, array &$approvalRequiredToolCalls): array
    {
        $serverToolCalls = [];
        $withholdStep = false;

        foreach ($toolCalls as $index => $toolCall) {
            try {
                $tool = $this->resolveTool($toolCall->name, $tools);
            } catch (PrismException) {
                // Unknown tool — keep it so error handling fires in executeToolCall.
                $serverToolCalls[$index] = $toolCall;

                continue;
            }

            // Before every other check: unusable arguments reach no client, no
            // approval check and no handler. executeToolCall reports the failure.
            if ($toolCall->hasMalformedArguments()) {
                $serverToolCalls[$index] = $toolCall;

                continue;
            }

            if ($tool->isClientExecuted()) {
                $hasPendingToolCalls = true;
                $withholdStep = $withholdStep || $tool->withholdsOtherCalls();

                continue;
            }

            // Outside any catch: an approval check that fails stops the call,
            // and the step, before anything in it has run.
            if ($tool->needsApproval($toolCall->arguments())) {
                $hasPendingToolCalls = true;
                $approvalRequiredToolCalls[] = $toolCall;

                continue;
            }

            $serverToolCalls[$index] = $toolCall;
        }

        // A client-executed tool that withholds the step: nothing from this
        // step runs, not even a call that would only have asked for approval.
        if ($withholdStep) {
            $approvalRequiredToolCalls = [];

            return [];
        }

        return $serverToolCalls;
    }

    /**
     * Yield stream completion events when marked tool calls are pending: the
     * step and stream end with FinishReason::ToolCalls so the consumer can
     * collect the pending calls and resume.
     *
     * @param  list<string>  $droppedToolCallIds
     * @return Generator<StepFinishEvent|StreamEndEvent>
     */
    protected function yieldToolCallsFinishEvents(StreamState $state, array $droppedToolCallIds = []): Generator
    {
        // The STEP's usage, not the running total. `$state->usage()` is the
        // whole turn so far and belongs on the StreamEndEvent below; handed to
        // a step it showed step N as costing steps 1..N together.
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $state->takeStepUsage(),
            droppedToolCallIds: $droppedToolCallIds,
        );

        yield new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: FinishReason::ToolCalls,
            usage: $state->usage(),
            citations: $state->citations() !== [] ? $state->citations() : null,
        );
    }

    /**
     * Resolve pending tool approvals from a previous request (non-streaming).
     *
     * Scans the request messages for a ToolResultMessage carrying approval
     * responses after the last tool-calling AssistantMessage. Approved tools
     * are executed; denied or unanswered ones produce denial results
     * (deny-by-default). The tool message is replaced with one containing the
     * merged results so the conversation is complete before the next send.
     */
    protected function resolveToolApprovals(StructuredRequest|TextRequest $request): void
    {
        foreach ($this->resolveToolApprovalsAndYieldEvents($request, EventID::generate()) as $event) {
            // Events are discarded for non-streaming handlers
        }
    }

    protected static function placeholderResult(ToolCall $call): ToolResult
    {
        return new ToolResult($call->id, $call->name, $call->argumentsForResult(), '', $call->resultId);
    }

    /**
     * @param  array<int, mixed>  $messages
     */
    protected static function carriesApprovalResponses(array $messages): bool
    {
        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage && $message->toolApprovalResponses !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Generator<ToolResultEvent|ArtifactEvent>
     */
    protected function resolveToolApprovalsAndYieldEvents(StructuredRequest|TextRequest $request, string $messageId): Generator
    {
        yield from $this->resolveOrRehearseToolApprovals($request, $messageId, true);
    }

    /**
     * With `$execute` false, a rehearsal: nothing runs and nothing is reported,
     * and it returns the first approved call that would run and the first
     * call that has no decision.
     *
     * `$shown` is the newest step as a request class with its own messages()
     * shows it, false where that shows none, null for the package's requests.
     *
     * @return Generator<int, ToolResultEvent|ArtifactEvent, mixed, ?array{?ToolCall, ?ToolCall}>
     */
    private function resolveOrRehearseToolApprovals(StructuredRequest|TextRequest $request, string $messageId, bool $execute, ShownStep|false|null $shown = null): Generator
    {
        // A resume the provider would refuse runs nothing. It is rehearsed
        // first on a copy: every call that will get a result gets an empty one,
        // placed where the resume puts it, and the provider's request is built
        // from that copy. A refusal comes before any approved tool executes, on
        // a retry too. Without a decision nothing will run, and only the
        // pairing is checked.
        if ($execute) {
            $view = self::messagesOfItsOwn($request);
            $shown = $view === null ? null : ShownStep::newestIn($view) ?? false;
            $holdsDecisions = self::carriesApprovalResponses([...$request->messagesBeforeResume(), ...$view ?? []]);
            $future = clone $request;

            $rehearsal = $this->resolveOrRehearseToolApprovals($future, $messageId, false, $shown);

            foreach ($rehearsal as $rehearsed) {
                // A rehearsal reports nothing.
            }

            [$runs, $waits] = $rehearsal->getReturn() ?? [null, null];

            if ($waits instanceof ToolCall) {
                $future->withWaitingCall();
            }

            if ($holdsDecisions) {
                // Where nothing runs, a conversation whose results do not all
                // pair goes out as it is stored.
                $withoutARun = clone $future;

                if ($runs instanceof ToolCall) {
                    $future->requireEveryResultToPair();
                }

                try {
                    ReplayPreflight::check(static::class, $future, $runs instanceof ToolCall);
                } catch (PrismDuplicateToolCallId|PrismUnresolvedToolResult $refusal) {
                    throw $runs instanceof ToolCall && self::canBeSent($withoutARun) ? $refusal->forWaitingCall($runs) : $refusal;
                }
            } else {
                $future->messages();
            }
        }

        // Read for the questions about a call, which can stand anywhere, while
        // the earlier steps still show which of their calls have no result.
        $elsewhere = UnclearQuestion::elsewhere($request->messagesBeforeResume());

        // Decisions apply to ONE step: the newest with tool calls. Every
        // earlier step's open gated calls are closed first, as denied.
        yield from $this->denyReplacedSteps($request, $messageId);

        $messages = $request->messagesBeforeResume();

        $assistantMessage = null;
        $assistantMessageIndex = null;

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i] instanceof AssistantMessage && $messages[$i]->toolCalls !== []) {
                $assistantMessage = $messages[$i];
                $assistantMessageIndex = $i;

                break;
            }
        }

        if (! $assistantMessage instanceof AssistantMessage || $assistantMessageIndex === null) {
            return null;
        }

        $toolsByName = collect($request->tools())->keyBy(fn (Tool $tool): string => $tool->name());

        $isAnyToolApprovalConfigured = collect($assistantMessage->toolCalls)->contains(
            fn (ToolCall $toolCall): bool => $toolsByName->get($toolCall->name)?->hasApprovalConfigured() === true,
        );

        // A result that can mean several calls is of none: they may have run,
        // so none of them is run.
        $named = new ResultsOfCalls($messages);
        [$unsure, $ofNoCall] = $named->ofSeveralCalls(fn (ToolCall $call): bool => $toolsByName->get($call->name)?->hasApprovalConfigured() === true);

        if ((! $isAnyToolApprovalConfigured && ! isset($unsure[$assistantMessageIndex])) || $shown === false) {
            return null;
        }

        // EVERY tool result message after the assistant, read as one. A stopped
        // step already carries a message with the results of the tools it did
        // run, and the decisions arrive in another one after it. Reading only
        // the first found the results and never the decisions, so an approved
        // call was denied by default.
        $toolResultsSoFar = [];
        $approvalResponses = [];
        $messageCount = count($messages);

        for ($i = $assistantMessageIndex + 1; $i < $messageCount; $i++) {
            if ($messages[$i] instanceof ToolResultMessage) {
                $toolResultsSoFar = [...$toolResultsSoFar, ...array_diff_key($messages[$i]->toolResults, $ofNoCall[$i] ?? [])];
                $approvalResponses = [...$approvalResponses, ...$messages[$i]->toolApprovalResponses];
            }
        }

        $toolMessage = new ToolResultMessage($toolResultsSoFar, $approvalResponses);

        // A decision reaches a call through its request's call id and approval
        // id, so each must name exactly one call. When the step's call ids, its
        // requests' call ids or its requests' approval ids repeat, no gated
        // call in the step runs; each gets the repeated-id denial.
        $repeatedCallIds = self::stepRepeatsCallIds($assistantMessage) || ($shown instanceof ShownStep && self::stepRepeatsCallIds($shown->step));

        // An approval id names one request across the conversation. A call
        // whose request carries an approval id that a request of an earlier
        // step also carries is not run; it gets the repeated-id denial.
        $approvalIdsOfEarlierSteps = $roundedIdsOfEarlierSteps = [];

        foreach ([...array_slice($messages, 0, $assistantMessageIndex), ...$shown?->messagesBefore() ?? []] as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolApprovalRequests as $earlierRequest) {
                    $approvalIdsOfEarlierSteps[$earlierRequest->approvalId] = true;
                    $roundedIdsOfEarlierSteps[StoredEntries::rounded($earlierRequest->approvalId)] = true;
                }
            }
        }

        $toolCallIdToApprovalId = [];
        $toolCallIdToApprovalRequest = [];
        foreach ([...$shown->step->toolApprovalRequests ?? [], ...$assistantMessage->toolApprovalRequests] as $approvalRequest) {
            $toolCallIdToApprovalId[$approvalRequest->toolCallId] = $approvalRequest->approvalId;
            $toolCallIdToApprovalRequest[$approvalRequest->toolCallId] = $approvalRequest;
        }

        // The questions of both lists together must keep one approval id each.
        // One that can be another one stored as a float counts as the same.
        $repeatedCallIds = $repeatedCallIds || count($toolCallIdToApprovalId) !== count(array_unique($toolCallIdToApprovalId, SORT_STRING))
            || array_filter($toolCallIdToApprovalId, fn (string $id): bool => StoredEntries::rounded($id) !== $id && in_array(StoredEntries::rounded($id), $toolCallIdToApprovalId, true)) !== [];

        $approvedCall = $undecidedCall = null;
        $approvalResolvedToolResults = [];
        $callsWithOwnResult = self::callsWithOwnResult($assistantMessage->toolCalls, $toolMessage->toolResults) + $named->answered($assistantMessageIndex);
        $unsureCalls = array_diff_key($unsure[$assistantMessageIndex] ?? [], $callsWithOwnResult);
        $shownAs = $shown instanceof ShownStep ? self::shownCalls($assistantMessage->toolCalls, $shown->step->toolCalls) : [];
        $namedInView = new ResultsOfCalls($shown->messages ?? []);
        $shownWithResult = $shown instanceof ShownStep
            ? self::callsWithOwnResult($shown->step->toolCalls, $shown->answers->toolResults) + $namedInView->answered($shown->index) + ($namedInView->ofSeveralCalls(fn (): bool => true)[0][$shown->index] ?? [])
            : [];

        $shownElsewhere = $shown instanceof ShownStep ? UnclearQuestion::elsewhere($shown->messages, $assistantMessage->toolCalls) : [];

        foreach ($assistantMessage->toolCalls as $index => $toolCall) {
            // A call answered by a result in this step's segment is done,
            // whatever its decision: it is not run and gets no other result.
            if (isset($callsWithOwnResult[$index])) {
                continue;
            }

            // Without a gated call, only one that a result of several calls can
            // mean gets a result here.
            if (! $isAnyToolApprovalConfigured && ! isset($unsureCalls[$index])) {
                continue;
            }

            // A call a request class shows with a result is done too. One it leaves
            // out is not run, and gets no result, which would answer no call there.
            if ($shown instanceof ShownStep && (! isset($shownAs[$index]) || isset($shownWithResult[$shownAs[$index]]))) {
                continue;
            }

            // The messages the decision is read from.
            [$decidedIn, $decidedAfter] = [$messages, $assistantMessageIndex];

            $unclear = UnclearQuestion::textFor($assistantMessage, $toolCall->id, $toolMessage->toolApprovalResponses, $elsewhere[$toolCall->id] ?? [])
                ?? ($shown instanceof ShownStep ? UnclearQuestion::textFor($shown->step, $toolCall->id, $shown->answers->toolApprovalResponses, $shownElsewhere[$toolCall->id] ?? []) : null);
            $askedUnder = $toolCallIdToApprovalId[$toolCall->id] ?? null;
            $reusesApprovalId = $askedUnder !== null && (isset($approvalIdsOfEarlierSteps[$askedUnder]) || isset($approvalIdsOfEarlierSteps[StoredEntries::rounded($askedUnder)]) || isset($roundedIdsOfEarlierSteps[$askedUnder]));

            if (isset($unsureCalls[$index])) {
                $approval = new ToolApprovalResponse(EventID::generate('apr'), false, ResultsOfCalls::MAY_HAVE_RUN);
            } elseif ($repeatedCallIds || $reusesApprovalId) {
                if ($toolsByName->get($toolCall->name)?->hasApprovalConfigured() !== true) {
                    continue;
                }

                $replied = array_filter(
                    $assistantMessage->toolApprovalRequests,
                    fn (ToolApprovalRequest $asks): bool => $asks->toolCallId === $toolCall->id && ReplyAfterApproval::follows($messages, $assistantMessageIndex, $asks->approvalId),
                ) !== [];

                $approval = new ToolApprovalResponse(EventID::generate('apr'), false, $replied ? self::NO_STORED_RESULT_REASON : $unclear ?? self::REPEATED_CALL_ID_REASON);
            } else {
                $approvalId = $toolCallIdToApprovalId[$toolCall->id] ?? null;
                $approval = $approvalId !== null ? self::decisionOn($toolMessage, $approvalId) : null;
                $approvedAsStored = false;

                // A stored denial stands. An approval counts where the request
                // class shows it, for this call and this question, and one
                // that only the request class has counts too.
                if ($shown instanceof ShownStep && $approval?->approved !== false) {
                    $approvedAsStored = $approval instanceof ToolApprovalResponse;

                    if (! $approvedAsStored) {
                        [$decidedIn, $decidedAfter] = [$shown->messages, $shown->index];
                    }

                    $approval = $approvalId !== null && $shown->asks($toolCall->id, $approvalId) && self::sameCall($toolCall, $shown->step->toolCalls[$shownAs[$index]])
                        ? self::decisionOn($shown->answers, $approvalId)
                        : null;
                }

                // A denied call is read with every reason given for it.
                if ($approval?->approved === false && $unclear !== null) {
                    $approval = new ToolApprovalResponse($approval->approvalId, false, in_array($unclear, [UnclearQuestion::TEXT, UnclearQuestion::NAMES_NO_CALL], true) ? null : $unclear);
                }

                // After an approval the call may have run before it was
                // denied. An answer that is not clear is no reason for that.
                if ($approval?->approved === false) {
                    $replied = $approvedAsStored
                        ? ReplyAfterApproval::follows($decidedIn, $decidedAfter, $approval->approvalId)
                        : self::approvedBeforeDenial($decidedIn, $decidedAfter, $approval->approvalId);
                    $isUnclear = $approval->reasonForModel() === ToolApprovalResponse::UNCLEAR;

                    if ($replied === true || ($replied === false && ! $isUnclear)) {
                        $approval = new ToolApprovalResponse($approval->approvalId, false, self::mayHaveRun($isUnclear ? null : $approval->reasonForModel()));
                    }
                }
            }

            if (! $approval instanceof ToolApprovalResponse) {
                if ($toolsByName->get($toolCall->name)?->hasApprovalConfigured() !== true) {
                    continue;
                }

                $undecidedCall ??= $toolCall;

                // Deny by default when no approval response was provided.
                $approval = new ToolApprovalResponse($approvalId ?? EventID::generate('apr'), false, $unclear ?? 'No approval response provided');
            }

            // Once a reply followed the approval, the call may have run: it is
            // not run again, and the conversation goes on. An approval counts
            // only where no other question could mean the call.
            if ($approval->approved && ReplyAfterApproval::follows($decidedIn, $decidedAfter, $approval->approvalId)) {
                $approval = new ToolApprovalResponse($approval->approvalId, false, self::NO_STORED_RESULT_REASON);
            } elseif ($approval->approved && $unclear !== null) {
                $approval = new ToolApprovalResponse($approval->approvalId, false, $unclear);
            }

            if ($approval->approved && ! $execute) {
                $tool = $toolsByName->get($toolCall->name);

                if ($tool instanceof Tool
                    && ! $toolCall->hasMalformedArguments()
                    && ! StoredArguments::unreadable($assistantMessage, $toolCall) instanceof ToolCall
                    && self::storedArgumentsRefusal($tool, $toolCall, $toolCallIdToApprovalRequest[$toolCall->id] ?? null) === null) {
                    $approvedCall ??= $toolCall;
                }

                // Rehearsed: the call gets an empty result where its real
                // one will go, and nothing runs.
                $approvalResolvedToolResults[] = self::placeholderResult($toolCall);

                continue;
            }

            if ($approval->approved) {
                $tool = $toolsByName->get($toolCall->name);
                $withoutArguments = new ToolCall($toolCall->id, $toolCall->name, [], $toolCall->resultId, $toolCall->reasoningId, $toolCall->reasoningSummary);
                $refusal = $tool instanceof Tool
                    ? self::storedArgumentsRefusal($tool, $toolCall, $toolCallIdToApprovalRequest[$toolCall->id] ?? null)
                    : null;
                $unreadable = StoredArguments::unreadable($assistantMessage, $toolCall)?->argumentsFailure();

                // A call proven to have unreadable arguments never runs.
                if ($refusal === null && $unreadable instanceof PrismException) {
                    $refusal = ['failure' => $unreadable, 'kind' => null];
                }

                // A refused call is recorded without its arguments, in the
                // result, the event and telemetry alike.
                if ($refusal !== null) {
                    $result = self::failedToolExecution($withoutArguments, $refusal['failure'], $messageId, microtime(true));

                    if ($refusal['kind'] !== null) {
                        $result['failure'] = $refusal['kind'];
                    }
                } else {
                    $result = $this->executeToolCall($request->tools(), $toolCall, $messageId);
                }

                $telemetryContext = Telemetry::current();

                if ($telemetryContext instanceof TelemetryContext) {
                    Telemetry::toolInvoked($telemetryContext, $refusal !== null ? $withoutArguments : $toolCall, $result['toolResult'], $result['durationMs'], failed: $result['failed'], failure: $result['failure']);
                }

                $approvalResolvedToolResults[] = $result['toolResult'];

                foreach ($result['events'] as $event) {
                    yield $event;
                }

                continue;
            }

            $reason = $approval->reasonForModel() ?? 'User denied tool execution';

            $toolResult = new ToolResult(
                toolCallId: $toolCall->id,
                toolName: $toolCall->name,
                args: $toolCall->argumentsForResult(),
                result: $reason,
                toolCallResultId: $toolCall->resultId,
            );

            $approvalResolvedToolResults[] = $toolResult;

            yield new ToolResultEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolResult: $toolResult,
                messageId: $messageId,
                success: false,
                error: $reason,
            );
        }

        if ($approvalResolvedToolResults === []) {
            return null;
        }

        $request->setMessagesAndStored(
            self::withResultsAfterStep(ResultsOfCalls::without($messages, $ofNoCall), $assistantMessageIndex, $approvalResolvedToolResults),
            StoredResults::afterNewestStep($request->allStoredMessages(), $approvalResolvedToolResults),
        );

        return [$approvedCall, $undecidedCall];
    }

    /**
     * What messages() shows on a request class with one of its own, or null for
     * the package's requests: they show the stored conversation.
     *
     * @return ?list<mixed>
     */
    private static function messagesOfItsOwn(StructuredRequest|TextRequest $request): ?array
    {
        if (in_array((new ReflectionMethod($request, 'messages'))->class, [StructuredRequest::class, TextRequest::class], true)) {
            return null;
        }

        $view = [];
        $request->whileReadAsStored(function () use ($request, &$view): void {
            $view = array_values(StoredEntries::withEveryDecision($request->messages()));
        });

        return $view;
    }

    /**
     * Which shown call each stored call is, by index: the same call first,
     * then one with its id. A call that is not shown has no entry.
     *
     * @param  ToolCall[]  $stored
     * @param  ToolCall[]  $shown
     * @return array<int, int>
     */
    private static function shownCalls(array $stored, array $shown): array
    {
        $places = [];

        foreach ([self::sameCall(...), fn (ToolCall $one, ToolCall $other): bool => $one->id === $other->id] as $matches) {
            foreach ($stored as $index => $call) {
                foreach (isset($places[$index]) ? [] : $shown as $place => $other) {
                    if ($matches($call, $other)) {
                        $places[$index] = $place;
                        unset($shown[$place]);

                        break;
                    }
                }
            }
        }

        return $places;
    }

    private static function sameCall(ToolCall $one, ToolCall $other): bool
    {
        return $one->id === $other->id
            && $one->name === $other->name
            && self::sameArguments($one->argumentsForResult(), $other->argumentsForResult());
    }

    /**
     * The messages with results Prism adds placed directly after their step,
     * before anything said later. They join the tool messages that stand
     * there, in the order of the step's calls; a later message of the step
     * that holds only decisions is joined too. A result stored later in the
     * step stays where it is.
     *
     * @param  array<int, Message>  $messages
     * @param  list<ToolResult>  $added
     * @return list<Message>
     */
    private static function withResultsAfterStep(array $messages, int $stepIndex, array $added): array
    {
        $step = $messages[$stepIndex];
        $results = $responses = $later = [];
        $inStep = true;

        foreach (array_slice($messages, $stepIndex + 1) as $message) {
            $inStep = $inStep && ! ($message instanceof AssistantMessage && $message->toolCalls !== []);

            if ($inStep && $message instanceof ToolResultMessage && ($later === [] || $message->toolResults === [])) {
                $results = [...$results, ...$message->toolResults];
                $responses = [...$responses, ...$message->toolApprovalResponses];

                continue;
            }

            $later[] = $message;
        }

        return [
            ...array_slice($messages, 0, $stepIndex + 1),
            new ToolResultMessage(self::inCallOrder($step instanceof AssistantMessage ? $step->toolCalls : [], array_values([...$results, ...$added])), $responses),
            ...$later,
        ];
    }

    /**
     * Each result at the place of the call it answers: the call it names
     * exactly, else one with its id and name, else one with its id. A result
     * of none of them comes last.
     *
     * @param  ToolCall[]  $toolCalls
     * @param  list<ToolResult>  $results
     * @return list<ToolResult>
     */
    private static function inCallOrder(array $toolCalls, array $results): array
    {
        $open = array_values($toolCalls);
        $places = [];

        foreach ([
            self::isResultOf(...),
            fn (ToolCall $call, ToolResult $result): bool => $result->toolCallId === $call->id && $result->toolName === $call->name,
            fn (ToolCall $call, ToolResult $result): bool => $result->toolCallId === $call->id,
        ] as $answers) {
            foreach ($results as $index => $result) {
                foreach (isset($places[$index]) ? [] : $open as $place => $call) {
                    if ($answers($call, $result)) {
                        $places[$index] = $place;
                        unset($open[$place]);

                        break;
                    }
                }
            }
        }

        $order = array_map(fn (int $index): int => $places[$index] ?? count($toolCalls), array_keys($results));
        asort($order);

        return array_map(fn (int $index): ToolResult => $results[$index], array_keys($order));
    }

    /**
     * @param  Tool[]  $tools
     * @param  ToolCall[]  $toolCalls
     * @return array{concurrent: array<int, ToolCall>, sequential: array<int, ToolCall>}
     */
    protected function groupToolCallsByConcurrency(array $tools, array $toolCalls): array
    {
        $concurrent = [];
        $sequential = [];

        foreach ($toolCalls as $index => $toolCall) {
            try {
                $tool = $this->resolveTool($toolCall->name, $tools);

                if ($tool->isConcurrent()) {
                    $concurrent[$index] = $toolCall;
                } else {
                    $sequential[$index] = $toolCall;
                }
            } catch (PrismException) {
                $sequential[$index] = $toolCall;
            }
        }

        return [
            'concurrent' => $concurrent,
            'sequential' => $sequential,
        ];
    }

    /**
     * Whether the first decision stored after the step approves each of its
     * call ids. The last request for an id counts.
     *
     * @param  array<array-key, list<array{int, bool}>>  $decisions  by approval id: the place of the message and the decision
     * @return array<array-key, bool>
     */
    private static function approvedCallIds(AssistantMessage $step, int $stepIndex, array $decisions): array
    {
        $approved = [];

        foreach (StoredEntries::of($step->toolApprovalRequests, ToolApprovalRequest::class) as $request) {
            $approved[$request->toolCallId] = false;

            foreach ($decisions[$request->approvalId] ?? [] as [$at, $yes]) {
                if ($at > $stepIndex) {
                    $approved[$request->toolCallId] = $yes;

                    break;
                }
            }
        }

        return $approved;
    }

    /**
     * The decision on a call that has no result: a denial, wherever it is
     * stored, otherwise the first decision. A denial without an approval id
     * counts for this question as well, and is returned under its id.
     */
    private static function decisionOn(ToolResultMessage $decisions, string $approvalId): ?ToolApprovalResponse
    {
        foreach ($decisions->toolApprovalResponses as $response) {
            if ($response->approvalId === $approvalId && ! $response->approved) {
                return $response;
            }
        }

        foreach ($decisions->toolApprovalResponses as $response) {
            if (EmptyApprovalId::deniesAll($response)) {
                return new ToolApprovalResponse($approvalId, false, $response->reasonForModel());
            }
        }

        return $decisions->findByApprovalId($approvalId);
    }

    /**
     * Whether an approval for this approval id stands before its first
     * denial, so that the call may have run: null when none does, else
     * whether a reply followed that approval. An answer that is not clear
     * counts as a denial.
     *
     * @param  array<int, mixed>  $messages
     */
    private static function approvedBeforeDenial(array $messages, int $stepIndex, string $approvalId): ?bool
    {
        $approved = $replied = false;

        foreach (array_slice($messages, $stepIndex + 1) as $message) {
            $replied = $replied || ($approved && ReplyAfterApproval::isReply($message));

            foreach ($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [] as $response) {
                if (EmptyApprovalId::denies($response, $approvalId)) {
                    return $approved ? $replied : null;
                }

                if ($response->approvalId !== $approvalId) {
                    continue;
                }

                $approved = true;
            }
        }

        return null;
    }

    /** What the model reads for a call that may have run, with the reason of its denial. One that begins with this text says it already. */
    private static function mayHaveRun(?string $reason): string
    {
        $reason ??= '';

        return match (true) {
            ToolCallIdText::bare($reason) === '' => self::NO_STORED_RESULT_REASON,
            str_starts_with($reason, self::NO_STORED_RESULT_REASON) => $reason,
            default => self::NO_STORED_RESULT_REASON.'. '.$reason,
        };
    }

    /**
     * Give every gated call of an earlier step that has no outcome a denial,
     * once, placed with that step's results. A later step with tool calls
     * replaced it: only the newest step is resumed, so whatever was decided
     * for an earlier step is never applied, to it or to any other.
     *
     * A result answers only calls of the step whose segment it is recorded
     * in, so a call's outcome is always in its own segment.
     *
     * @return Generator<ToolResultEvent>
     */
    protected function denyReplacedSteps(StructuredRequest|TextRequest $request, string $messageId): Generator
    {
        $messages = array_values($request->messagesBeforeResume());
        $steps = array_keys(array_filter(
            $messages,
            fn (mixed $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== [],
        ));

        if (count($steps) < 2) {
            return;
        }

        $toolsByName = collect($request->tools())->keyBy(fn (Tool $tool): string => $tool->name());
        $isGated = fn (ToolCall $call): bool => $toolsByName->get($call->name)?->hasApprovalConfigured() === true;
        $named = new ResultsOfCalls($messages);
        [$unsure, $ofNoCall] = $named->ofSeveralCalls($isGated, $steps[count($steps) - 1]);
        $denied = $decisions = [];

        foreach ($messages as $at => $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [] as $response) {
                $decisions[$response->approvalId][] = [$at, $response->approved];
            }
        }

        foreach (array_slice($steps, 0, -1) as $position => $stepIndex) {
            /** @var AssistantMessage $step */
            $step = $messages[$stepIndex];
            $results = [];

            // This step's segment: its results, up to the next step.
            for ($i = $stepIndex + 1; $i < $steps[$position + 1]; $i++) {
                if ($messages[$i] instanceof ToolResultMessage) {
                    $results = [...$results, ...array_diff_key($messages[$i]->toolResults, $ofNoCall[$i] ?? [])];
                }
            }

            $approved = self::approvedCallIds($step, $stepIndex, $decisions);
            $owned = self::callsWithOwnResult($step->toolCalls, $results);
            $denials = [];

            foreach ($step->toolCalls as $index => $toolCall) {
                if (isset($owned[$index])) {
                    continue;
                }

                $isUnsure = isset($unsure[$stepIndex][$index]);

                if (! $isUnsure && ! $isGated($toolCall)) {
                    continue;
                }

                $reason = match (true) {
                    $isUnsure => ResultsOfCalls::MAY_HAVE_RUN,
                    // A result stored after a later step can be of this call by both of its ids.
                    ($approved[$toolCall->id] ?? false) || isset($named->answered($stepIndex)[$index]) || self::hasResultAfter($messages, $steps[$position + 1], $toolCall) => self::NO_STORED_RESULT_REASON,
                    default => self::REPLACED_STEP_REASON,
                };
                $denial = new ToolResult(
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    args: $toolCall->argumentsForResult(),
                    result: $reason,
                    toolCallResultId: $toolCall->resultId,
                );

                $denials[] = $denial;

                yield new ToolResultEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    toolResult: $denial,
                    messageId: $messageId,
                    success: false,
                    error: $reason,
                );
            }

            if ($denials !== []) {
                $denied[$stepIndex] = $denials;
            }
        }

        if ($denied === []) {
            return;
        }

        $stored = StoredResults::afterEarlierSteps($request->allStoredMessages(), $messages, $denied);
        $messages = ResultsOfCalls::without($messages, $ofNoCall);

        // From the last step back, so that the earlier positions still hold.
        foreach (array_reverse($denied, true) as $stepIndex => $denials) {
            $messages = self::withResultsAfterStep($messages, $stepIndex, $denials);
        }

        $request->setMessagesAndStored($messages, $stored);
    }

    /** Whether this conversation goes out when no tool runs before it does. */
    private static function canBeSent(StructuredRequest|TextRequest $request): bool
    {
        try {
            $request->messages();
        } catch (PrismDuplicateToolCallId|PrismUnresolvedToolResult) {
            return false;
        }

        return true;
    }

    /**
     * Whether a result stored after a later step names this call by its id,
     * its name and its arguments, and no later call: then it may have run.
     *
     * @param  list<mixed>  $messages
     */
    private static function hasResultAfter(array $messages, int $nextStep, ToolCall $toolCall): bool
    {
        $results = $calls = 0;

        foreach (array_slice($messages, $nextStep) as $message) {
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $later) {
                $calls += $later->id === $toolCall->id && $later->name === $toolCall->name && self::sameArguments($later->argumentsForResult(), $toolCall->argumentsForResult()) ? 1 : 0;
            }

            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $results += self::isResultOf($toolCall, $result) ? 1 : 0;
            }
        }

        return $results > $calls;
    }

    /**
     * The calls of a step answered by a result in its segment, by index.
     *
     * A result answers one call, and only a call of the step it is recorded
     * after. In the step's order, a result goes to the call with the same id,
     * name and arguments first; a result without arguments (a refused stored
     * call is recorded that way) then goes to a call whose arguments are in
     * the stored form; then a result goes to a call with the same id and name,
     * then to one with the same id. When ids are distinct this is the same as
     * matching by id. More results than calls for an id (one streamed call
     * per id) still mark that call answered.
     *
     * @param  ToolCall[]  $toolCalls
     * @param  ToolResult[]  $toolResults
     * @return array<int, true>
     */
    protected static function callsWithOwnResult(array $toolCalls, array $toolResults): array
    {
        $unused = array_values($toolResults);
        $owned = [];

        $matchers = [
            fn (ToolCall $call, ToolResult $result): bool => self::isResultOf($call, $result),
            fn (ToolCall $call, ToolResult $result): bool => $result->args === []
                && $result->toolCallId === $call->id
                && $result->toolName === $call->name
                && self::storedWrappedKey($call) !== null,
            fn (ToolCall $call, ToolResult $result): bool => $result->toolCallId === $call->id && $result->toolName === $call->name,
            fn (ToolCall $call, ToolResult $result): bool => $result->toolCallId === $call->id,
        ];

        foreach ($matchers as $matches) {
            foreach ($toolCalls as $index => $toolCall) {
                if (isset($owned[$index])) {
                    continue;
                }

                foreach ($unused as $at => $toolResult) {
                    if ($matches($toolCall, $toolResult)) {
                        $owned[$index] = true;
                        unset($unused[$at]);

                        break;
                    }
                }
            }
        }

        return $owned;
    }

    /**
     * Whether a result names exactly this call: its id, name and arguments.
     */
    protected static function isResultOf(ToolCall $toolCall, ToolResult $toolResult): bool
    {
        return $toolResult->toolCallId === $toolCall->id
            && $toolResult->toolName === $toolCall->name
            && self::sameArguments($toolResult->args, $toolCall->argumentsForResult());
    }

    /**
     * @param  array<mixed>  $left
     * @param  array<mixed>  $right
     */
    protected static function sameArguments(array $left, array $right): bool
    {
        return self::sortedArguments($left) === self::sortedArguments($right);
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    protected static function sortedArguments(array $arguments): array
    {
        ksort($arguments, SORT_STRING);

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sortedArguments($value) : $value, $arguments);
    }

    /**
     * Whether the step's calls, or its approval requests, repeat a call id,
     * or its requests repeat an approval id. A repeated id cannot say which
     * call a decision belongs to, and one approval id would answer every
     * request that carries it.
     */
    protected static function stepRepeatsCallIds(AssistantMessage $assistantMessage): bool
    {
        $callIds = array_map(fn (ToolCall $toolCall): string => $toolCall->id, $assistantMessage->toolCalls);
        $requestCallIds = array_map(fn (ToolApprovalRequest $request): string => $request->toolCallId, $assistantMessage->toolApprovalRequests);
        $approvalIds = array_map(fn (ToolApprovalRequest $request): string => $request->approvalId, $assistantMessage->toolApprovalRequests);

        return count($callIds) !== count(array_unique($callIds, SORT_STRING))
            || count($requestCallIds) !== count(array_unique($requestCallIds, SORT_STRING))
            || count($approvalIds) !== count(array_unique($approvalIds, SORT_STRING));
    }

    /**
     * Why an approved stored call must not run, or null when it may.
     *
     * Before 0.152, arguments that could not be parsed were stored as one
     * string under `raw` or `input`. On a tool that does not name that key the
     * call is refused. On a tool that does, the stored call is the same as a
     * genuine one, so only the approval's marker can tell them apart: a
     * request without it was stored by an earlier version, and its approval
     * expires. The model is told to call again, and the new call is a new
     * approval for the person to decide.
     *
     * @return array{failure: PrismException, kind: ?string}|null
     */
    protected static function storedArgumentsRefusal(Tool $tool, ToolCall $toolCall, ?ToolApprovalRequest $approvalRequest): ?array
    {
        $key = self::storedWrappedKey($toolCall);

        if ($key === null) {
            return null;
        }

        if (! $tool->namesParameter($key)) {
            return ['failure' => PrismException::toolCallArgumentsNotDeclared($toolCall->name), 'kind' => null];
        }

        if ($approvalRequest?->argumentsAreAsSent() === true) {
            return null;
        }

        return ['failure' => PrismException::toolApprovalExpired($toolCall->name), 'kind' => 'approval_expired'];
    }

    /**
     * The key, when a stored call has the form earlier versions gave arguments
     * they could not parse: one string under `raw` or `input`.
     */
    protected static function storedWrappedKey(ToolCall $toolCall): ?string
    {
        if ($toolCall->hasMalformedArguments()) {
            return null;
        }

        $arguments = $toolCall->arguments();
        $key = array_key_first($arguments);

        return count($arguments) === 1
            && in_array($key, ['raw', 'input'], true)
            && is_string($arguments[$key])
            ? $key
            : null;
    }

    /**
     * @param  Tool[]  $tools
     * @param  array{concurrent: array<int, ToolCall>, sequential: array<int, ToolCall>}  $groupedToolCalls
     * @return array<int, array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}>
     */
    protected function executeToolsWithConcurrency(array $tools, array $groupedToolCalls, string $messageId): array
    {
        $results = [];

        $concurrentClosures = [];

        $telemetryContext = Telemetry::current();

        $transportsNativeFailures = $groupedToolCalls['concurrent'] !== [] && Concurrency::driver() instanceof ProcessDriver;
        foreach ($groupedToolCalls['concurrent'] as $index => $toolCall) {
            $concurrentClosures[$index] = fn (): array|\Prism\Prism\Support\ConcurrentToolFailure => self::executeConcurrentToolCall($tools, $toolCall, $messageId, $transportsNativeFailures);
        }

        if ($concurrentClosures !== []) {
            $concurrentResults = Concurrency::run($concurrentClosures);
            if (count($concurrentResults) !== count($concurrentClosures) || array_diff_key($concurrentClosures, $concurrentResults) !== []) {
                throw new RuntimeException('Invalid concurrent tool result envelope.');
            }
            $firstFailure = null;
            foreach ($concurrentResults as $result) {
                self::validateConcurrentToolResult($result);
                if ($result instanceof ConcurrentToolFailure) {
                    $firstFailure ??= $result;
                }
            }
            try {
                foreach ($concurrentResults as $index => $result) {
                    try {
                        if ($result instanceof ConcurrentToolFailure) {
                            Telemetry::toolInvoked($telemetryContext, $groupedToolCalls['concurrent'][$index], null, $result->durationMs(), $index,
                                failed: true, failure: $result->failure());
                        } else {
                            $result = self::classifyToolExecution($groupedToolCalls['concurrent'][$index], $result);
                            $results[$index] = $result;
                            if ($telemetryContext instanceof TelemetryContext) {
                                $this->recordToolTelemetry($telemetryContext, $groupedToolCalls['concurrent'][$index], $result, $index);
                            }
                        }
                    } catch (Throwable $listenerFailure) {
                        if (! $firstFailure instanceof ConcurrentToolFailure) {
                            throw $listenerFailure;
                        }
                        // The native abort wins; still attempt each sibling's telemetry once.
                    }
                }
            } finally {
                if ($firstFailure instanceof ConcurrentToolFailure) {
                    $firstFailure->rethrow();
                }
            }
        }

        foreach ($groupedToolCalls['sequential'] as $index => $toolCall) {
            $result = $this->executeToolCall($tools, $toolCall, $messageId);

            $results[$index] = $result;

            if ($telemetryContext instanceof TelemetryContext) {
                $this->recordToolTelemetry($telemetryContext, $toolCall, $result, $index);
            }
        }

        return $results;
    }

    /**
     * Emit a ToolInvoked telemetry event for a single executed tool call.
     *
     * Reads defensively because concurrently-executed results arrive back from
     * Concurrency::run() as loosely-typed values.
     */
    protected function recordToolTelemetry(TelemetryContext $context, ToolCall $toolCall, mixed $result, int $index): void
    {
        if (! is_array($result)) {
            return;
        }

        $toolResult = $result['toolResult'] ?? null;

        if (! $toolResult instanceof ToolResult) {
            return;
        }

        $durationMs = $result['durationMs'] ?? 0.0;

        Telemetry::toolInvoked($context, $toolCall, $toolResult, is_float($durationMs) ? $durationMs : 0.0, $index,
            failed: ($result['failed'] ?? false) === true,
            failure: is_string($result['failure'] ?? null) ? $result['failure'] : null);
    }

    /**
     * @param  Tool[]  $tools
     * @return array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}
     */
    protected static function executeToolCall(array $tools, ToolCall $toolCall, string $messageId, bool $deferClassification = false): array
    {
        $startedAt = microtime(true);
        try {
            $result = self::invokeToolCall($tools, $toolCall, $messageId);
        } catch (Throwable $failure) {
            try {
                Telemetry::toolInvoked(Telemetry::current(), $toolCall, null, (microtime(true) - $startedAt) * 1000,
                    failed: true, failure: self::toolExceptionKind($failure));
            } finally {
                // A listener failure must not replace the tool's original throwable.
                throw $failure;
            }
        }

        return $deferClassification ? $result : self::classifyToolExecution($toolCall, $result);
    }

    /**
     * @param  Tool[]  $tools
     * @return array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}|ConcurrentToolFailure
     */
    private static function executeConcurrentToolCall(array $tools, ToolCall $call, string $messageId, bool $transportFailure): array|ConcurrentToolFailure
    {
        if (! $transportFailure) {
            return self::executeToolCall($tools, $call, $messageId, deferClassification: true);
        }
        $startedAt = microtime(true);
        try {
            return self::invokeToolCall($tools, $call, $messageId);
        } catch (Throwable $failure) {
            $durationMs = (microtime(true) - $startedAt) * 1000;
            // Preserve the reporting performed by Laravel's worker before returning its native payload.
            report($failure);

            return ConcurrentToolFailure::capture($failure, $durationMs);
        }
    }

    /** @phpstan-assert array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}|ConcurrentToolFailure $result */
    private static function validateConcurrentToolResult(mixed $result): void
    {
        if ($result instanceof ConcurrentToolFailure) {
            $result->validate();

            return;
        }
        if (! is_array($result) || array_keys($result) !== ['toolResult', 'events', 'durationMs', 'failed', 'failure']
            || ! $result['toolResult'] instanceof ToolResult || ! is_array($result['events'])
            || ! is_float($result['durationMs']) || ! is_finite($result['durationMs'])
            || ! is_bool($result['failed'])
            || ($result['failed']
                ? (! is_string($result['failure']) || preg_match('/\A(?:tool_error|exception:[A-Za-z0-9_]{1,64})\z/D', $result['failure']) !== 1)
                : $result['failure'] !== null)) {
            throw new RuntimeException('Invalid concurrent tool result envelope.');
        }
        foreach ($result['events'] as $event) {
            if (! $event instanceof ToolResultEvent && ! $event instanceof ArtifactEvent) {
                throw new RuntimeException('Invalid concurrent tool result envelope.');
            }
        }
    }

    /**
     * Same post-tool value and parent ToolCall for every execution surface.
     *
     * @param  array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}  $result
     * @return array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}
     */
    private static function classifyToolExecution(ToolCall $call, array $result): array
    {
        if ($result['failed']) {
            return $result;
        }
        $failure = ToolResultClassifier::failure($call, $result['toolResult']->result);
        if ($failure === null) {
            return $result;
        }
        $result['failed'] = true;
        $result['failure'] = $failure;
        foreach ($result['events'] as $index => $event) {
            if ($event instanceof ToolResultEvent) {
                $result['events'][$index] = new ToolResultEvent($event->id, $event->timestamp, $event->toolResult, $event->messageId, false, $event->error);
            }
        }

        return $result;
    }

    private static function toolExceptionKind(Throwable $failure): string
    {
        $short = class_basename($failure);

        return 'exception:'.(preg_match('/\A[A-Za-z0-9_]{1,64}\z/D', $short) === 1 ? $short : 'unknown');
    }

    /**
     * @param  Tool[]  $tools
     * @return array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}
     */
    private static function invokeToolCall(array $tools, ToolCall $toolCall, string $messageId): array
    {
        $events = [];

        $startedAt = microtime(true);

        try {
            // The one gate every execution path passes through.
            $argumentsFailure = $toolCall->argumentsFailure();

            if ($argumentsFailure instanceof PrismException) {
                throw $argumentsFailure;
            }

            $tool = self::resolveTool($toolCall->name, $tools);
            $output = call_user_func_array(
                $tool->handle(...),
                $toolCall->arguments()
            );

            if ($output instanceof ToolError) {
                $message = ToolResultText::writable($output->message);

                $toolResult = new ToolResult(
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    args: $toolCall->arguments(),
                    result: $message,
                    toolCallResultId: $toolCall->resultId,
                );

                $events[] = new ToolResultEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    toolResult: $toolResult,
                    messageId: $messageId,
                    success: false,
                    error: $message,
                );

                return [
                    'toolResult' => $toolResult,
                    'events' => $events,
                    'durationMs' => (microtime(true) - $startedAt) * 1000,
                    'failed' => true,
                    'failure' => 'tool_error',
                ];
            }

            if (is_string($output)) {
                $output = new ToolOutput(result: $output);
            }

            $toolResult = new ToolResult(
                toolCallId: $toolCall->id,
                toolName: $toolCall->name,
                args: $toolCall->arguments(),
                result: ToolResultText::writable($output->result),
                toolCallResultId: $toolCall->resultId,
                artifacts: $output->artifacts,
            );

            $events[] = new ToolResultEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolResult: $toolResult,
                messageId: $messageId,
                success: true
            );

            foreach ($toolResult->artifacts as $artifact) {
                $events[] = new ArtifactEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    artifact: $artifact,
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    messageId: $messageId,
                );
            }

            return [
                'toolResult' => $toolResult,
                'events' => $events,
                'durationMs' => (microtime(true) - $startedAt) * 1000,
                'failed' => false,
                'failure' => null,
            ];
        } catch (PrismException $e) {
            return self::failedToolExecution($toolCall, $e, $messageId, $startedAt);
        }
    }

    /**
     * @return array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}
     */
    protected static function failedToolExecution(ToolCall $toolCall, PrismException $failure, string $messageId, float $startedAt): array
    {
        $message = ToolResultText::writable($failure->getMessage());
        $toolResult = new ToolResult(
            toolCallId: $toolCall->id,
            toolName: $toolCall->name,
            args: $toolCall->argumentsForResult(),
            result: $message,
            toolCallResultId: $toolCall->resultId,
        );

        return [
            'toolResult' => $toolResult,
            'events' => [new ToolResultEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolResult: $toolResult,
                messageId: $messageId,
                success: false,
                error: $message,
            )],
            'durationMs' => (microtime(true) - $startedAt) * 1000,
            'failed' => true,
            'failure' => self::toolExceptionKind($failure),
        ];
    }

    /**
     * @param  Tool[]  $tools
     *
     * @throws PrismException
     */
    protected static function resolveTool(string $name, array $tools): Tool
    {
        try {
            return collect($tools)
                ->sole(fn (Tool $tool): bool => $tool->name() === $name);
        } catch (ItemNotFoundException $e) {
            throw PrismException::toolNotFound($name, $e);
        } catch (MultipleItemsFoundException $e) {
            throw PrismException::multipleToolsFound($name, $e);
        }
    }
}
