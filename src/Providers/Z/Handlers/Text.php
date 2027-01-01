<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Z\Handlers;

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
use Prism\Prism\Providers\Z\Concerns\MapsFinishReason;
use Prism\Prism\Providers\Z\Concerns\MapsUsage;
use Prism\Prism\Providers\Z\Maps\MessageMap;
use Prism\Prism\Providers\Z\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Z\Maps\ToolMap;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;

class Text implements TextStepHandler
{
    use MapsFinishReason;
    use MapsUsage;

    public function __construct(protected PendingRequest $client) {}

    /**
     * @throws PrismException
     */
    public function handle(Request $request): TextResponse
    {
        return (new GenerationLoop)->text($this, $request);
    }

    /**
     * @throws PrismException
     */
    #[\Override]
    public function step(Request $request, StepContext $context): StepResult
    {
        $response = $this->sendRequest($request);

        $data = $response->json();

        $finishReason = $this->mapFinishReason($data);
        $text = data_get($data, 'choices.0.message.content') ?? '';
        $toolCalls = $this->mapToolCalls(data_get($data, 'choices.0.message.tool_calls', []));
        $endedInToolCalls = $finishReason === FinishReason::ToolCalls;

        if ($endedInToolCalls && $toolCalls === []) {
            throw new PrismException('Z: finish reason is tool_calls but no tool calls found in response');
        }

        return new StepResult(
            message: new AssistantMessage($text, $toolCalls),
            finishReason: $finishReason,
            continuation: $endedInToolCalls ? Continuation::Continue : Continuation::Stop,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $endedInToolCalls ? $toolCalls : [],
            usage: $this->mapUsage((array) data_get($data, 'usage', [])),
            meta: new Meta(
                id: data_get($data, 'id'),
                model: data_get($data, 'model'),
            ),
        );
    }

    protected function sendRequest(Request $request): ClientResponse
    {
        $payload = array_merge([
            'model' => $request->model(),
            'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
        ], Arr::whereNotNull([
            'max_tokens' => $request->maxTokens(),
            'temperature' => $request->temperature(),
            'top_p' => $request->topP(),
            'tools' => ToolMap::map($request->tools()),
            'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
        ]));

        /** @var ClientResponse $response */
        $response = $this->client->post('chat/completions', $payload);

        return $response;
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: data_get($toolCall, 'id'),
            name: data_get($toolCall, 'function.name'),
            arguments: data_get($toolCall, 'function.arguments'),
        ), $toolCalls);
    }
}
