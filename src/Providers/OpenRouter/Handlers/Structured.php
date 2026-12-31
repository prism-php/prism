<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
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
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;

class Structured implements StructuredStepHandler
{
    use BuildsRequestOptions;
    use ExtractsReasoning;
    use MapsFinishReason;
    use MapsUsage;
    use ValidatesResponses;

    /** @var array<string, mixed> */
    protected array $lastResponse = [];

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): StructuredResponse
    {
        try {
            return (new GenerationLoop)->structured($this, $request);
        } catch (PrismStructuredDecodingException $e) {
            throw $this->withResponseContext($e, $this->lastResponse);
        }
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        $this->lastResponse = $data;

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
    protected function withResponseContext(PrismStructuredDecodingException $e, array $data): PrismStructuredDecodingException
    {
        $context = sprintf(
            "\nModel: %s\nFinish reason: %s\nRaw choices: %s",
            data_get($data, 'model', 'unknown'),
            data_get($data, 'choices.0.finish_reason', 'unknown'),
            json_encode(data_get($data, 'choices'), JSON_PRETTY_PRINT)
        );

        return new PrismStructuredDecodingException($e->getMessage().$context);
    }
}
