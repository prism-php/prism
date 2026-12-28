<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * A class of the application extends one of Prism's stream handlers in a way
 * that no longer works. No tool of the step was run. The message names the
 * method; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismUnsupportedOverride extends PrismException
{
    public const REMOVED_METHOD = 'removed_method_override';

    public const ALTERED_TOOL_CALL = 'altered_tool_call';

    public const UNRECORDED_TOOL_CALL = 'unrecorded_tool_call';

    public function __construct(protected string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** @param  string  $class  the part of the handler, in words: `handler` or `state` */
    public static function removedMethod(string $class, string $method): self
    {
        return new self(self::REMOVED_METHOD, "A subclass of Prism's OpenAI Responses stream {$class} defines {$method}(), which Prism no longer calls"
            .($class === 'state' ? ' for these streams' : '').'. Nothing was sent and no tool was run, because a check in that method would be skipped. '
            .'Remove the method. To check or stop tool calls before they run, use withStepAdmission().');
    }

    public static function alteredToolCall(): self
    {
        return new self(self::ALTERED_TOOL_CALL, "A subclass of Prism's OpenAI Responses stream handler overrides captureOutputItem() and left out or changed a finished tool call. "
            .'No tool of this step was run. Pass every function_call item on to parent::captureOutputItem() with its name, arguments, call_id and status as received. '
            .'To check or stop tool calls before they run, use withStepAdmission().');
    }

    public static function unrecordedToolCall(): self
    {
        return new self(self::UNRECORDED_TOOL_CALL, "A subclass of Prism's Anthropic stream handler overrides handleToolUseComplete() and did not record a finished tool call. "
            .'Prism still calls this method, but it runs only the calls that the parent method records. No tool of this step was run. '
            .'Call parent::handleToolUseComplete() in the override. To check or stop tool calls before they run, use withStepAdmission().');
    }

    public function code(): string
    {
        return $this->reason;
    }
}
