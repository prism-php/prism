<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\OpenAI\Concerns\BuildsTools;
use Prism\Prism\Providers\OpenAI\Concerns\ExtractsCitations;
use Prism\Prism\Providers\OpenAI\Concerns\MapsFinishReason;
use Prism\Prism\Providers\OpenAI\Concerns\MapsUsage;
use Prism\Prism\Providers\OpenAI\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\OpenAI\Concerns\ValidatesResponse;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Providers\OpenAI\Maps\ProviderToolCallMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolCallMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolChoiceMap;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;

class Text implements TextStepHandler
{
    use BuildsTools;
    use ExtractsCitations;
    use MapsFinishReason;
    use MapsUsage;
    use ProcessRateLimits;
    use ValidatesResponse;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): Response
    {
        return (new GenerationLoop)->text($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $response = $this->sendRequest($request);

        $this->validateResponse($response);

        $data = $response->json();
        $finishReason = $this->mapFinishReason($data);

        if ($this->exceededMaxOutputTokens($data, $finishReason)) {
            throw new PrismException(sprintf(
                'OpenAI: max tokens exceeded (status: %s, type: %s). If using a reasoning model, increase max_tokens to account for internal reasoning token usage.',
                data_get($data, 'output.{last}.status', 'n/a'),
                data_get($data, 'output.{last}.type', 'n/a'),
            ));
        }

        /** @var array<array-key, array<string, mixed>> $output */
        $output = data_get($data, 'output', []);
        $citations = $this->extractCitations($data);
        $providerToolCalls = ProviderToolCallMap::map($output);
        $replayContent = OutputItems::replayContent($output, $finishReason);
        $functionCalls = $finishReason === FinishReason::ToolCalls
            ? array_filter($output, fn (array $item): bool => $item['type'] === 'function_call')
            : [];
        $toolCallsWithReasoning = ToolCallMap::map(
            $functionCalls,
            array_filter($output, fn (array $item): bool => $item['type'] === 'reasoning'),
        );

        return new StepResult(
            message: new AssistantMessage(
                content: OutputItems::text($output),
                toolCalls: $toolCallsWithReasoning,
                additionalContent: [
                    ...Arr::whereNotNull([
                        'citations' => $citations,
                        'provider_tool_calls' => $providerToolCalls === [] ? null : $providerToolCalls,
                    ]),
                    ...$replayContent,
                ],
            ),
            finishReason: $finishReason,
            continuation: $finishReason === FinishReason::ToolCalls ? Continuation::Continue : Continuation::Stop,
            text: OutputItems::text($output),
            toolCalls: ToolCallMap::map($functionCalls),
            executableToolCalls: $toolCallsWithReasoning,
            providerToolCalls: $providerToolCalls,
            usage: $this->mapUsage($data),
            meta: new Meta(
                id: data_get($data, 'id'),
                model: data_get($data, 'model'),
                rateLimits: $this->processRateLimits($response),
                serviceTier: data_get($data, 'service_tier'),
            ),
            additionalContent: [
                ...$this->extractAdditionalContent($output, $citations),
                ...$replayContent,
            ],
            raw: $data,
        );
    }

    protected function sendRequest(Request $request): ClientResponse
    {
        /** @var ClientResponse $response */
        $response = $this->client->post(
            'responses',
            array_merge([
                'model' => $request->model(),
                'input' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            ], Arr::whereNotNull([
                'max_output_tokens' => $request->maxTokens(),
                'temperature' => $request->temperature(),
                'top_p' => $request->topP(),
                'metadata' => $request->providerOptions('metadata'),
                'tools' => $this->buildTools($request),
                'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
                'parallel_tool_calls' => $request->providerOptions('parallel_tool_calls'),
                'previous_response_id' => $request->providerOptions('previous_response_id'),
                'service_tier' => $request->providerOptions('service_tier'),
                'text' => $request->providerOptions('text_verbosity') ? [
                    'verbosity' => $request->providerOptions('text_verbosity'),
                ] : null,
                'truncation' => $request->providerOptions('truncation'),
                'reasoning' => $request->providerOptions('reasoning'),
                'store' => $request->providerOptions('store'),
            ]))
        );

        return $response;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $output
     * @param  MessagePartWithCitations[]|null  $citations
     * @return array<string, mixed>
     */
    protected function extractAdditionalContent(array $output, ?array $citations): array
    {
        return Arr::whereNotNull([
            'citations' => $citations,
            'searchQueries' => collect($output)
                ->filter(fn (array $item): bool => ($item['type'] ?? null) === 'web_search_call')
                ->filter(fn (array $item): bool => data_get($item, 'action.type') === 'search')
                ->map(fn (array $item): ?string => data_get($item, 'action.query'))
                ->filter()
                ->unique()
                ->values()
                ->toArray() ?: null,
            'openPageUrls' => collect($output)
                ->filter(fn (array $item): bool => ($item['type'] ?? null) === 'web_search_call')
                ->filter(fn (array $item): bool => data_get($item, 'action.type') === 'open_page')
                ->map(fn (array $item): ?string => data_get($item, 'action.url'))
                ->filter()
                ->unique()
                ->values()
                ->toArray() ?: null,
            'findInPagePatterns' => collect($output)
                ->filter(fn (array $item): bool => ($item['type'] ?? null) === 'web_search_call')
                ->filter(fn (array $item): bool => data_get($item, 'action.type') === 'find_in_page')
                ->map(fn (array $item): ?string => data_get($item, 'action.pattern'))
                ->filter()
                ->unique()
                ->values()
                ->toArray() ?: null,
            'reasoningSummaries' => collect($output)
                ->filter(fn (array $output): bool => $output['type'] === 'reasoning')
                ->flatMap(fn (array $output): array => Arr::pluck($output['summary'] ?? [], 'text'))
                ->filter()
                ->toArray(),
        ]);
    }
}
