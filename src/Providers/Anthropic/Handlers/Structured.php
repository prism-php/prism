<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Anthropic\Concerns\DeterminesContinuation;
use Prism\Prism\Providers\Anthropic\Concerns\ExtractsAdditionalContent;
use Prism\Prism\Providers\Anthropic\Concerns\ExtractsProviderToolCalls;
use Prism\Prism\Providers\Anthropic\Concerns\ExtractsText;
use Prism\Prism\Providers\Anthropic\Concerns\HandlesHttpRequests;
use Prism\Prism\Providers\Anthropic\Concerns\ProcessesRateLimits;
use Prism\Prism\Providers\Anthropic\Concerns\ResolvesThinking;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\AnthropicStructuredStrategy;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\NativeOutputFormatStructuredStrategy;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\ToolStructuredStrategy;
use Prism\Prism\Providers\Anthropic\Maps\FinishReasonMap;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap;
use Prism\Prism\Providers\Anthropic\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Anthropic\Maps\ToolMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

class Structured implements StructuredStepHandler
{
    use DeterminesContinuation, ExtractsAdditionalContent, ExtractsProviderToolCalls, ExtractsText, HandlesHttpRequests, ProcessesRateLimits, ResolvesThinking;

    protected AnthropicStructuredStrategy $strategy;

    public function __construct(protected PendingRequest $client, protected StructuredRequest $request)
    {
        $this->strategy = self::createStrategy($request);
    }

    public function handle(): Response
    {
        return (new GenerationLoop)->structured($this, $this->request);
    }

    #[\Override]
    public function step(StructuredRequest $request, StepContext $context): StepResult
    {
        if ($context->number === 1) {
            $this->strategy->appendMessages();
        }

        $httpResponse = $this->sendRequest(static::buildHttpRequestPayload($request));

        $data = $httpResponse->json();
        $response = $this->buildResponse($httpResponse);
        $toolCalls = $this->extractToolCalls($data);
        $customToolCalls = $this->filterCustomToolCalls($toolCalls);

        // Calling the structured output tool gives the answer, so the step is
        // the last one even when it also called custom tools.
        $hasStructuredTool = count($customToolCalls) < count($toolCalls);

        return new StepResult(
            message: new AssistantMessage(
                content: $this->extractText($data),
                toolCalls: $toolCalls,
                additionalContent: $response->additionalContent
            ),
            finishReason: $response->finishReason,
            continuation: $hasStructuredTool
                ? Continuation::Stop
                : $this->continuationFor($response->finishReason, $toolCalls),
            text: $response->text,
            toolCalls: $toolCalls,
            executableToolCalls: $customToolCalls,
            providerToolCalls: $this->extractProviderToolCalls($data),
            usage: $response->usage,
            meta: $response->meta,
            additionalContent: $response->additionalContent,
            structured: $hasStructuredTool || $customToolCalls === [] ? ($response->structured ?? []) : [],
            raw: $data,
        );
    }

    /**
     * @param  StructuredRequest  $request
     * @return array<string, mixed>
     */
    #[\Override]
    public static function buildHttpRequestPayload(PrismRequest $request): array
    {
        if (! $request->is(StructuredRequest::class)) {
            throw new InvalidArgumentException('Request must be an instance of '.StructuredRequest::class);
        }

        $structuredStrategy = self::createStrategy($request);

        $basePayload = Arr::whereNotNull([
            'model' => $request->model(),
            'messages' => MessageMap::map($request->messages(), $request->providerOptions()),
            'system' => MessageMap::mapSystemMessages($request->systemPrompts()) ?: null,
            'thinking' => static::resolveThinking($request),
            'max_tokens' => $request->maxTokens() ?? 64000,
            'temperature' => $request->temperature(),
            'top_p' => $request->topP(),
            'tools' => static::buildTools($request) ?: null,
            'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
            'mcp_servers' => $request->providerOptions('mcp_servers'),
            'cache_control' => $request->providerOptions('cache_control'),
            'output_config' => $request->providerOptions('effort') !== null
                ? ['effort' => $request->providerOptions('effort')]
                : null,
            'fallbacks' => $request->providerOptions('fallbacks'),
        ]);

        return $structuredStrategy->mutatePayload($basePayload);
    }

    protected static function createStrategy(StructuredRequest $request): AnthropicStructuredStrategy
    {
        return $request->providerOptions('use_tool_calling')
            ? new ToolStructuredStrategy(request: $request)
            : new NativeOutputFormatStructuredStrategy(request: $request);
    }

    /**
     * @return array<int|string, mixed>
     */
    protected static function buildTools(StructuredRequest $request): array
    {
        $tools = ToolMap::map($request->tools());

        if ($request->providerTools() === []) {
            return $tools;
        }

        $providerTools = array_map(
            fn (ProviderTool $tool): array => [
                'type' => $tool->type,
                'name' => $tool->name,
                ...$tool->options,
            ],
            $request->providerTools()
        );

        return array_merge($providerTools, $tools);
    }

    /**
     * @param  ToolCall[]  $toolCalls
     * @return ToolCall[]
     */
    protected function filterCustomToolCalls(array $toolCalls): array
    {
        return array_filter(
            $toolCalls,
            fn (ToolCall $call): bool => $call->name !== ToolStructuredStrategy::STRUCTURED_OUTPUT_TOOL_NAME
        );
    }

    protected function buildResponse(HttpResponse $httpResponse): Response
    {
        $data = $httpResponse->json();

        $baseResponse = new Response(
            steps: new Collection,
            text: $this->extractText($data),
            structured: [],
            finishReason: FinishReasonMap::map(data_get($data, 'stop_reason', '')),
            usage: new Usage(
                promptTokens: data_get($data, 'usage.input_tokens'),
                completionTokens: data_get($data, 'usage.output_tokens'),
                cacheWriteInputTokens: data_get($data, 'usage.cache_creation_input_tokens'),
                cacheReadInputTokens: data_get($data, 'usage.cache_read_input_tokens'),
                thoughtTokens: data_get($data, 'usage.output_tokens_details.thinking_tokens'),
            ),
            meta: new Meta(
                id: data_get($data, 'id'),
                model: data_get($data, 'model'),
                rateLimits: $this->processRateLimits($httpResponse)
            ),
            additionalContent: $this->extractAdditionalContent($data)
        );

        return $this->strategy->mutateResponse($httpResponse, $baseResponse);
    }
}
