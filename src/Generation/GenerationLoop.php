<?php

declare(strict_types=1);

namespace Prism\Prism\Generation;

use Closure;
use Generator;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\StreamStepHandler;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\ResponseBuilder as StructuredResponseBuilder;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder as TextResponseBuilder;
use Prism\Prism\Text\Step as TextStep;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;

class GenerationLoop
{
    use CallsTools;

    protected const REPLACED_METHODS = [
        'addStep',
        'buildTempResponse',
        'callTools',
        'callToolsAndYieldEvents',
        'canContinue',
        'continueOrEnd',
        'createResponse',
        'determineIfStructuredStep',
        'emitStreamEndEvent',
        'executeCustomToolsAndContinue',
        'executeCustomToolsAndFinalize',
        'executeToolCall',
        'executeToolsWithConcurrency',
        'finalizeStepUsage',
        'finalizeWithToolCalls',
        'groupToolCallsByConcurrency',
        'handleFinalStop',
        'handlePause',
        'handleStop',
        'handleToolCalls',
        'hasCustomToolCalls',
        'hasOnlyStructuredTools',
        'hasStructuredToolCall',
        'includesStructuredTool',
        'isInitialStep',
        'prepareTempResponse',
        'processStream',
        'recordStepUsage',
        'resolveTool',
        'sendAndRespond',
        'sendStructuredResponse',
        'shouldContinue',
        'shouldExecuteToolCalls',
    ];

    public function __construct(protected ?int $maxSteps = null) {}

    public function text(TextStepHandler $handler, TextRequest $request): TextResponse
    {
        $this->refuseIgnoredOverrides($handler);

        $responseBuilder = new TextResponseBuilder;

        $this->drain($this->run(
            $request,
            $handler->step(...),
            function (StepResult $result, array $toolResults, array $sentMessages) use ($request, $responseBuilder): void {
                $responseBuilder->addStep(new TextStep(
                    text: $result->text,
                    finishReason: $result->finishReason,
                    toolCalls: $result->toolCalls,
                    toolResults: $toolResults,
                    providerToolCalls: $result->providerToolCalls,
                    usage: $result->usage ?? new Usage(0, 0),
                    meta: $result->meta ?? new Meta('', $request->model()),
                    messages: $sentMessages,
                    systemPrompts: $request->systemPrompts(),
                    additionalContent: $result->additionalContent,
                    raw: $result->raw,
                ));
            },
        ));

        return $responseBuilder->toResponse();
    }

    public function structured(StructuredStepHandler $handler, StructuredRequest $request): StructuredResponse
    {
        $this->refuseIgnoredOverrides($handler);

        $responseBuilder = new StructuredResponseBuilder;

        $this->drain($this->run(
            $request,
            $handler->step(...),
            function (StepResult $result, array $toolResults) use ($request, $responseBuilder): void {
                $responseBuilder->addStep(new StructuredStep(
                    text: $result->text,
                    finishReason: $result->finishReason,
                    usage: $result->usage ?? new Usage(0, 0),
                    meta: $result->meta ?? new Meta('', $request->model()),
                    messages: $request->messages(),
                    systemPrompts: $request->systemPrompts(),
                    additionalContent: $result->additionalContent,
                    structured: $result->structured,
                    toolCalls: $result->toolCalls,
                    providerToolCalls: $result->providerToolCalls,
                    toolResults: $toolResults,
                    raw: $result->raw,
                ));
            },
        ));

        return $responseBuilder->toResponse();
    }

    /**
     * @return Generator<int, StreamEvent>
     */
    public function stream(StreamStepHandler $handler, TextRequest $request): Generator
    {
        $this->refuseIgnoredOverrides($handler);

        return $this->run($request, $handler->step(...));
    }

    /**
     * @throws PrismException
     */
    protected function refuseIgnoredOverrides(TextStepHandler|StructuredStepHandler|StreamStepHandler $handler): void
    {
        if (! Arr::first(class_parents($handler), fn (string $parent): bool => str_starts_with($parent, 'Prism\\Prism\\Providers\\'))) {
            return;
        }

        // Nothing calls these on a handler. Without this, an override that blocks a tool would be skipped and the tool would run.
        foreach (self::REPLACED_METHODS as $method) {
            if (method_exists($handler, $method)) {
                throw PrismException::ignoredHandlerOverride($handler::class, $method);
            }
        }
    }

    /**
     * @template TRequest of TextRequest|StructuredRequest
     *
     * @param  TRequest  $request
     * @param  Closure(TRequest, StepContext): (StepResult|Generator<int, StreamEvent, mixed, StepResult>)  $takeStep
     * @param  null|Closure(StepResult, ToolResult[], array<int, Message>): void  $recordStep
     * @return Generator<int, StreamEvent>
     */
    protected function run(TextRequest|StructuredRequest $request, Closure $takeStep, ?Closure $recordStep = null): Generator
    {
        $usage = new Usage(0, 0);
        $number = 0;
        $streamStarted = false;

        do {
            $context = new StepContext(++$number, $this->maxSteps ?? $request->maxSteps());
            $result = $takeStep($request, $context);

            if ($result instanceof Generator) {
                // `yield from` would repeat keys, and iterator_to_array() would then drop events.
                foreach ($this->withStartEvents($result, $streamStarted) as $event) {
                    yield $event;
                }

                $result = $result->getReturn();
            }

            $sentMessages = $request->messages();
            $toolResults = [];

            foreach ($this->callToolsAndYieldEvents($request->tools(), $result->executableToolCalls, $result->messageId, $toolResults) as $event) {
                yield $event;
            }

            $this->addMessages($request, $result, $toolResults);

            if ($recordStep instanceof Closure) {
                $recordStep($result, $toolResults, $sentMessages);
            }

            $usage = $result->usage instanceof Usage ? $usage->plus($result->usage) : $usage;

            yield $this->stepFinish($result);
        } while ($this->shouldContinue($result, $context));

        yield new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $result->finishReason,
            usage: $usage,
            citations: $result->citations,
            additionalContent: $result->streamEndContent,
        );
    }

    protected function shouldContinue(StepResult $result, StepContext $context): bool
    {
        return match ($result->continuation) {
            Continuation::Stop => false,
            Continuation::Continue => $context->hasStepsLeft(),
            Continuation::ContinuePastLimit => ! $context->isPastLimit(),
        };
    }

    /**
     * @param  ToolResult[]  $toolResults
     */
    protected function addMessages(TextRequest|StructuredRequest $request, StepResult $result, array $toolResults): void
    {
        $request->addMessage($result->message);

        if ($toolResults !== []) {
            $request->addMessage(new ToolResultMessage($toolResults));
        }

        if ($result->finishReason === FinishReason::ToolCalls) {
            $request->resetToolChoice();
        }
    }

    /**
     * @param  Generator<int, StreamEvent, mixed, StepResult>  $events
     * @return Generator<int, StreamEvent>
     */
    protected function withStartEvents(Generator $events, bool &$streamStarted): Generator
    {
        $stepStarted = false;

        foreach ($events as $event) {
            $isStreamStart = $event instanceof StreamStartEvent;

            if ($isStreamStart && ! $streamStarted) {
                $streamStarted = true;

                yield $event;
            }

            if (! $stepStarted) {
                $stepStarted = true;

                yield new StepStartEvent(id: EventID::generate(), timestamp: time());
            }

            if (! $isStreamStart) {
                yield $event;
            }
        }

        if (! $stepStarted) {
            yield new StepStartEvent(id: EventID::generate(), timestamp: time());
        }
    }

    protected function stepFinish(StepResult $result): StepFinishEvent
    {
        return new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time(),
            usage: $result->usage,
            additionalContent: $result->additionalContent,
            finishReason: $result->finishReason,
        );
    }

    /**
     * @param  Generator<int, StreamEvent>  $events
     */
    protected function drain(Generator $events): void
    {
        while ($events->valid()) {
            $events->next();
        }
    }
}
