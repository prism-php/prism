<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Groq\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Groq\Concerns\MapsUsage;
use Prism\Prism\Providers\Groq\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\Groq\Concerns\ValidateResponse;
use Prism\Prism\Providers\Groq\Maps\FinishReasonMap;
use Prism\Prism\Providers\Groq\Maps\MessageMap;
use Prism\Prism\Providers\Groq\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Groq\Maps\ToolMap;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;

class Text implements TextStepHandler
{
    use MapsUsage, ProcessRateLimits, ValidateResponse;

    public function __construct(protected PendingRequest $client) {}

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

        $finishReason = FinishReasonMap::map(data_get($data, 'choices.0.finish_reason', ''));
        $text = data_get($data, 'choices.0.message.content') ?? '';
        $toolCalls = $this->mapToolCalls(data_get($data, 'choices.0.message.tool_calls', []) ?? []);
        $executableToolCalls = $finishReason === FinishReason::ToolCalls ? $toolCalls : [];

        return new StepResult(
            message: new AssistantMessage($text, $executableToolCalls),
            finishReason: $finishReason,
            continuation: $executableToolCalls === [] ? Continuation::Stop : Continuation::Continue,
            text: $text,
            toolCalls: $toolCalls,
            executableToolCalls: $executableToolCalls,
            usage: $this->mapUsage(data_get($data, 'usage') ?? []),
            meta: new Meta(
                id: data_get($data, 'id'),
                model: data_get($data, 'model'),
                rateLimits: $this->processRateLimits($response),
            ),
            raw: $data,
        );
    }

    protected function sendRequest(Request $request): ClientResponse
    {
        /** @var ClientResponse $response */
        $response = $this->client->post(
            'chat/completions',
            Arr::whereNotNull([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                'max_tokens' => $request->maxTokens(),
                'temperature' => $request->temperature(),
                'top_p' => $request->topP(),
                'tools' => ToolMap::map($request->tools()),
                'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
            ])
        );

        return $response;
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_map(function (array $toolCall): ToolCall {
            $name = data_get($toolCall, 'function.name', '');
            $arguments = data_get($toolCall, 'function.arguments', '{}');

            // Some Llama models (e.g. llama-3.3-70b-versatile on Groq) embed
            // the arguments JSON directly in the function name field, separated
            // by a comma: "tool_name,{\"arg\":\"val\"}". Groq then rejects the
            // follow-up turn because the mangled name is not in request.tools.
            // Detect this pattern and split the name from the inline arguments.
            if (is_string($name) && str_contains($name, ',{')) {
                [$extractedName, $inlineArgs] = explode(',', $name, 2);
                if (json_decode($inlineArgs) !== null) {
                    $name = $extractedName;
                    $arguments = $inlineArgs;
                }
            }

            return new ToolCall(
                id: data_get($toolCall, 'id'),
                name: $name,
                arguments: $arguments ?: '{}',
            );
        }, $toolCalls);
    }
}
