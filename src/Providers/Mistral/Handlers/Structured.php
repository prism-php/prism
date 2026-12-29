<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Mistral\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Mistral\Concerns\ExtractsText;
use Prism\Prism\Providers\Mistral\Concerns\ExtractsThinking;
use Prism\Prism\Providers\Mistral\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Mistral\Concerns\MapsUsage;
use Prism\Prism\Providers\Mistral\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\Mistral\Concerns\ValidatesResponse;
use Prism\Prism\Providers\Mistral\Maps\MessageMap;
use Prism\Prism\Providers\Mistral\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Mistral\Maps\ToolMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;

class Structured implements StructuredStepHandler
{
    use ExtractsText;
    use ExtractsThinking;
    use MapsFinishReason;
    use MapsUsage;
    use ProcessRateLimits;
    use ValidatesResponse;

    public function __construct(protected PendingRequest $client) {}

    /**
     * Mistral treats withMaxSteps(0) as no limit.
     */
    public function handle(Request $request): StructuredResponse
    {
        return (new GenerationLoop(maxSteps: $request->maxSteps() ?: PHP_INT_MAX))->structured($this, $request);
    }

    /**
     * Mistral does not allow response_format and tools in the same request.
     * When tools are present, we omit response_format and let the model call
     * tools freely. Once tool calling is done, or the steps have run out, we
     * send a request without tools but with response_format to get the final
     * structured JSON response.
     */
    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $useTools = $request->tools() !== [] && ! $context->isPastLimit();

        $response = $this->sendValidRequest($request, $useTools);

        if ($this->mapFinishReason($response->json()) === FinishReason::ToolCalls && ! $context->isPastLimit()) {
            return $this->toolCallResult($response);
        }

        // If tools were sent but the model chose to stop without calling them,
        // the response is unconstrained text (no response_format was set).
        // Discard it and re-send without tools to get proper structured output.
        if ($useTools) {
            $response = $this->sendValidRequest($request);
        }

        return $this->structuredResult($response);
    }

    protected function toolCallResult(ClientResponse $response): StepResult
    {
        $data = $response->json();
        $message = data_get($data, 'choices.0.message', []);
        $text = $this->extractText($message);
        $toolCalls = $this->mapToolCalls(data_get($message, 'tool_calls', []));

        return new StepResult(
            message: new AssistantMessage($text, $toolCalls),
            finishReason: FinishReason::ToolCalls,
            continuation: Continuation::Require,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $toolCalls,
            usage: $this->mapUsage($data),
            meta: $this->mapMeta($response),
            additionalContent: $this->extractThinking($message),
            raw: $data,
        );
    }

    protected function structuredResult(ClientResponse $response): StepResult
    {
        $data = $response->json();
        $message = data_get($data, 'choices.0.message', []);
        $text = $this->extractText($message);

        return new StepResult(
            message: new AssistantMessage($text),
            finishReason: $this->mapFinishReason($data),
            text: $text,
            usage: $this->mapUsage($data),
            meta: $this->mapMeta($response),
            additionalContent: $this->extractThinking($message),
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

    protected function sendValidRequest(Request $request, bool $useTools = false): ClientResponse
    {
        $response = $this->sendRequest($request, $useTools);

        $this->validateResponse($response);

        return $response;
    }

    /**
     * Send the request to Mistral, using either tools or json_schema response format.
     *
     * Uses json_schema mode (strict server-side schema enforcement) instead of
     * json_object mode, so Mistral enforces the output schema directly rather
     * than relying on a system prompt instruction.
     */
    protected function sendRequest(Request $request, bool $useTools = false): ClientResponse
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
                'reasoning_effort' => $request->providerOptions('reasoning_effort'),
                'tools' => $useTools ? ToolMap::map($request->tools()) : null,
                'tool_choice' => $useTools ? ToolChoiceMap::map($request->toolChoice()) : null,
                'response_format' => $useTools ? null : [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'schema' => $request->schema()->toArray(),
                        'name' => $request->schema()->name(),
                        'strict' => true,
                    ],
                ],
            ]))
        );

        return $response;
    }

    /**
     * @param  array<mixed>|null  $toolCalls
     * @return ToolCall[]
     */
    protected function mapToolCalls(?array $toolCalls): array
    {
        if (! $toolCalls) {
            return [];
        }

        return array_map(fn ($toolCall): ToolCall => new ToolCall(
            id: data_get($toolCall, 'id'),
            name: data_get($toolCall, 'function.name'),
            arguments: data_get($toolCall, 'function.arguments'),
        ), $toolCalls);
    }
}
