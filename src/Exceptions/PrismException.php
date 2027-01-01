<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Exception;
use Prism\Prism\ValueObjects\ToolCall;
use Psr\Http\Message\UriInterface;
use Throwable;

class PrismException extends Exception
{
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

    public static function ignoredHandlerOverride(string $handler, string $method): self
    {
        return new self(sprintf(
            '%s defines %s(), but GenerationLoop runs the tools and never calls it. Remove the method. To block or change a tool, do it in the tool itself.',
            $handler,
            $method,
        ));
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

    public static function crossOriginRedirect(UriInterface $from, UriInterface $to): self
    {
        $origin = fn (UriInterface $uri): string => $uri->getScheme().'://'.$uri->getHost()
            .($uri->getPort() === null ? '' : ':'.$uri->getPort());

        return new self(sprintf(
            'Refused to follow a redirect from %s to %s. If you trust that host, set it as the provider url.',
            $origin($from),
            $origin($to),
        ));
    }
}
