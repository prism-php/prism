<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A tool result in the request answers no tool call made before it, or its two
 * ids name two calls, or a tool call or result has no id to be sent under, so
 * the request was not sent. The message names a call only where an approved one
 * waits, and a result only by two such ids; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismUnresolvedToolResult extends PrismException
{
    public const CODE = 'unresolved_tool_result';

    public function __construct(string $waiting = '')
    {
        parent::__construct(
            'A tool result in this request does not name a tool call made before it, or a tool '
            .'call or result has no id to be sent under, so the request could not be sent.'.$waiting
        );
    }

    /** The refusal of a result whose two ids name two calls. */
    public static function ofTwoCalls(ToolResult $result): self
    {
        // An id with other characters stays out of the text.
        $plain = array_filter([$result->toolCallId, (string) $result->toolCallResultId], fn (string $id): bool => preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $id) === 1);
        $ids = count($plain) === 2 ? ', ['.implode('] and [', $plain).'],' : '';
        $refusal = new self;
        $refusal->message = "The two ids of a tool result in this request{$ids} name two different tool calls, so the request could not be sent. "
            .'Store the result with the id and the call_id of its own call.';

        return $refusal;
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
