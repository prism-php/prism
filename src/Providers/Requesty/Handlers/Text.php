<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Requesty\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\Requesty\Concerns\BuildsRequestOptions;
use Prism\Prism\Providers\Requesty\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Requesty\Concerns\ValidatesResponses;
use Prism\Prism\Providers\Requesty\Maps\MessageMap;
use Prism\Prism\Providers\Requesty\Maps\ToolCallMap;
use Prism\Prism\Streaming\ToolCallPieces;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;

class Text
{
    use BuildsRequestOptions;
    use CallsTools;
    use MapsFinishReason;
    use ValidatesResponses;

    protected ResponseBuilder $responseBuilder;

    public function __construct(protected PendingRequest $client)
    {
        $this->responseBuilder = new ResponseBuilder;
    }

    public function handle(Request $request): TextResponse
    {
        $this->resolveToolApprovals($request);

        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        $finishReason = $this->mapFinishReason($data);

        return match (ToolCallPieces::endWith($finishReason, data_get($data, 'choices.0.message.tool_calls')) ? FinishReason::ToolCalls : $finishReason) {
            FinishReason::ToolCalls => $this->handleToolCalls($data, $request),
            // Unknown finish reasons resolve gracefully (prism-php/prism#996).
            default => $this->handleStop($data, $request),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleToolCalls(array $data, Request $request): TextResponse
    {
        $toolCalls = ToolCallIds::receivedOnChat(ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])), $request->messages());

        $hasPendingToolCalls = false;
        $approvalRequests = [];
        $toolResults = $this->callToolsWithPending($request->tools(), $toolCalls, $hasPendingToolCalls, $approvalRequests, $request);

        $this->addStep($data, $request, $toolResults, toolCalls: $toolCalls);

        $request = $request->addMessage(new AssistantMessage(
            data_get($data, 'choices.0.message.content') ?? '',
            $toolCalls,
            [],
            toolApprovalRequests: $approvalRequests,
        ));
        $request = $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        if (! $hasPendingToolCalls && $this->shouldContinue($request)) {
            return $this->handle($request);
        }

        return $this->responseBuilder->toResponse();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleStop(array $data, Request $request): TextResponse
    {
        $this->addStep($data, $request);

        return $this->responseBuilder->toResponse();
    }

    protected function shouldContinue(Request $request): bool
    {
        return $this->responseBuilder->steps->count() < $request->maxSteps();
    }

    /**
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
            ], $this->buildRequestOptions($request))
        );

        return $response->json() ?? [];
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
            toolCalls: $toolCalls ?? ToolCallIds::receivedOnChat(ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])), $request->messages()),
            toolResults: $toolResults,
            providerToolCalls: [],
            usage: new Usage(
                promptTokens: max(0, (int) data_get($data, 'usage.prompt_tokens', 0) - (int) data_get($data, 'usage.prompt_tokens_details.cached_tokens', 0)),
                completionTokens: (int) data_get($data, 'usage.completion_tokens', 0),
                cacheReadInputTokens: (int) data_get($data, 'usage.prompt_tokens_details.cached_tokens', 0) ?: null,
            ),
            meta: new Meta(
                id: data_get($data, 'id', ''),
                model: data_get($data, 'model', $request->model()),
            ),
            messages: $request->storedMessages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: [],
            raw: $data,
            toolApprovalRequests: $this->approvalRequestsForStep(),
        ));
    }
}
