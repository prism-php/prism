<?php

namespace Prism\Prism\Providers\Perplexity\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Prism\Prism\Contracts\StructuredStepHandler;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Perplexity\Concerns\ExtractsAdditionalContent;
use Prism\Prism\Providers\Perplexity\Concerns\ExtractsFinishReason;
use Prism\Prism\Providers\Perplexity\Concerns\ExtractsMeta;
use Prism\Prism\Providers\Perplexity\Concerns\ExtractsStructuredOutput;
use Prism\Prism\Providers\Perplexity\Concerns\ExtractsUsage;
use Prism\Prism\Providers\Perplexity\Concerns\HandlesHttpRequests;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;

class Structured implements StructuredStepHandler
{
    use ExtractsAdditionalContent;
    use ExtractsFinishReason;
    use ExtractsMeta;
    use ExtractsStructuredOutput;
    use ExtractsUsage;
    use HandlesHttpRequests;

    public function __construct(
        protected PendingRequest $client,
    ) {}

    public function handle(StructuredRequest $request): StructuredResponse
    {
        return (new GenerationLoop)->structured($this, $request);
    }

    #[\Override]
    public function step(StructuredRequest $request, StepContext $context): StepResult
    {
        $data = $this->sendRequest($this->client, $request)->json();
        $rawContent = data_get($data, 'choices.{last}.message.content');

        return new StepResult(
            message: new AssistantMessage($rawContent),
            finishReason: $this->extractsFinishReason($data),
            text: $rawContent,
            usage: $this->extractUsage($data),
            meta: $this->extractsMeta($data),
            additionalContent: $this->extractsAdditionalContent($data),
            structured: $this->parseStructuredOutput($rawContent),
        );
    }
}
