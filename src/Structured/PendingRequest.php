<?php

declare(strict_types=1);

namespace Prism\Prism\Structured;

use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\AdmitsSteps;
use Prism\Prism\Concerns\ConfiguresClient;
use Prism\Prism\Concerns\ConfiguresGeneration;
use Prism\Prism\Concerns\ConfiguresModels;
use Prism\Prism\Concerns\ConfiguresProviders;
use Prism\Prism\Concerns\ConfiguresStructuredOutput;
use Prism\Prism\Concerns\ConfiguresTools;
use Prism\Prism\Concerns\HasMessages;
use Prism\Prism\Concerns\HasPrompts;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Concerns\HasProviderTools;
use Prism\Prism\Concerns\HasReasoning;
use Prism\Prism\Concerns\HasSchema;
use Prism\Prism\Concerns\HasTelemetryMetadata;
use Prism\Prism\Concerns\HasTools;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\TelemetryOperation;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\CacheHints;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Telemetry\Telemetry;
use Prism\Prism\ValueObjects\Messages\UserMessage;

class PendingRequest
{
    use AdmitsSteps;
    use ConfiguresClient;
    use ConfiguresGeneration;
    use ConfiguresModels;
    use ConfiguresProviders;
    use ConfiguresStructuredOutput;
    use ConfiguresTools;
    use HasMessages;
    use HasPrompts;
    use HasProviderOptions;
    use HasProviderTools;
    use HasReasoning;
    use HasSchema;
    use HasTelemetryMetadata;
    use HasTools;

    /**
     * @deprecated Use `asStructured` instead.
     */
    public function generate(): Response
    {
        return $this->asStructured();
    }

    public function asStructured(): Response
    {
        $request = $this->toRequest();

        $context = Telemetry::start(TelemetryOperation::Structured, $this->providerKey(), $request->model(), $request, $this->telemetryUserId, $this->telemetrySessionId);

        try {
            $response = ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): Response => $this->provider->structured($request));

            Telemetry::completed($context, $response, $response->finishReason, $response->usage);

            return $response;
        } catch (RequestException $e) {
            Telemetry::failed($context, $e);

            $this->provider->handleRequestException($request->model(), $e);
        } finally {
            Telemetry::end($context);
        }
    }

    /**
     * The key this request's provider pairs a tool result with its call by:
     * ToolCallIds::BY_NAME, ToolCallIds::BY_ID or ToolCallIds::BY_CALL_ID.
     */
    public function toolResultPairing(): string
    {
        return $this->toRequest()->toolResultPairing();
    }

    public function toRequest(): Request
    {
        if ($this->messages && $this->hasPrompt()) {
            throw PrismException::promptOrMessages();
        }

        $messages = [...$this->threadMessages(), ...$this->messages];

        if ($this->hasPrompt()) {
            $messages[] = new UserMessage($this->prompt, $this->additionalContent);
        }

        if (! $this->schema instanceof Schema) {
            throw new PrismException('A schema is required for structured output');
        }

        CacheHints::warnIfMisordered($messages);

        $request = new Request(
            systemPrompts: $this->systemPrompts,
            model: $this->model,
            providerKey: $this->providerKey(),
            prompt: $this->prompt,
            messages: $messages,
            maxTokens: $this->maxTokens,
            temperature: $this->temperature,
            topP: $this->topP,
            topK: $this->topK,
            clientOptions: $this->clientOptions,
            clientRetry: $this->clientRetry,
            schema: $this->schema,
            mode: $this->structuredMode,
            tools: $this->tools,
            toolChoice: $this->toolChoice,
            maxSteps: $this->maxSteps,
            providerOptions: $this->providerOptions,
            providerTools: $this->providerTools,
            reasoningEnabled: $this->reasoningEnabled,
        );

        $request->admitsStepsWith($this->stepAdmission);

        // The request is checked by the key its format pairs a tool result by.
        if (isset($this->provider)) {
            $this->provider->markRequestFormat($request);
            $request->isSentBy($this->providerKey(), ReplayPreflight::handlerOf($this->provider, $request));
        }

        return $request;
    }
}
