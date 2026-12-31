<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Gemini\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Gemini\Concerns\MapsUsage;
use Prism\Prism\Providers\Gemini\Concerns\ValidatesResponse;
use Prism\Prism\Providers\Gemini\Maps\CitationMapper;
use Prism\Prism\Providers\Gemini\Maps\FinishReasonMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Providers\Gemini\Maps\ToolCallMap;
use Prism\Prism\Providers\Gemini\Maps\ToolConfigMap;
use Prism\Prism\Providers\Gemini\Maps\ToolMap;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ProviderTool;

class Text implements TextStepHandler
{
    use MapsUsage, ValidatesResponse;

    public function __construct(
        protected PendingRequest $client,
        #[\SensitiveParameter] protected string $apiKey,
    ) {}

    public function handle(Request $request): TextResponse
    {
        return (new GenerationLoop)->text($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $response = $this->sendRequest($request);

        $this->validateResponse($response);

        $data = $response->json();
        $finishReason = FinishReasonMap::fromResponse($data, $this->hasToolCalls($data));
        $endedInToolCalls = $finishReason === FinishReason::ToolCalls;
        $text = $this->extractTextContent($data);
        $toolCalls = $endedInToolCalls ? ToolCallMap::map(data_get($data, 'candidates.0.content.parts', [])) : [];
        $thoughtSummaries = $this->extractThoughtSummaries($data);

        return new StepResult(
            message: new AssistantMessage($text, $toolCalls),
            finishReason: $finishReason,
            continuation: $endedInToolCalls ? Continuation::Continue : Continuation::Stop,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $toolCalls,
            usage: $this->mapUsage($data),
            meta: new Meta(
                id: data_get($data, 'id', ''),
                model: data_get($data, 'modelVersion', ''),
            ),
            additionalContent: Arr::whereNotNull([
                'citations' => CitationMapper::mapFromGemini(data_get($data, 'candidates.0', [])) ?: null,
                'searchEntryPoint' => data_get($data, 'candidates.0.groundingMetadata.searchEntryPoint'),
                'searchQueries' => data_get($data, 'candidates.0.groundingMetadata.webSearchQueries'),
                'urlMetadata' => data_get($data, 'candidates.0.urlContextMetadata.urlMetadata'),
                'thoughtSummaries' => $thoughtSummaries !== [] ? $thoughtSummaries : null,
            ]),
            raw: $data,
        );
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
            'topK' => $request->topK(),
            'maxOutputTokens' => $request->maxTokens(),
            'thinkingConfig' => $thinkingConfig,
        ]);

        $hasBothToolTypes = $request->tools() !== [] && $request->providerTools() !== [];

        $tools = [];

        if ($request->providerTools() !== []) {
            $tools = array_map(
                fn (ProviderTool $providerTool): array => [
                    $providerTool->type => $providerTool->options !== [] ? $providerTool->options : (object) [],
                ],
                $request->providerTools()
            );
        }

        if ($request->tools() !== []) {
            $tools[] = ['function_declarations' => ToolMap::map($request->tools())];
        }

        $toolConfig = ToolConfigMap::map($request->toolChoice(), $hasBothToolTypes);

        /** @var ClientResponse $response */
        $response = $this->client->post(
            "{$request->model()}:generateContent",
            Arr::whereNotNull([
                ...(new MessageMap($request->messages(), $request->systemPrompts()))(),
                'cachedContent' => $providerOptions['cachedContentName'] ?? null,
                'generationConfig' => $generationConfig !== [] ? $generationConfig : null,
                'tools' => $tools !== [] ? $tools : null,
                'tool_config' => $toolConfig,
                'safetySettings' => $providerOptions['safetySettings'] ?? null,
                'service_tier' => $providerOptions['serviceTier'] ?? null,
            ])
        );

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractTextContent(array $data): string
    {
        $parts = data_get($data, 'candidates.0.content.parts', []);
        $textParts = [];

        foreach ($parts as $part) {
            // Only include text from parts that are NOT thoughts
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
            // Collect text from parts marked as thoughts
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
}
