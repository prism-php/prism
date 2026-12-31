<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\OpenRouter\Concerns\BuildsRequestOptions;
use Prism\Prism\Providers\OpenRouter\Concerns\ExtractsReasoning;
use Prism\Prism\Providers\OpenRouter\Concerns\MapsFinishReason;
use Prism\Prism\Providers\OpenRouter\Concerns\MapsUsage;
use Prism\Prism\Providers\OpenRouter\Concerns\ValidatesResponses;
use Prism\Prism\Providers\OpenRouter\Maps\MessageMap;
use Prism\Prism\Providers\OpenRouter\Maps\ToolCallMap;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;

class Text implements TextStepHandler
{
    use BuildsRequestOptions;
    use ExtractsReasoning;
    use MapsFinishReason;
    use MapsUsage;
    use ValidatesResponses;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): TextResponse
    {
        return (new GenerationLoop)->text($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        $finishReason = $this->mapFinishReason($data);
        $text = data_get($data, 'choices.0.message.content') ?? '';
        $toolCalls = ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', []));
        $executableToolCalls = $finishReason === FinishReason::ToolCalls ? $toolCalls : [];
        $reasoning = $this->extractReasoning($data);

        return new StepResult(
            message: new AssistantMessage($text, $executableToolCalls, $reasoning),
            finishReason: $finishReason,
            continuation: $executableToolCalls === [] ? Continuation::Stop : Continuation::Continue,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $executableToolCalls,
            usage: $this->mapUsage((array) data_get($data, 'usage', [])),
            meta: new Meta(
                id: data_get($data, 'id', ''),
                model: data_get($data, 'model', $request->model()),
            ),
            additionalContent: $reasoning,
            raw: $data,
        );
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
}
