<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Exception;
use JsonSerializable;
use Prism\Prism\ValueObjects\StreamFailureUsage;
use Prism\Prism\ValueObjects\ToolCall;
use Throwable;

class PrismException extends Exception implements JsonSerializable
{
    private ?StreamFailureUsage $streamFailureUsage = null;

    public function streamFailureUsage(): ?StreamFailureUsage
    {
        return $this->streamFailureUsage;
    }

    public function withStreamFailureUsage(?StreamFailureUsage $usage): static
    {
        $this->streamFailureUsage = $usage;

        return $this;
    }

    /**
     * Preserve the existing public JSON fields; never expose Exception internals.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $public = [];
        foreach ((array) $this as $key => $value) {
            if (! str_contains((string) $key, "\0")) {
                $public[$key] = $value;
            }
        }

        return [...$public, ...($this->streamFailureUsage instanceof StreamFailureUsage ? ['failure_usage' => $this->streamFailureUsage->toArray()] : [])];
    }

    public ?int $httpStatus = null;

    public ?string $responseBody = null;

    public static function promptOrMessages(): self
    {
        return new self('You can only use `prompt` or `messages`');
    }

    public static function toolNotFound(string $name, Throwable $previous): self
    {
        return new self(
            sprintf('Tool (%s) not found', $name),
            previous: $previous
        );
    }

    public static function multipleToolsFound(string $name, Throwable $previous): self
    {
        return new self(
            sprintf('Multiple tools with the name %s found', $name),
            previous: $previous
        );
    }

    public static function toolCallFailed(ToolCall $toolCall, Throwable $previous): self
    {
        return new self(
            sprintf('Calling %s tool failed', $toolCall->name),
            previous: $previous
        );
    }

    public static function malformedToolCallArguments(string $toolName, Throwable $previous): PrismMalformedToolCallArguments
    {
        return new PrismMalformedToolCallArguments(
            sprintf('Tool call arguments for tool %s are not valid JSON', $toolName),
            previous: $previous
        );
    }

    public static function serverToolInputIsText(string $toolName): PrismMalformedToolCallArguments
    {
        return new PrismMalformedToolCallArguments(sprintf('The input of server tool call %s is text, not a JSON object. Decode a stored input before it is sent.', $toolName));
    }

    public static function toolCallArgumentsNotAnObject(string $toolName): self
    {
        return new self(sprintf('Tool call arguments for tool %s are not a JSON object', $toolName));
    }

    public static function toolCallArgumentsNotDeclared(string $toolName): self
    {
        return new self(sprintf('Tool call arguments for tool %s cannot be used: they name a parameter the tool does not declare', $toolName));
    }

    public static function toolApprovalExpired(string $toolName): self
    {
        return new self(sprintf('Not run: the approval for tool %s was recorded by an earlier version and has expired. Call the tool again if it is still needed, and the person will be asked to approve it again.', $toolName));
    }

    public static function invalidParameterInTool(string $toolName, Throwable $previous): self
    {
        return new self(
            sprintf('Invalid parameters for tool : %s', $toolName),
            previous: $previous
        );
    }

    public static function invalidReturnTypeInTool(string $toolName, Throwable $previous): self
    {
        return new self(
            sprintf('Invalid return type for tool : %s. Tools must return string.', $toolName),
            previous: $previous
        );
    }

    public static function providerResponseError(
        string $message,
        ?int $httpStatus = null,
        ?string $responseBody = null,
    ): self {
        $e = new self($message);
        $e->httpStatus = $httpStatus;
        $e->responseBody = $responseBody;

        return $e;
    }

    public static function providerRequestError(string $model, Throwable $previous): self
    {
        return new self(vsprintf('Sending to model (%s) failed: %s', [
            $model,
            $previous->getMessage(),
        ]), previous: $previous);
    }

    public static function providerRequestErrorWithDetails(
        string $provider,
        int $statusCode,
        ?string $errorType,
        ?string $errorMessage,
        ?Throwable $previous = null
    ): self {
        $message = sprintf(
            '%s Error [%d]: %s%s',
            $provider,
            $statusCode,
            $errorType !== null ? "{$errorType} - " : '',
            $errorMessage ?? 'Unknown error'
        );

        return new self($message, $statusCode, $previous);
    }

    public static function unsupportedProviderAction(string $method, string $provider): self
    {
        return new self(sprintf(
            '%s is not supported by %s',
            ucfirst($method),
            $provider,
        ));
    }
}
