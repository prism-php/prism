<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;

/**
 * The newest step with tool calls of a list of messages, with everything that
 * answers it: what a request class with its own messages() shows of a step.
 *
 * @internal
 */
class ShownStep
{
    /**
     * @param  list<mixed>  $messages
     */
    public function __construct(
        public readonly array $messages,
        public readonly int $index,
        public readonly AssistantMessage $step,
        public readonly ToolResultMessage $answers,
    ) {}

    /**
     * @param  list<mixed>  $messages
     */
    public static function newestIn(array $messages): ?self
    {
        $results = $responses = [];

        foreach (array_reverse($messages, true) as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                return new self($messages, $index, $message, new ToolResultMessage($results, $responses));
            }

            if ($message instanceof ToolResultMessage) {
                $results = [...$message->toolResults, ...$results];
                $responses = [...$message->toolApprovalResponses, ...$responses];
            }
        }

        return null;
    }

    /**
     * @return list<mixed>
     */
    public function messagesBefore(): array
    {
        return array_slice($this->messages, 0, $this->index);
    }

    /** Whether the step asks about this call under this approval id. */
    public function asks(string $callId, string $approvalId): bool
    {
        foreach ($this->step->toolApprovalRequests as $request) {
            if ($request->toolCallId === $callId && $request->approvalId === $approvalId) {
                return true;
            }
        }

        return false;
    }
}
