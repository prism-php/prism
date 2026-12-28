<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Prism\Prism\ValueObjects\ToolCall;

/**
 * Two tool results in the request, or two tool calls a result would pair
 * with, cannot be told apart, so the request was not sent. The message
 * names a call only where an approved one waits; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismDuplicateToolCallId extends PrismException
{
    public const CODE = 'duplicate_tool_call_id';

    public function __construct(string $waiting = '')
    {
        parent::__construct(
            'Two tool results in this request, or two tool calls a result would pair with, '
            .'could not be told apart, so the request could not be sent.'.$waiting
        );
    }

    /** The same refusal, naming the approved call that waits in this conversation. */
    public function forWaitingCall(ToolCall $call): self
    {
        // An id or a name with other characters stays out of the text.
        $plain = fn (string $text): bool => preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $text) === 1;
        $named = ($plain($call->id) ? "The approved call [{$call->id}]" : 'The approved call').($plain($call->name) ? " to {$call->name}" : '');

        return new self(" {$named} was not run. To go on without it, store a denial for it and send the conversation again.");
    }

    public function code(): string
    {
        return self::CODE;
    }
}
