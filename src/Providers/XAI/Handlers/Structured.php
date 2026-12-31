<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\XAI\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\XAI\Concerns\MapsFinishReason;
use Prism\Prism\Providers\XAI\Concerns\MapsUsage;
use Prism\Prism\Providers\XAI\Concerns\ValidatesResponses;
use Prism\Prism\Providers\XAI\Maps\MessageMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;

class Structured implements StructuredStepHandler
{
    use MapsFinishReason;
    use MapsUsage;
    use ValidatesResponses;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): StructuredResponse
    {
        return (new GenerationLoop)->structured($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $response = $this->sendRequest($request);

        $this->validateResponse($response);

        $data = $response->json();

        $this->handleRefusal(data_get($data, 'choices.0.message', []));

        $rawContent = data_get($data, 'choices.0.message.content') ?? '';
        $parsed = data_get($data, 'choices.0.message.parsed');

        // Some OpenAI-compatible providers (e.g. Cloudflare Workers AI) return
        // content as a parsed object/array instead of a JSON string. Normalize
        // to string for AssistantMessage and extract structured data.
        $content = is_array($rawContent) ? json_encode($rawContent) : $rawContent;
        $parsed ??= is_array($rawContent) ? $rawContent : null;

        return new StepResult(
            message: new AssistantMessage($content),
            finishReason: $this->mapFinishReason($data),
            text: $content,
            usage: $this->mapUsage((array) data_get($data, 'usage', [])),
            meta: new Meta(
                id: data_get($data, 'id'),
                model: data_get($data, 'model'),
            ),
            structured: $parsed ?? [],
            raw: $data,
        );
    }

    protected function sendRequest(Request $request): ClientResponse
    {

        $responseFormat = $this->buildResponseFormat($request);

        /** @var ClientResponse $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                'max_tokens' => $request->maxTokens() ?? 2048,
                'response_format' => $responseFormat,
            ], Arr::whereNotNull([
                'temperature' => $request->temperature(),
                'top_p' => $request->topP(),
            ]))
        );

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildResponseFormat(Request $request): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => Arr::whereNotNull([
                'name' => $request->schema()->name(),
                'schema' => $request->schema()->toArray(),
                'strict' => $request->providerOptions('schema.strict') ? true : null,
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function handleRefusal(array $message): void
    {
        if (data_get($message, 'refusal') !== null) {
            throw new PrismException(sprintf('XAI Refusal: %s', $message['refusal']));
        }
    }
}
