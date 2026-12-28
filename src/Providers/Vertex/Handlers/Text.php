<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Vertex\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Gemini\Maps\CitationMapper;
use Prism\Prism\Providers\Gemini\Maps\FinishReasonMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Providers\Gemini\Maps\ToolCallMap;
use Prism\Prism\Providers\Gemini\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Gemini\Maps\ToolMap;
use Prism\Prism\Providers\Vertex\Concerns\CachesStablePrefix;
use Prism\Prism\Providers\Vertex\Concerns\ValidatesResponse;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;

class Text
{
    use CachesStablePrefix;
    use CallsTools;
    use ValidatesResponse;

    protected ResponseBuilder $responseBuilder;

    public function __construct(
        protected PendingRequest $client,
        protected string $model,
        /** The provider's base URL: it knows the project and region a cached resource hangs off. */
        protected string $baseUrl = '',
        /** @var array{header: string, identity: string}|null The authorization value the provider minted, and the stable identity it was minted from. */
        #[\SensitiveParameter] protected ?array $mintedCredential = null,
    ) {
        $this->responseBuilder = new ResponseBuilder;
    }

    public function handle(Request $request): TextResponse
    {
        $this->resolveToolApprovals($request);

        $response = $this->sendRequest($request);

        $this->validateResponse($response);

        $data = $response->json();

        $isToolCall = $this->hasToolCalls($data);

        $finishReason = FinishReasonMap::map(
            data_get($data, 'candidates.0.finishReason'),
            $isToolCall
        );

        return match ($finishReason) {
            FinishReason::ToolCalls => $this->handleToolCalls($data, $request),
            FinishReason::Stop, FinishReason::Length => $this->handleStop($data, $request, $finishReason),
            default => throw new PrismException('Vertex: unhandled finish reason'),
        };
    }

    protected function sendRequest(Request $request): ClientResponse
    {
        $providerOptions = $request->providerOptions();

        $thinkingConfig = $providerOptions['thinkingConfig'] ?? null;

        if (isset($providerOptions['thinkingBudget'])) {
            $thinkingConfig = Arr::whereNotNull([
                'thinkingBudget' => $providerOptions['thinkingBudget'],
                'includeThoughts' => $providerOptions['includeThoughts'] ?? null,
            ]);
        }

        if (isset($providerOptions['thinkingLevel'])) {
            $thinkingConfig = Arr::whereNotNull([
                'thinkingLevel' => $providerOptions['thinkingLevel'],
                'includeThoughts' => $providerOptions['includeThoughts'] ?? null,
            ]);
        }

        $generationConfig = Arr::whereNotNull([
            'temperature' => $request->temperature(),
            'topP' => $request->topP(),
            'maxOutputTokens' => $request->maxTokens(),
            'thinkingConfig' => $thinkingConfig,
        ]);

        $tools = [];

        if ($request->providerTools() !== []) {
            $tools = array_map(
                fn (ProviderTool $providerTool): array => [
                    $providerTool->type => $providerTool->optionsAsObject(),
                ],
                $request->providerTools()
            );
        }

        if ($request->tools() !== []) {
            $tools[] = ['function_declarations' => ToolMap::map($request->tools())];
        }

        // The declared-stable prefix becomes a cached resource; only the rest
        // is sent. Opt-in -- see the trait.
        [$messages, $cachedContentName] = $this->resolveStablePrefix(
            $request->messages(),
            $providerOptions,
            $this->model,
        );

        /** @var ClientResponse $response */
        $response = $this->client->post(
            "{$this->model}:generateContent",
            Arr::whereNotNull([
                ...(new MessageMap($messages, $request->systemPrompts()))(),
                'cachedContent' => $cachedContentName,
                'generationConfig' => $generationConfig !== [] ? $generationConfig : null,
                'tools' => $tools !== [] ? $tools : null,
                'tool_config' => $request->toolChoice() ? ToolChoiceMap::map($request->toolChoice()) : null,
                'safetySettings' => $providerOptions['safetySettings'] ?? null,
            ])
        );

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleStop(array $data, Request $request, FinishReason $finishReason): TextResponse
    {
        $this->addStep($data, $request, $finishReason);

        return $this->responseBuilder->toResponse();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleToolCalls(array $data, Request $request): TextResponse
    {
        $toolCalls = ToolCallMap::map(data_get($data, 'candidates.0.content.parts', []), $request->messages());

        $hasPendingToolCalls = false;
        $approvalRequests = [];
        $toolResults = $this->callToolsWithPending($request->tools(), $toolCalls, $hasPendingToolCalls, $approvalRequests, $request);

        $this->addStep($data, $request, FinishReason::ToolCalls, $toolResults, $toolCalls);

        $request->addMessage(new AssistantMessage(
            $this->extractTextContent($data),
            $toolCalls,
            toolApprovalRequests: $approvalRequests,
        ));
        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        if (! $hasPendingToolCalls && $this->shouldContinue($request)) {
            return $this->handle($request);
        }

        return $this->responseBuilder->toResponse();
    }

    protected function shouldContinue(Request $request): bool
    {
        return $this->responseBuilder->steps->count() < $request->maxSteps();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  ToolResult[]  $toolResults
     * @param  ToolCall[]|null  $toolCalls  the calls as the step ran them, so each keeps its id
     */
    protected function addStep(array $data, Request $request, FinishReason $finishReason, array $toolResults = [], ?array $toolCalls = null): void
    {
        $thoughtSummaries = $this->extractThoughtSummaries($data);

        $this->responseBuilder->addStep(new Step(
            text: $this->extractTextContent($data),
            finishReason: $finishReason,
            toolCalls: $finishReason === FinishReason::ToolCalls ? ($toolCalls ?? ToolCallMap::map(data_get($data, 'candidates.0.content.parts', []), $request->messages())) : [],
            toolResults: $toolResults,
            providerToolCalls: [],
            usage: new Usage(
                promptTokens: max(0, (int) data_get($data, 'usageMetadata.promptTokenCount', 0) - (int) data_get($data, 'usageMetadata.cachedContentTokenCount', 0)),
                completionTokens: data_get($data, 'usageMetadata.candidatesTokenCount', 0),
                cacheReadInputTokens: data_get($data, 'usageMetadata.cachedContentTokenCount'),
                thoughtTokens: data_get($data, 'usageMetadata.thoughtsTokenCount'),
            ),
            meta: new Meta(
                id: data_get($data, 'id', ''),
                model: data_get($data, 'modelVersion', ''),
            ),
            messages: $request->storedMessages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: Arr::whereNotNull([
                'citations' => CitationMapper::mapFromGemini(data_get($data, 'candidates.0', [])) ?: null,
                'searchEntryPoint' => data_get($data, 'candidates.0.groundingMetadata.searchEntryPoint'),
                'searchQueries' => data_get($data, 'candidates.0.groundingMetadata.webSearchQueries'),
                'urlMetadata' => data_get($data, 'candidates.0.urlContextMetadata.urlMetadata'),
                'thoughtSummaries' => $thoughtSummaries !== [] ? $thoughtSummaries : null,
            ]),
            raw: $data,
            toolApprovalRequests: $this->approvalRequestsForStep(),
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractTextContent(array $data): string
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);
        $textParts = [];

        foreach ($parts as $part) {
            if (isset($part['text']) && (! isset($part['thought']) || $part['thought'] === false)) {
                $textParts[] = $part['text'];
            }
        }

        return implode('', $textParts);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    protected function extractThoughtSummaries(array $data): array
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);
        $thoughtSummaries = [];

        foreach ($parts as $part) {
            if (isset($part['thought']) && $part['thought'] === true && isset($part['text'])) {
                $thoughtSummaries[] = $part['text'];
            }
        }

        return $thoughtSummaries;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasToolCalls(array $data): bool
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);

        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                return true;
            }
        }

        return false;
    }

    protected function cacheBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Never false here: the handler is told how its token was obtained.
     *
     * @return array{header: string, identity: string}|false|null
     */
    protected function cacheMintedCredential(): array|false|null
    {
        return $this->mintedCredential;
    }
}
