<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Support;

use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Streaming\StatedArguments;
use Prism\Prism\Streaming\ToolCallId;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * One function call of a streamed Responses step, from its opening to the one
 * ToolCall the event, the approval request, the stored call, the replayed item
 * and the run all take.
 *
 * The arguments arrive in pieces, whole, or both. When there are pieces, the
 * joined pieces are the arguments; otherwise the whole form is. Every whole
 * form that is given must be the same arguments: equal text, or JSON of the
 * same value. A whole form that is missing, null or empty says nothing.
 */
class StreamedFunctionCall
{
    /** The id the events use: the provider's item id, or one made here. */
    public readonly string $id;

    private string $pieces = '';

    private mixed $whole = null;

    private bool $finished = false;

    /** Something was placed here by position alone, and no finished item has confirmed it. */
    private bool $unconfirmed = false;

    /** The reply ended early after this call, so arguments that are missing may have been lost. */
    private bool $cutOff = false;

    /** The arguments as they arrived, also where the call has unusable ones instead. */
    private mixed $arrived = null;

    /** The arguments of an item of the call that ended without being finished. */
    private mixed $unfinished = null;

    private ?ToolCall $toolCall = null;

    /** @var array<string, mixed> */
    private array $item = [];

    /**
     * @param  mixed  $opened  the arguments the opening event carried
     * @param  array<string, mixed>  $reasoningSummary
     */
    public function __construct(
        public ?string $itemId,
        public readonly string $callId,
        private ?string $name,
        public readonly ?int $index,
        private readonly mixed $opened = null,
        private readonly ?string $reasoningId = null,
        private readonly array $reasoningSummary = [],
    ) {
        $this->id = ToolCallId::resolve($itemId, 'openai');
    }

    public function name(): string
    {
        return ToolCallIds::receivedName($this->name);
    }

    public function awaitConfirmation(): void
    {
        $this->unconfirmed = true;
    }

    /**
     * Whether a call with this name and these arguments says the same as this
     * one. Arguments are compared as the values they are read as; none is the
     * same as an empty object.
     *
     * @throws PrismStreamDecodeException
     */
    public function is(mixed $name, mixed $arguments): bool
    {
        $read = fn (mixed $value): mixed => $value === null || $value === '' ? [] : $value;

        return ($this->name ?? '') !== '' && $name === $this->name && StatedArguments::same($read($this->arguments()), $read($arguments));
    }

    public function cutOff(): void
    {
        $this->cutOff = true;
    }

    /**
     * Whether argument events gave the call these arguments. What the opening
     * event carried does not count, and missing arguments are not the same.
     *
     * @throws PrismStreamDecodeException
     */
    public function wasSent(mixed $arguments): bool
    {
        $sent = $this->pieces !== '' ? $this->pieces : $this->whole;

        return ! in_array($sent, [null, ''], true) && ! in_array($arguments, [null, ''], true) && StatedArguments::same($sent, $arguments);
    }

    public function leaveUnfinished(mixed $arguments): void
    {
        if ($this->holds($arguments)) {
            $this->unfinished = $arguments;
        }
    }

    /**
     * Whether arguments other than none arrived, whole or not.
     *
     * @throws PrismStreamDecodeException
     */
    public function hasValues(): bool
    {
        if ($this->holds($this->arguments())) {
            return true;
        }

        return $this->unfinished !== null;
    }

    /**
     * Whether nothing gave the call its arguments, not even an empty object.
     *
     * @throws PrismStreamDecodeException
     */
    public function lacksArguments(): bool
    {
        return in_array($this->arguments(), [null, ''], true);
    }

    /** @throws PrismStreamDecodeException */
    public function named(mixed $name): void
    {
        if (! is_string($name) || $name === '' || $name === $this->name) {
            return;
        }

        if (($this->name ?? '') !== '' || $this->toolCall instanceof ToolCall) {
            throw $this->contradiction();
        }

        $this->name = $name;
    }

    /** @throws PrismStreamDecodeException */
    public function append(string $piece): void
    {
        if ($piece === '') {
            return;
        }

        if ($this->whole !== null || $this->toolCall instanceof ToolCall) {
            throw $this->contradiction();
        }

        $this->pieces .= $piece;
    }

    /**
     * An event that ends the call, with or without the whole arguments.
     *
     * @param  array<string, mixed>|null  $item  the finished item, when that is what ended it
     *
     * @throws PrismStreamDecodeException
     */
    public function finish(mixed $arguments, ?array $item = null): void
    {
        $this->finished = true;

        if ($item !== null && $this->item === []) {
            $this->item = $item;
        }

        if ($arguments === null || $arguments === '') {
            return;
        }

        $known = $this->arguments();

        if ($known !== null && ! StatedArguments::same($known, $arguments)) {
            throw $this->contradiction();
        }

        $this->whole ??= $arguments;

        if ($item !== null) {
            $this->unconfirmed = false;
        }
    }

    /**
     * The call, the first time its arguments are certain, and null otherwise.
     * Once the response is complete nothing more can arrive, so a finished
     * call without arguments has none, or unusable ones when it was cut off.
     *
     * @throws PrismStreamDecodeException when the response is complete and the call is not
     */
    public function settle(bool $responseCompleted = false): ?ToolCall
    {
        if ($this->toolCall instanceof ToolCall) {
            return null;
        }

        if (! $this->finished || $this->unconfirmed) {
            return $responseCompleted ? throw $this->contradiction() : null;
        }

        $arguments = $this->arguments();

        if ($arguments === null && ! $responseCompleted) {
            return null;
        }

        $this->arrived = $arguments ??= $this->opened;

        return $this->toolCall = new ToolCall(
            id: $this->id,
            name: $this->name(),
            arguments: $this->cutOff ? OutputItems::argumentsOfCutOffCall($arguments) : $arguments,
            resultId: $this->callId,
            reasoningId: $this->reasoningId,
            reasoningSummary: $this->reasoningSummary,
        );
    }

    /** Whether the stream gave the call's own finished item. */
    public function hasFinishedItem(): bool
    {
        return $this->item !== [];
    }

    public function toolCall(): ?ToolCall
    {
        return $this->toolCall;
    }

    /**
     * The output item that replays beside the call, holding the call's own
     * values. Its id is only ever one the provider sent.
     *
     * @return array<string, mixed>|null
     */
    public function outputItem(): ?array
    {
        if (! $this->toolCall instanceof ToolCall) {
            return null;
        }

        $item = [
            // The provider's own fields, in the order it sent them, and none it did not send.
            ...($this->item === [] ? ['type' => 'function_call', 'status' => 'completed'] : $this->item),
            'id' => $this->itemId,
            'call_id' => $this->callId,
            'name' => $this->toolCall->name,
        ];

        // Of a cut-off call without arguments, the field stays as the provider sent it.
        if (! $this->cutOff || ! in_array($this->arrived, [null, ''], true)) {
            $item['arguments'] = $this->cutOff ? $this->arrived : $this->toolCall->arguments;
        }

        if ($this->itemId === null) {
            unset($item['id']);
        }

        return $item;
    }

    protected function holds(mixed $arguments): bool
    {
        $call = new ToolCall('', '', ToolCall::storableArguments($arguments));

        if ($call->withoutMalformedArguments() !== $call) {
            return true;
        }

        return $call->arguments() !== [];
    }

    /**
     * The arguments so far, or null when nothing has given any. Empty ones on
     * the opening event are a placeholder, not a value.
     *
     * @throws PrismStreamDecodeException
     */
    protected function arguments(): mixed
    {
        $opened = in_array($this->opened, [null, '', '{}', []], true) ? null : $this->opened;
        $known = $this->pieces !== '' ? $this->pieces : $this->whole;

        if ($known !== null && $opened !== null && ! StatedArguments::same($known, $opened)) {
            throw $this->contradiction();
        }

        return $known ?? $opened;
    }

    protected function contradiction(): PrismStreamDecodeException
    {
        return PrismStreamDecodeException::unplacedToolCallPiece('OpenAI');
    }
}
