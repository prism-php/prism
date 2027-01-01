<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Ollama\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Ollama\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Ollama\Concerns\MapsToolCalls;
use Prism\Prism\Providers\Ollama\Concerns\MapsUsage;
use Prism\Prism\Providers\Ollama\Concerns\ValidatesResponse;
use Prism\Prism\Providers\Ollama\Maps\MessageMap;
use Prism\Prism\Providers\Ollama\Maps\ToolMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

class Structured implements StructuredStepHandler
{
    use MapsFinishReason;
    use MapsToolCalls;
    use MapsUsage;
    use ValidatesResponse;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): Response
    {
        return (new GenerationLoop)->structured($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        // Ollama does not call tools when format is set, so the answer needs its own request.
        if ($request->tools() === [] || $context->isPastLimit()) {
            return $this->structuredResult($request);
        }

        $data = $this->sendToolRequest($request);

        $this->validateResponse($data);

        $toolCalls = $this->mapToolCalls(data_get($data, 'message.tool_calls') ?? []);

        if ($this->isToolCallFinish($this->mapFinishReason($data)) && $toolCalls !== []) {
            return $this->toolCallResult($request, $data, $toolCalls);
        }

        return $this->structuredResult($request, $this->mapUsage($data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  ToolCall[]  $toolCalls
     */
    protected function toolCallResult(Request $request, array $data, array $toolCalls): StepResult
    {
        $text = data_get($data, 'message.content') ?? '';

        return new StepResult(
            message: new AssistantMessage($text, $toolCalls),
            finishReason: FinishReason::ToolCalls,
            continuation: Continuation::ContinuePastLimit,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $toolCalls,
            usage: $this->mapUsage($data),
            meta: new Meta(id: '', model: $request->model()),
            raw: $data,
        );
    }

    protected function structuredResult(Request $request, Usage $discardedUsage = new Usage(0, 0)): StepResult
    {
        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        $text = data_get($data, 'message.content') ?? '';

        return new StepResult(
            message: new AssistantMessage($text),
            finishReason: $this->mapFinishReason($data),
            text: $text,
            usage: $discardedUsage->plus($this->mapUsage($data)),
            meta: new Meta(id: '', model: $request->model()),
            raw: $data,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendToolRequest(Request $request): array
    {
        return $this->post($request, ['tools' => ToolMap::map($request->tools())]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        return $this->post($request, ['format' => $request->schema()->toArray()]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function post(Request $request, array $options): array
    {
        /** @var \Illuminate\Http\Client\Response $response */
        $response = $this->client->post('api/chat', [
            'model' => $request->model(),
            'messages' => (new MessageMap(array_merge(
                $request->systemPrompts(),
                $request->messages()
            )))->map(),
            ...$options,
            'stream' => false,
            ...Arr::whereNotNull([
                'keep_alive' => $request->providerOptions('keep_alive'),
            ]),
            'options' => Arr::whereNotNull(array_merge([
                'temperature' => $request->temperature(),
                'num_predict' => $request->maxTokens() ?? 2048,
                'top_p' => $request->topP(),
            ], $request->providerOptions())),
        ]);

        return $response->json();
    }
}
