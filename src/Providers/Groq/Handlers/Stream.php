<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Groq\Handlers;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StreamStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Groq\Concerns\MapsUsage;
use Prism\Prism\Providers\Groq\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\Groq\Concerns\ValidateResponse;
use Prism\Prism\Providers\Groq\Maps\FinishReasonMap;
use Prism\Prism\Providers\Groq\Maps\MessageMap;
use Prism\Prism\Providers\Groq\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Groq\Maps\ToolMap;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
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
    use MapsUsage, ProcessRateLimits, ValidateResponse;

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
        $response = $this->sendRequest($request);

        $this->state->resetTextState()->withMessageId(EventID::generate());

        $text = '';
        $toolCalls = [];
        $finishReason = FinishReason::Stop;
        $started = false;
        $this->stepUsage = null;

        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            if ($data === null) {
                continue;
            }

            if (! $started) {
                $started = true;

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: $request->model(),
                    provider: 'groq'
                );
            }

            $this->captureStepUsage($data);

            // An unrecoverable error ends the response: later chunks only update usage.
            if ($finishReason === FinishReason::Error) {
                continue;
            }

            if ($this->hasError($data)) {
                yield from $this->handleErrors($data, $request);

                $finishReason = FinishReason::Error;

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

            // Only emit completion events when we actually have a finish reason (not null)
            $rawFinishReason = data_get($data, 'choices.0.finish_reason');
            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);

                yield from $this->completeText();

                if ($finishReason === FinishReason::ToolCalls) {
                    $this->drainStepUsage($response);
                }
            }
        }

        yield from $this->completeText();

        $executableToolCalls = $finishReason === FinishReason::ToolCalls ? $this->mapToolCalls($toolCalls) : [];

        foreach ($executableToolCalls as $toolCall) {
            yield new ToolCallEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolCall: $toolCall,
                messageId: $this->state->messageId()
            );
        }

        return new StepResult(
            message: new AssistantMessage($text, $executableToolCalls),
            finishReason: $finishReason,
            continuation: $finishReason === FinishReason::ToolCalls ? Continuation::Continue : Continuation::Stop,
            text: $text,
            toolCalls: $executableToolCalls,
            executableToolCalls: $executableToolCalls,
            usage: $this->stepUsage,
            messageId: $this->state->messageId(),
        );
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
            throw new PrismStreamDecodeException('Groq', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        foreach (data_get($data, 'choices.0.delta.tool_calls', []) as $position => $toolCall) {
            // Each chunk carries only the deltas that changed, so the position in this chunk
            // is not the call's identity: Groq sends the call's own index in the delta.
            $index = data_get($toolCall, 'index', $position);

            if ($name = data_get($toolCall, 'function.name')) {
                $toolCalls[$index]['name'] = $name;
                $toolCalls[$index]['arguments'] = '';
            }

            // The id can arrive in a different chunk than the name, so keep it from whichever chunk carries it.
            if ($id = data_get($toolCall, 'id')) {
                $toolCalls[$index]['id'] = $id;
            }

            $arguments = data_get($toolCall, 'function.arguments');

            if (! is_null($arguments)) {
                if (! isset($toolCalls[$index]['arguments'])) {
                    $toolCalls[$index]['arguments'] = '';
                }
                $toolCalls[$index]['arguments'] .= $arguments;
            }
        }

        return $toolCalls;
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

                // Parse JSON arguments if needed
                if (is_string($arguments) && $arguments !== '') {
                    try {
                        $parsedArguments = json_decode($arguments, true, flags: JSON_THROW_ON_ERROR);
                        $arguments = $parsedArguments;
                    } catch (Throwable) {
                        // If JSON parsing fails, use the raw string
                        $arguments = ['raw' => $arguments];
                    }
                }

                return new ToolCall(
                    // Groq does not always send an id while streaming; the call and its result share this one.
                    data_get($toolCall, 'id') ?? EventID::generate('call'),
                    data_get($toolCall, 'name'),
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

    protected function drainStepUsage(Response $response): void
    {
        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            if ($data !== null) {
                $this->captureStepUsage($data);
            }
        }
    }

    protected function sendRequest(Request $request): Response
    {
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
                throw new PrismRateLimitedException(
                    $this->processRateLimits($e->response),
                    (int) $e->response->header('retry-after'),
                    $e
                );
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
            throw new PrismRateLimitedException([]);
        }

        yield new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: $type,
            message: $message,
            recoverable: false
        );
    }
}
