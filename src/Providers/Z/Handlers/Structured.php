<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Z\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Z\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Z\Concerns\MapsUsage;
use Prism\Prism\Providers\Z\Maps\StructuredMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;

class Structured implements StructuredStepHandler
{
    use MapsFinishReason;
    use MapsUsage;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): StructuredResponse
    {
        if ($request->tools() !== []) {
            throw PrismException::unsupportedProviderAction('structured output with tools', 'Z');
        }

        return (new GenerationLoop)->structured($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $response = $this->sendRequest($request);

        $data = $response->json();

        $content = data_get($data, 'choices.0.message.content');

        return new StepResult(
            message: new AssistantMessage($content),
            finishReason: $this->mapFinishReason($data),
            text: $content,
            usage: $this->mapUsage((array) data_get($data, 'usage', [])),
            meta: new Meta(
                id: data_get($data, 'id'),
                model: data_get($data, 'model'),
            ),
        );
    }

    protected function sendRequest(Request $request): ClientResponse
    {
        $structured = new StructuredMap($request->messages(), $request->systemPrompts(), $request->schema());

        $payload = array_merge([
            'model' => $request->model(),
            'messages' => $structured(),
            'response_format' => [
                'type' => 'json_object',
            ],
            'thinking' => [
                'type' => 'disabled',
            ],
        ], Arr::whereNotNull([
            'temperature' => $request->temperature(),
            'top_p' => $request->topP(),
        ]));

        /** @var ClientResponse $response */
        $response = $this->client->post('chat/completions', $payload);

        return $response;
    }
}
