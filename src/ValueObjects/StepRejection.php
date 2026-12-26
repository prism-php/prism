<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

/**
 * A step admission hook's answer that rejects a step without running it:
 * each call of the step gets a result that is sent back to the model in its
 * place, and the loop goes on. A call's result is the text given for its id,
 * else the text given for the step, else 'tool_call_refused'.
 */
readonly class StepRejection
{
    public const DEFAULT_RESULT = 'tool_call_refused';

    /**
     * @param  array<string, string>  $perCall
     */
    protected function __construct(
        public ?string $text,
        public array $perCall,
    ) {}

    /**
     * @param  array<string, string>  $perCall  a result text by call id
     */
    public static function withResults(?string $text = null, array $perCall = []): self
    {
        return new self($text, array_filter($perCall, is_string(...)));
    }

    public function resultFor(ToolCall $toolCall): string
    {
        return $this->perCall[$toolCall->id] ?? $this->text ?? self::DEFAULT_RESULT;
    }
}
