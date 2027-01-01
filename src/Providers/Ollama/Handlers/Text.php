<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Ollama\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\TextStepHandler;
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
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;

class Text implements TextStepHandler
{
    use MapsFinishReason;
    use MapsToolCalls;
    use MapsUsage;
    use ValidatesResponse;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): Response
    {
        return (new GenerationLoop)->text($this, $request);
    }

    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        $text = data_get($data, 'message.content') ?? '';
        $finishReason = $this->mapFinishReason($data);
        $toolCalls = $this->mapToolCalls(data_get($data, 'message.tool_calls') ?? []);
        $executableToolCalls = $this->isToolCallFinish($finishReason) ? $toolCalls : [];

        return new StepResult(
            message: new AssistantMessage($text, $executableToolCalls),
            finishReason: $finishReason,
            continuation: $executableToolCalls === [] ? Continuation::Stop : Continuation::Continue,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $executableToolCalls,
            usage: $this->mapUsage($data),
            meta: new Meta(
                id: '',
                model: $request->model(),
            ),
            raw: $data,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        /** @var \Illuminate\Http\Client\Response $response */
        $response = $this
            ->client
            ->post('api/chat', [
                'model' => $request->model(),
                'messages' => (new MessageMap(array_merge(
                    $request->systemPrompts(),
                    $request->messages()
                )))->map(),
                'tools' => ToolMap::map($request->tools()),
                'stream' => false,
                ...Arr::whereNotNull([
                    'think' => $request->providerOptions('thinking'),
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
