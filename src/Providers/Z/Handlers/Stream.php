<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Z\Handlers;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use JsonException;
use Prism\Prism\Contracts\StreamStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Z\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Z\Concerns\MapsUsage;
use Prism\Prism\Providers\Z\Maps\MessageMap;
use Prism\Prism\Providers\Z\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Z\Maps\ToolMap;
use Prism\Prism\Streaming\EventID;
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
use Psr\Http\Message\StreamInterface;

class Stream implements StreamStepHandler
{
    use MapsFinishReason, MapsUsage;

    protected StreamState $state;

    public function __construct(protected PendingRequest $client)
    {
        $this->state = new StreamState;
    }

    /**
     * @throws PrismStreamDecodeException
     * @throws PrismException
     * @throws ConnectionException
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
     *
     * @throws PrismStreamDecodeException
     * @throws ConnectionException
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
        $usageSnapshot = null;

        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            if ($data === null) {
                continue;
            }

            $usageSnapshot = $this->extractUsage($data) ?? $usageSnapshot;

            if (! $started) {
                $started = true;

                yield new StreamStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    model: $request->model(),
                    provider: Provider::Z->value,
                );
            }

            $content = $this->extractContentDelta($data);

            if ($content !== '') {
                if ($this->state->shouldEmitTextStart()) {
                    $this->state->markTextStarted();

                    yield new TextStartEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        messageId: $this->state->messageId(),
                    );
                }

                $text .= $content;

                yield new TextDeltaEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    delta: $content,
                    messageId: $this->state->messageId(),
                );
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);
            }

            $rawFinishReason = data_get($data, 'choices.0.finish_reason');

            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);

                yield from $this->completeText();
            }
        }

        yield from $this->completeText();

        $executableToolCalls = $finishReason === FinishReason::ToolCalls ? $this->mapToolCalls($toolCalls) : [];

        foreach ($executableToolCalls as $toolCall) {
            yield new ToolCallEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolCall: $toolCall,
                messageId: $this->state->messageId(),
            );
        }

        return new StepResult(
            message: new AssistantMessage($text, $executableToolCalls),
            finishReason: $finishReason,
            continuation: $finishReason === FinishReason::ToolCalls ? Continuation::Continue : Continuation::Stop,
            text: $text,
            toolCalls: $executableToolCalls,
            executableToolCalls: $executableToolCalls,
            usage: $usageSnapshot === null ? null : $this->mapUsage($usageSnapshot),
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
            messageId: $this->state->messageId(),
        );
    }

    /**
     * @return null|array<string, mixed>
     *
     * @throws PrismStreamDecodeException
     */
    protected function parseNextDataLine(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);

        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $line = trim(substr($line, strlen('data: ')));

        if (Str::contains($line, '[DONE]')) {
            return null;
        }

        try {
            return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PrismStreamDecodeException(Provider::Z->name, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasToolCalls(array $data): bool
    {
        return ! empty(data_get($data, 'choices.0.delta.tool_calls', []));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        $deltaToolCalls = data_get($data, 'choices.0.delta.tool_calls', []);

        foreach ($deltaToolCalls as $deltaToolCall) {
            $index = data_get($deltaToolCall, 'index', 0);

            if (! isset($toolCalls[$index])) {
                $toolCalls[$index] = [
                    'id' => '',
                    'name' => '',
                    'arguments' => '',
                ];
            }

            if ($id = data_get($deltaToolCall, 'id')) {
                $toolCalls[$index]['id'] = $id;
            }

            if ($name = data_get($deltaToolCall, 'function.name')) {
                $toolCalls[$index]['name'] = $name;
            }

            $arguments = data_get($deltaToolCall, 'function.arguments');

            if (is_string($arguments) && $arguments !== '') {
                $toolCalls[$index]['arguments'] .= $arguments;
            }
        }

        return $toolCalls;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractContentDelta(array $data): string
    {
        $delta = data_get($data, 'choices.0.delta', []);

        if (is_array($delta)) {
            $content = data_get($delta, 'content', '');

            return is_string($content) ? $content : '';
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    protected function extractUsage(array $data): ?array
    {
        $usage = data_get($data, 'usage');

        return is_array($usage) && $usage !== [] ? $usage : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: data_get($toolCall, 'id'),
            name: data_get($toolCall, 'name'),
            arguments: data_get($toolCall, 'arguments'),
        ), $toolCalls);
    }

    /**
     * @throws ConnectionException
     */
    protected function sendRequest(Request $request): Response
    {
        return $this
            ->client
            ->withOptions(['stream' => true])
            ->post(
                'chat/completions',
                array_merge([
                    'stream' => true,
                    'model' => $request->model(),
                    'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                ], Arr::whereNotNull([
                    'max_tokens' => $request->maxTokens(),
                    'temperature' => $request->temperature(),
                    'top_p' => $request->topP(),
                    'tools' => ToolMap::map($request->tools()) ?: null,
                    'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
                ]))
            );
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
