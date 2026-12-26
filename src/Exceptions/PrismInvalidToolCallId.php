<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * A tool call or result has an id that cannot be used: an empty one where its
 * format sends one (no id at all, or one made of nothing but invisible
 * characters), or one that differs from another call's only at its ends (see
 * ToolCallIdText). Nothing was sent under it and no tool ran. The message
 * names no id, tool or content; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismInvalidToolCallId extends PrismException
{
    public const CODE = 'invalid_tool_call_id';

    public function __construct(string $message = 'A tool call or result in this request has an empty id where one is sent, so the request could not be sent. To go on, give the call and its result one id that is not empty, then send the conversation again.')
    {
        parent::__construct($message);
    }

    public static function alike(): self
    {
        return new self('Two tool calls in this conversation have ids that differ only by spaces or invisible characters at their ends, so an answer could reach the wrong one.');
    }

    public function code(): string
    {
        return self::CODE;
    }
}
