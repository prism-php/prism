<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Providers\DeepSeek\Maps\ToolCallMap;
use Prism\Prism\Providers\OpenRouter\Concerns\BuildsRequestOptions;
use Prism\Prism\Providers\OpenRouter\Concerns\ExtractsReasoning;
use Prism\Prism\Providers\OpenRouter\Concerns\MapsFinishReason;
use Prism\Prism\Providers\OpenRouter\Concerns\MapsUsage;
use Prism\Prism\Providers\OpenRouter\Concerns\ValidatesResponses;
use Prism\Prism\Providers\OpenRouter\Maps\MessageMap;
use Prism\Prism\Providers\OpenRouter\ResponseBuilders\StructuredResponseBuilder as ResponseBuilder;
use Prism\Prism\Providers\OpenRouter\ValueObjects\Billing;
use Prism\Prism\Streaming\ToolCallPieces;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

class Structured
{
    use BuildsRequestOptions;
    use CallsTools;
    use ExtractsReasoning;
    use MapsFinishReason;
    use MapsUsage;
    use ValidatesResponses;

    protected ResponseBuilder $responseBuilder;

    public function __construct(protected PendingRequest $client)
    {
        $this->responseBuilder = new ResponseBuilder;
    }

    public function handle(Request $request): StructuredResponse
    {
        $this->resolveToolApprovals($request);

        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        $finishReason = $this->mapFinishReason($data);

        return match (ToolCallPieces::endWith($finishReason, data_get($data, 'choices.0.message.tool_calls')) ? FinishReason::ToolCalls : $finishReason) {
            FinishReason::ToolCalls => $this->handleToolCalls($data, $request),
            default => $this->handleStop($data, $request),
        };
    }

    /**
     * @see https://openrouter.ai/docs/features/structured-outputs
     *
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        /** @var Response $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                'max_tokens' => $request->maxTokens(),
                'structured_outputs' => true,
            ], $this->buildRequestOptions($request, [
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => $request->schema()->name(),
                        'strict' => true,
                        'schema' => $request->schema()->toArray(),
                    ],
                ],
            ]))
        );

        return $response->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if ($data === []) {
            throw PrismException::providerResponseError('OpenRouter Error: Empty response');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleToolCalls(array $data, Request $request): StructuredResponse
    {
        $toolCalls = ToolCallIds::receivedOnChat(ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])), $request->messages());

        $hasPendingToolCalls = false;
        $approvalRequests = [];
        $toolResults = $this->callToolsWithPending($request->tools(), $toolCalls, $hasPendingToolCalls, $approvalRequests, $request);

        $request = $request->addMessage(new AssistantMessage(
            data_get($data, 'choices.0.message.content') ?? '',
            $toolCalls,
            $this->extractReasoning($data),
            toolApprovalRequests: $approvalRequests,
        ));
        $request = $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        // The step ends with the assistant message and its results, as the
        // Anthropic handler's does, so a resume can start from its messages.
        $this->addStep($data, $request, $toolResults, toolCalls: $toolCalls);

        if (! $hasPendingToolCalls && $this->shouldContinue($request)) {
            return $this->handle($request);
        }

        if ($this->mapFinishReason($data) === FinishReason::Stop) {
            $this->responseBuilder->keepDocument();
        }

        return $this->responseBuilder->toResponse();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleStop(array $data, Request $request): StructuredResponse
    {
        $this->addStep($data, $request);

        try {
            return $this->responseBuilder->toResponse();
        } catch (PrismStructuredDecodingException $e) {
            $context = sprintf(
                "\nModel: %s\nFinish reason: %s\nRaw choices: %s",
                data_get($data, 'model', 'unknown'),
                data_get($data, 'choices.0.finish_reason', 'unknown'),
                json_encode(data_get($data, 'choices'), JSON_PRETTY_PRINT)
            );

            throw new PrismStructuredDecodingException($e->getMessage().$context);
        }
    }

    protected function shouldContinue(Request $request): bool
    {
        return $this->responseBuilder->steps->count() < $request->maxSteps();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, ToolResult>  $toolResults
     * @param  array<int, ToolCall>|null  $toolCalls  the calls as received, ids given once
     */
    protected function addStep(array $data, Request $request, array $toolResults = [], ?array $toolCalls = null): void
    {
        $this->responseBuilder->addStep(new Step(
            text: data_get($data, 'choices.0.message.content') ?? '',
            finishReason: $toolCalls === null ? $this->mapFinishReason($data) : FinishReason::ToolCalls,
            usage: $this->mapUsage((array) data_get($data, 'usage', [])),
            meta: new Meta(
                id: data_get($data, 'id', ''),
                model: data_get($data, 'model', $request->model()),
            ),
            messages: $request->storedMessages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: [...$this->extractReasoning($data), 'openrouter_billing' => Billing::fromUsage((array) data_get($data, 'usage', []))],
            toolCalls: $toolCalls ?? ToolCallIds::receivedOnChat(ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])), $request->messages()),
            providerToolCalls: [],
            toolResults: $toolResults,
            raw: $data,
            toolApprovalRequests: $this->approvalRequestsForStep(),
        ));
    }
}
