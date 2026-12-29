<?php

declare(strict_types=1);

namespace Prism\Prism\Generation;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

/**
 * One model response, mapped by a provider.
 */
readonly class StepResult
{
    /**
     * @param  AssistantMessage  $message  Sent back to the provider as is on the next step
     * @param  ToolCall[]  $toolCalls  Recorded on the step, not run
     * @param  ToolCall[]  $executableToolCalls  The tool calls Prism runs; leave out those of a response that was cut off
     * @param  ProviderToolCall[]  $providerToolCalls
     * @param  array<string, mixed>  $additionalContent
     * @param  array<string, mixed>  $structured
     * @param  array<string, mixed>|null  $raw
     * @param  MessagePartWithCitations[]|null  $citations
     * @param  array<string, mixed>  $streamEndContent  The additionalContent of the StreamEndEvent, if this is the last step
     */
    public function __construct(
        public AssistantMessage $message,
        public FinishReason $finishReason,
        public Continuation $continuation = Continuation::Stop,
        public string $text = '',
        public array $toolCalls = [],
        public array $executableToolCalls = [],
        public array $providerToolCalls = [],
        public ?Usage $usage = null,
        public ?Meta $meta = null,
        public array $additionalContent = [],
        public array $structured = [],
        public ?array $raw = null,
        public string $messageId = '',
        public ?array $citations = null,
        public array $streamEndContent = [],
    ) {}
}
