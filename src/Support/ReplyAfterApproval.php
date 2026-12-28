<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/**
 * Whether the assistant already replied after a call was approved. The call
 * may have run then, so it is not run again.
 *
 * @internal
 */
class ReplyAfterApproval
{
    /**
     * Where a message keeps what the model said, and a later request sends it.
     * prism-harness reads this list: its name and place stay as they are.
     */
    public const CONTENT_KEYS = ['content_blocks', 'output_items', 'provider_tool_calls', 'provider_tool_results', 'thinking_blocks', 'thinking', 'reasoning', 'reasoning_details', 'reasoning_content'];

    /**
     * A message that holds a question to a person and nothing the model said
     * is no reply. A finish reason or a note of the application is nothing the
     * model said.
     */
    public static function isReply(mixed $message): bool
    {
        if (! $message instanceof AssistantMessage) {
            return false;
        }

        if ($message->toolApprovalRequests === [] || $message->toolCalls !== [] || $message->content !== '') {
            return true;
        }

        foreach (self::CONTENT_KEYS as $key) {
            if (! in_array($message->additionalContent[$key] ?? null, [null, '', []], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a reply stands after the first decision on this approval id
     * that follows the step, where that decision is an approval.
     *
     * @param  array<int, mixed>  $messages
     */
    public static function follows(array $messages, int $stepIndex, string $approvalId): bool
    {
        $approved = false;

        foreach (array_slice($messages, $stepIndex + 1) as $message) {
            if ($approved && self::isReply($message)) {
                return true;
            }
            if ($approved) {
                continue;
            }
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            $decision = $message->findByApprovalId($approvalId);

            if ($decision?->approved === false) {
                return false;
            }

            $approved = $decision instanceof ToolApprovalResponse;
        }

        return false;
    }
}
