<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Azure\Handlers;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Concerns\ReportsStreamErrors;
use Prism\Prism\Concerns\TracksStreamFailureUsage;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\Azure\Azure;
use Prism\Prism\Providers\Azure\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Azure\Concerns\ValidatesResponses;
use Prism\Prism\Providers\Azure\Maps\MessageMap;
use Prism\Prism\Providers\Azure\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Azure\Maps\ToolMap;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Streaming\StreamFailureUsageTracker;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Streaming\ToolCallId;
use Prism\Prism\Streaming\ToolCallPieces;
use Prism\Prism\Support\ProviderKey;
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
    use CallsTools, MapsFinishReason, ValidatesResponses;
    use ReportsStreamErrors;
    use TracksStreamFailureUsage;

    /** Consecutive empty reads after which a silent v1 stream is stopped. */
    protected const MAX_EMPTY_READS = 100;

    protected StreamState $state;

    public function __construct(
        protected PendingRequest $client,
        protected Azure $provider,
    ) {
        $this->state = new StreamState;
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        $this->streamFailureTracker = null;

        // Resuming after a stream stopped for approval: run what was approved
        // and deny the rest before the conversation goes back to the model.
        yield from $this->resolveToolApprovalsAndYieldEvents($request, EventID::generate());

        if ($this->provider->usesV1ForModel($request->model())) {
            yield from $this->processV1NativeStream($request);

            return;
        }

        $response = $this->sendRequest($request);

        yield from $this->processStream($response, $request);
    }

    /**
     * The native stream's per-read timeout: an explicit `read_timeout`, else a
     * `timeout` the caller set (not the `prism.request_timeout` default the
     * client records), else 300 seconds as before; never longer than the
     * deadline.
     */
    protected function nativeReadTimeout(?StreamDeadline $deadline): float
    {
        $options = $this->client->getOptions();
        $readTimeout = $options['read_timeout'] ?? null;

        if (! is_bool($readTimeout) && is_numeric($readTimeout) && is_finite((float) $readTimeout) && (float) $readTimeout > 0) {
            $seconds = (float) $readTimeout;
        } else {
            $seconds = StreamDeadline::callerTimeout($options) ?? 300.0;
        }

        return $deadline instanceof StreamDeadline ? min($seconds, $deadline->seconds) : $seconds;
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function processV1NativeStream(Request $request, int $depth = 0): Generator
    {
        $this->streamFailureTracker = new StreamFailureUsageTracker('azure', $depth);

        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        if ($depth === 0) {
            $this->state->reset();
        }

        // This path bypasses the HTTP client, so the total deadline is
        // enforced here rather than by StreamDeadline::middleware(), and the
        // per-read timeout is lowered to it as the middleware does.
        $deadline = StreamDeadline::fromOptions($this->client->getOptions());

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", [
                    'Content-Type: application/json',
                    'api-key: '.ProviderKey::clean($this->provider->apiKey),
                    'Accept: text/event-stream',
                ]),
                'content' => json_encode($this->buildRequestPayload($request, true), JSON_UNESCAPED_SLASHES),
                'ignore_errors' => true,
                // Never follow a redirect: it would re-send the api-key header
                // to wherever the endpoint points.
                'follow_location' => 0,
                'timeout' => $this->nativeReadTimeout($deadline),
            ],
        ]);

        $url = $this->v1ChatCompletionsUrl();
        $stream = yield from $this->readStreamValue(function () use ($url, $context, $deadline) {
            try {
                return fopen($url, 'r', false, $context);
            } catch (Throwable) {
                // An open that fails after the deadline failed because of it.
                $deadline?->enforce();

                // The error names the provider and no part of the URL.
                throw new PrismException('The Azure v1 stream could not be opened.');
            }
        });

        if (! is_resource($stream)) {
            // Past the deadline there is no fallback request either.
            yield from $this->readStreamValue(fn () => $deadline?->enforce());

            yield new ErrorEvent(
                id: EventID::generate(),
                timestamp: time(),
                errorType: 'azure_v1_stream_open_failed',
                message: 'Failed to open Azure v1 stream connection.',
                recoverable: true,
                failureUsage: $this->streamFailureUsage(),
            );

            yield from $this->emitFallbackNonStreamResponse($request);

            return;
        }

        stream_set_blocking($stream, true);

        $text = '';
        $toolCalls = [];
        $stepFinishReason = null;
        $failed = false;
        $lateUsage = null;
        $dataChunkCount = 0;

        if ($this->state->shouldEmitStreamStart()) {
            $this->state->withMessageId(EventID::generate())->markStreamStarted();

            yield new StreamStartEvent(
                id: EventID::generate(),
                timestamp: time(),
                model: $request->model(),
                provider: 'azure'
            );
        }

        $emptyReads = 0;

        while (! feof($stream)) {
            $line = yield from $this->readStreamValue(function () use ($stream, $deadline): string|false {
                $deadline?->enforce(fn (): bool => fclose($stream));
                $line = fgets($stream);
                $deadline?->enforce(fn (): bool => fclose($stream));

                return $line;
            });
            if ($line === false) {
                // A read that waited out its whole timeout, or a long run of
                // empty reads, is a silent stream: it ends here even when the
                // stream deadline is turned off.
                $timedOut = stream_get_meta_data($stream)['timed_out'];

                if ($timedOut || ++$emptyReads >= self::MAX_EMPTY_READS) {
                    fclose($stream);

                    throw (new PrismException('The Azure v1 stream sent nothing for '.($timedOut ? 'a whole read timeout' : self::MAX_EMPTY_READS.' reads').'; it was stopped.'))
                        ->withStreamFailureUsage($this->streamFailureUsage());
                }

                usleep(15_000);

                continue;
            }

            $emptyReads = 0;

            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $payload = ltrim(substr($line, strlen('data:')));
            if ($payload === '') {
                continue;
            }
            if ($payload === '[DONE]') {
                continue;
            }

            try {
                $data = $this->firstChoice(json_decode($payload, true, flags: JSON_THROW_ON_ERROR), 'Azure');
            } catch (Throwable $e) {
                fclose($stream);

                throw (new PrismStreamDecodeException('Azure', $e))->withStreamFailureUsage($this->streamFailureUsage());
            }

            if ($data === null) {
                continue;
            }

            $this->streamFailureTracker->record($data);

            $dataChunkCount++;

            // An error ends the reply: of what comes after it, only usage counts.
            if ($failed) {
                $lateUsage = $this->extractUsage($data) ?? $lateUsage;

                continue;
            }

            if (($error = $this->streamErrorEvent($data['error'] ?? null)) instanceof ErrorEvent) {
                yield $error;

                $failed = true;
                $lateUsage = $this->extractUsage($data) ?? $lateUsage;

                continue;
            }

            if (is_string($reason = data_get($data, 'choices.0.finish_reason')) && $reason !== '') {
                $stepFinishReason = $this->mapFinishReason($data);
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);

                $rawFinishReason = data_get($data, 'choices.0.finish_reason');
                if ($rawFinishReason === 'tool_calls') {
                    if ($this->state->hasTextStarted() && $text !== '') {
                        yield new TextCompleteEvent(
                            id: EventID::generate(),
                            timestamp: time(),
                            messageId: $this->state->messageId()
                        );
                    }

                    fclose($stream);
                    yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                    return;
                }

                continue;
            }

            $content = $this->extractContentDelta($data);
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

                continue;
            }

            $rawFinishReason = data_get($data, 'choices.0.finish_reason');
            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);
                $this->state->withFinishReason($finishReason);

                $usage = $this->extractUsage($data);
                if ($usage instanceof Usage) {
                    $this->state->addUsage($usage);
                }
            }
        }

        fclose($stream);

        // Only a reply the server finished is acted on.
        if (! $failed && ! $stepFinishReason instanceof FinishReason && $dataChunkCount > 0) {
            yield $this->incompleteStreamEvent('Azure');

            $failed = true;
        }

        if ($failed) {
            // The end of a finished reply closes its text.
            if (! $stepFinishReason instanceof FinishReason) {
                yield from $this->completeFailedBlocks($this->state);
            }

            if ($lateUsage instanceof Usage) {
                $this->state->addUsage($lateUsage);
            }

            $this->state->withFinishReason(FinishReason::Error);
        } elseif ($stepFinishReason instanceof FinishReason) {
            $this->state->withFinishReason($stepFinishReason);
        }

        if ($toolCalls !== [] && ! $failed && in_array($stepFinishReason, [FinishReason::Stop, FinishReason::ToolCalls], true)) {
            yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

            return;
        }

        if ($dataChunkCount === 0) {
            yield from $this->emitFallbackNonStreamResponse($request);

            return;
        }

        yield new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage()
        );
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function processStream(Response $response, Request $request, int $depth = 0, int $streamAttempt = 0): Generator
    {
        $this->streamFailureTracker = new StreamFailureUsageTracker('azure', $depth);

        if ($depth >= $request->maxSteps()) {
            throw (new PrismException('Maximum tool call chain depth exceeded'))->withStreamFailureUsage($this->streamFailureUsage());
        }

        if ($depth === 0) {
            $this->state->reset();
        }

        $text = '';
        $toolCalls = [];
        $stepFinishReason = null;
        $failed = false;
        $lateUsage = null;
        $dataChunkCount = 0;

        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if ($this->state->shouldEmitStreamStart()) {
            $this->state->withMessageId(EventID::generate())->markStreamStarted();

            yield new StreamStartEvent(
                id: EventID::generate(),
                timestamp: time(),
                model: $request->model(),
                provider: 'azure'
            );
        }

        while (true) {
            $data = yield from $this->readStreamValue(fn (): ?array => $this->parseNextDataLine($body));

            if ($data === null) {
                if ($body->eof()) {
                    break;
                }

                continue;
            }

            $dataChunkCount++;

            // An error ends the reply: of what comes after it, only usage counts.
            if ($failed) {
                $lateUsage = $this->extractUsage($data) ?? $lateUsage;

                continue;
            }

            if (($error = $this->streamErrorEvent($data['error'] ?? null)) instanceof ErrorEvent) {
                yield $error;

                $failed = true;
                $lateUsage = $this->extractUsage($data) ?? $lateUsage;

                continue;
            }

            if (is_string($reason = data_get($data, 'choices.0.finish_reason')) && $reason !== '') {
                $stepFinishReason = $this->mapFinishReason($data);
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);

                $rawFinishReason = data_get($data, 'choices.0.finish_reason');
                if ($rawFinishReason === 'tool_calls') {
                    if ($this->state->hasTextStarted() && $text !== '') {
                        yield new TextCompleteEvent(
                            id: EventID::generate(),
                            timestamp: time(),
                            messageId: $this->state->messageId()
                        );
                    }

                    yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                    return;
                }

                continue;
            }

            $content = $this->extractContentDelta($data);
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

                continue;
            }

            $rawFinishReason = data_get($data, 'choices.0.finish_reason');
            if ($rawFinishReason !== null) {
                $finishReason = $this->mapFinishReason($data);

                if ($finishReason === FinishReason::Length && $text === '') {
                    yield new ErrorEvent(
                        id: EventID::generate(),
                        timestamp: time(),
                        errorType: 'length_exhausted',
                        message: 'Azure Error: No output text was produced before the token limit was reached. Lower reasoning effort or increase max completion tokens.',
                        recoverable: true,
                        failureUsage: $this->streamFailureUsage(),
                    );
                }

                if ($this->state->hasTextStarted() && $text !== '') {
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
            }
        }

        // Only a reply the server finished is acted on.
        if (! $failed && ! $stepFinishReason instanceof FinishReason && $dataChunkCount > 0) {
            yield $this->incompleteStreamEvent('Azure');

            $failed = true;
        }

        if ($failed) {
            // The end of a finished reply closes its text.
            if (! $stepFinishReason instanceof FinishReason) {
                yield from $this->completeFailedBlocks($this->state);
            }

            if ($lateUsage instanceof Usage) {
                $this->state->addUsage($lateUsage);
            }

            $this->state->withFinishReason(FinishReason::Error);
        } elseif ($stepFinishReason instanceof FinishReason) {
            $this->state->withFinishReason($stepFinishReason);
        }

        if ($toolCalls !== [] && ! $failed && in_array($stepFinishReason, [FinishReason::Stop, FinishReason::ToolCalls], true)) {
            yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

            return;
        }

        if ($dataChunkCount === 0 && $streamAttempt < 1 && ! $this->provider->usesV1ForModel($request->model())) {
            $retryResponse = $this->sendRequest($request);
            yield from $this->processStream($retryResponse, $request, $depth, $streamAttempt + 1);

            return;
        }

        if ($dataChunkCount === 0) {
            yield from $this->emitFallbackNonStreamResponse($request);

            return;
        }

        yield new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage()
        );
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws PrismStreamDecodeException
     */
    protected function parseNextDataLine(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);

        $line = trim($line);

        if ($line === '' || ! str_starts_with($line, 'data:')) {
            return null;
        }

        $line = ltrim(substr($line, strlen('data:')));

        if ($line === '[DONE]') {
            return null;
        }

        try {
            return $this->firstChoice(json_decode($line, true, flags: JSON_THROW_ON_ERROR), 'Azure');
        } catch (Throwable $e) {
            throw (new PrismStreamDecodeException('Azure', $e))->withStreamFailureUsage($this->streamFailureUsage());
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
            $index = ToolCallPieces::place($toolCalls, $deltaToolCall, 'Azure');

            if (! isset($toolCalls[$index])) {
                $toolCalls[$index] = [
                    'id' => null,
                    'name' => '',
                    'arguments' => '',
                ];
            }

            $toolCalls[$index]['id'] = ToolCallId::remember($toolCalls[$index]['id'], data_get($deltaToolCall, 'id'));

            if ($name = data_get($deltaToolCall, 'function.name')) {
                $toolCalls[$index]['name'] = $name;
            }

            $toolCalls[$index]['arguments'] = ToolCall::appendArgumentFragment($toolCalls[$index]['arguments'], data_get($deltaToolCall, 'function.arguments'));
        }

        return $toolCalls;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractContentDelta(array $data): string
    {
        return data_get($data, 'choices.0.delta.content') ?? '';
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

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return Generator<StreamEvent>
     */
    protected function handleToolCalls(Request $request, string $text, array $toolCalls, int $depth): Generator
    {
        $mappedToolCalls = ToolCallIds::receivedOnChat($this->mapToolCalls($toolCalls), $request->messages());

        foreach ($mappedToolCalls as $toolCall) {
            yield new ToolCallEvent(
                id: EventID::generate(),
                timestamp: time(),
                toolCall: $toolCall,
                messageId: $this->state->messageId()
            );
        }

        // The pending-aware path: approval-required and client-executed tools
        // are never run here. The stream ends with FinishReason::ToolCalls so
        // the consumer resolves them and resumes, as every other provider does.
        $toolResults = [];
        $hasPendingToolCalls = false;
        yield from $this->callToolsAndYieldEventsWithPending($request->tools(), $mappedToolCalls, $this->state->messageId(), $toolResults, $hasPendingToolCalls, $request);

        if ($hasPendingToolCalls) {
            $this->state->markStepFinished();
            yield from $this->yieldToolCallsFinishEvents($this->state);

            return;
        }

        $request->addMessage(new AssistantMessage($text, $mappedToolCalls));
        $request->addMessage(new ToolResultMessage($toolResults));

        $this->state->resetTextState();
        $this->state->withMessageId(EventID::generate());

        if ($this->provider->usesV1ForModel($request->model())) {
            yield from $this->processV1NativeStream($request, $depth + 1);

            return;
        }

        $nextResponse = $this->sendRequest($request);
        yield from $this->processStream($nextResponse, $request, $depth + 1, 0);
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: ToolCallIds::receivedId(data_get($toolCall, 'id')),
            name: ToolCallIds::receivedName(data_get($toolCall, 'name')),
            arguments: data_get($toolCall, 'arguments'),
        ), $toolCalls);
    }

    /**
     * @throws ConnectionException
     */
    protected function sendRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        /** @var Response $response */
        $response = $this->client
            ->withOptions([
                'stream' => true,
            ])
            ->post(
                'chat/completions',
                $this->buildRequestPayload($request, true)
            );

        if ($response->failed()) {
            $exception = $response->toException();

            if ($exception instanceof RequestException) {
                $this->provider->handleRequestException($request->model(), $exception);
            }
        }

        return $response;
    }

    protected function sendFallbackRequest(Request $request): Response
    {
        $this->streamFailureTracker = null;

        /** @var Response $response */
        $response = $this->client
            ->withOptions([
                'stream' => false,
            ])
            ->post(
                'chat/completions',
                $this->buildRequestPayload($request, false)
            );

        if ($response->failed()) {
            $exception = $response->toException();

            if ($exception instanceof RequestException) {
                $this->provider->handleRequestException($request->model(), $exception);
            }
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildRequestPayload(Request $request, bool $stream): array
    {
        $tokenParameter = $this->tokenParameter($request->model());

        return array_merge([
            'stream' => $stream ? true : null,
            'stream_options' => $stream ? ['include_usage' => true] : null,
            'model' => $this->provider->usesV1ForModel($request->model())
                ? $this->provider->resolveModelIdentifier($request->model())
                : null,
            'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            $tokenParameter => $request->maxTokens(),
        ], Arr::whereNotNull([
            'temperature' => $request->temperature(),
            'top_p' => $request->topP(),
            'tools' => ToolMap::map($request->tools()) ?: null,
            'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
            'reasoning_effort' => $request->providerOptions('reasoning_effort')
                ?? $request->providerOptions('reasoning.effort'),
            'verbosity' => $request->providerOptions('verbosity')
                ?? $request->providerOptions('text_verbosity'),
            'store' => $request->providerOptions('store'),
        ]));
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function emitFallbackNonStreamResponse(Request $request): Generator
    {
        $response = $this->sendFallbackRequest($request);
        $payload = $response->json();

        if (! is_array($payload)) {
            yield new ErrorEvent(
                id: EventID::generate(),
                timestamp: time(),
                errorType: 'empty_fallback_response',
                message: 'Azure returned an invalid fallback response payload.',
                recoverable: false,
                failureUsage: $this->streamFailureUsage(),
            );

            yield new StreamEndEvent(
                id: EventID::generate(),
                timestamp: time(),
                finishReason: FinishReason::Stop,
                usage: $this->state->usage()
            );

            return;
        }

        if ($this->state->shouldEmitStreamStart()) {
            $this->state->withMessageId(EventID::generate())->markStreamStarted();

            yield new StreamStartEvent(
                id: EventID::generate(),
                timestamp: time(),
                model: $request->model(),
                provider: 'azure'
            );
        }

        $content = $this->extractFallbackContent($payload);
        if ($content !== '') {
            if ($this->state->shouldEmitTextStart()) {
                $this->state->markTextStarted();

                yield new TextStartEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    messageId: $this->state->messageId()
                );
            }

            $chunks = $this->chunkFallbackText($content);
            foreach ($chunks as $chunk) {
                yield new TextDeltaEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    delta: $chunk,
                    messageId: $this->state->messageId()
                );

                // Emit chunks progressively so clients render streaming text.
                usleep(12_000);
            }

            yield new TextCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                messageId: $this->state->messageId()
            );
        }

        $finishReason = $this->mapFinishReason($payload);

        // A tool call is read from a stream only. One in this reply is reported.
        if ($finishReason === FinishReason::ToolCalls || ! in_array(data_get($payload, 'choices.0.message.tool_calls'), [null, '', []], true)) {
            $finishReason = FinishReason::Error;

            yield new ErrorEvent(
                id: EventID::generate(),
                timestamp: time(),
                errorType: 'unread_tool_call',
                message: 'Azure asked for a tool call in a reply without streaming. That call was not run.',
                recoverable: false,
                failureUsage: $this->streamFailureUsage(),
            );
        }

        $this->state->withFinishReason($finishReason);

        $usage = $this->extractUsage($payload);
        if ($usage instanceof Usage) {
            $this->state->addUsage($usage);
        }

        yield new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? FinishReason::Stop,
            usage: $this->state->usage()
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractFallbackContent(array $payload): string
    {
        $content = data_get($payload, 'choices.0.message.content');

        if (is_string($content)) {
            return $content;
        }

        if (! is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $item) {
            if (! is_array($item)) {
                continue;
            }

            $text = data_get($item, 'text');
            if (is_string($text) && $text !== '') {
                $parts[] = $text;
            }
        }

        return implode('', $parts);
    }

    /**
     * @return array<int, string>
     */
    protected function chunkFallbackText(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $length = mb_strlen($normalized);
        $chunkSize = 80;
        $chunks = [];

        for ($offset = 0; $offset < $length; $offset += $chunkSize) {
            $chunks[] = mb_substr($normalized, $offset, $chunkSize);
        }

        return $chunks === [] ? [$normalized] : $chunks;
    }

    protected function v1ChatCompletionsUrl(): string
    {
        $base = rtrim($this->provider->url, '/');

        if (str_contains($base, '/chat/completions')) {
            return $base;
        }

        if (str_contains($base, '/openai/v1')) {
            return $base.'/chat/completions';
        }

        return $base.'/openai/v1/chat/completions';
    }

    protected function readLine(StreamInterface $stream): string
    {
        $buffer = '';
        $idleReads = 0;
        $maxIdleReads = 150; // up to ~1.5 seconds waiting for the next chunk

        while (true) {
            $byte = $stream->read(1);

            if ($byte === '') {
                if ($stream->eof()) {
                    if ($buffer !== '') {
                        break;
                    }

                    if ($idleReads >= $maxIdleReads) {
                        break;
                    }
                }

                $idleReads++;
                usleep(10_000);

                continue;
            }

            $idleReads = 0;
            $buffer .= $byte;

            if ($byte === "\n") {
                break;
            }
        }

        return $buffer;
    }

    protected function tokenParameter(string $model): string
    {
        return str_contains(mb_strtolower($model), 'gpt-5')
            ? 'max_completion_tokens'
            : 'max_tokens';
    }
}
