<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Throwable;

/**
 * A stream that cannot be read as the provider's messages: a chunk that is not
 * JSON, or a tool-call piece that does not belong to exactly one call. The
 * message names the provider only; the CODE is the contract.
 */
class PrismStreamDecodeException extends PrismException
{
    public const CODE = 'stream_decode_error';

    public function __construct(string $provider, ?Throwable $previous = null, ?string $reason = null)
    {
        parent::__construct(
            sprintf('Could not decode stream from %s', $provider).($reason === null ? '' : ": {$reason}"),
            previous: $previous
        );
    }

    public static function unplacedToolCallPiece(string $provider): self
    {
        return new self($provider, reason: 'a tool-call piece does not belong to exactly one call');
    }

    public static function unreadablePiece(string $provider): self
    {
        return new self($provider, reason: 'a piece of the reply does not have the form Prism reads');
    }

    public static function unfinishedToolCall(string $provider): self
    {
        return new self($provider, reason: 'a completed reply holds a tool call that is not finished');
    }

    public static function toolCallNotLast(string $provider): self
    {
        return new self($provider, reason: 'the response leaves its status out and does not end with a completed function call');
    }

    public function code(): string
    {
        return self::CODE;
    }
}
