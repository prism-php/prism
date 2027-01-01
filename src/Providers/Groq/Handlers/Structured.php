<?php

namespace Prism\Prism\Providers\Groq\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Groq\Concerns\MapsToolCalls;
use Prism\Prism\Providers\Groq\Concerns\MapsUsage;
use Prism\Prism\Providers\Groq\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\Groq\Concerns\ValidateResponse;
use Prism\Prism\Providers\Groq\Maps\FinishReasonMap;
use Prism\Prism\Providers\Groq\Maps\MessageMap;
use Prism\Prism\Providers\Groq\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Groq\Maps\ToolMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

class Structured implements StructuredStepHandler
{
    use MapsToolCalls, MapsUsage, ProcessRateLimits, ValidateResponse;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): StructuredResponse
    {
        return (new GenerationLoop)->structured($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        // Groq rejects response_format alongside tools, so the answer needs its own request.
        if ($request->tools() === [] || $context->isPastLimit()) {
            return $this->structuredResult($request);
        }

        $response = $this->sendToolRequest($request);

        $this->validateResponse($response);

        $data = $response->json();
        $toolCalls = $this->mapToolCalls(data_get($data, 'choices.0.message.tool_calls') ?? []);

        if (FinishReasonMap::map(data_get($data, 'choices.0.finish_reason', '')) === FinishReason::ToolCalls && $toolCalls !== []) {
            return $this->toolCallResult($response, $toolCalls);
        }

        return $this->structuredResult($request, $this->mapUsage(data_get($data, 'usage') ?? []));
    }

    /**
     * @param  ToolCall[]  $toolCalls
     */
    protected function toolCallResult(ClientResponse $response, array $toolCalls): StepResult
    {
        $data = $response->json();
        $text = data_get($data, 'choices.0.message.content') ?? '';

        return new StepResult(
            message: new AssistantMessage($text, $toolCalls),
            finishReason: FinishReason::ToolCalls,
            continuation: Continuation::ContinuePastLimit,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $toolCalls,
            usage: $this->mapUsage(data_get($data, 'usage') ?? []),
            meta: $this->mapMeta($response),
            raw: $data,
        );
    }

    protected function structuredResult(Request $request, Usage $discardedUsage = new Usage(0, 0)): StepResult
    {
        $response = $this->sendRequest($this->appendMessageForJsonMode($request));

        $this->validateResponse($response);

        $data = $response->json();
        $text = data_get($data, 'choices.0.message.content') ?? '';

        return new StepResult(
            message: new AssistantMessage($text),
            finishReason: FinishReasonMap::map(data_get($data, 'choices.0.finish_reason', '')),
            text: $text,
            usage: $discardedUsage->plus($this->mapUsage(data_get($data, 'usage') ?? [])),
            meta: $this->mapMeta($response),
            raw: $data,
        );
    }

    protected function mapMeta(ClientResponse $response): Meta
    {
        return new Meta(
            id: $response->json('id'),
            model: $response->json('model'),
            rateLimits: $this->processRateLimits($response),
        );
    }

    protected function sendToolRequest(Request $request): ClientResponse
    {
        return $this->post($request, [
            'tools' => ToolMap::map($request->tools()),
            'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
        ]);
    }

    protected function sendRequest(Request $request): ClientResponse
    {
        return $this->post($request, ['response_format' => ['type' => 'json_object']]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function post(Request $request, array $options): ClientResponse
    {
        /** @var ClientResponse $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                'max_tokens' => $request->maxTokens(),
            ], Arr::whereNotNull([
                'temperature' => $request->temperature(),
                'top_p' => $request->topP(),
                ...$options,
            ]))
        );

        return $response;
    }

    protected function appendMessageForJsonMode(Request $request): Request
    {
        return $request->addMessage(new SystemMessage(sprintf(
            "Respond with JSON that matches the following schema: \n %s",
            json_encode($request->schema()->toArray(), JSON_PRETTY_PRINT)
        )));
    }
}
