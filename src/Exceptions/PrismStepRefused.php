<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * The caller's step admission hook refused a step before any of its calls
 * ran. code() is the code the hook gave, when it gave a valid one (lower-case
 * words joined by underscores, at most 64 characters), else 'step_refused'.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismStepRefused extends PrismException
{
    public const CODE = 'step_refused';

    private string $refusalCode = self::CODE;

    public function __construct(?string $code = null)
    {
        $this->refusalCode = $code !== null && self::isCode($code) ? $code : self::CODE;

        parent::__construct('The step was refused before any of its tool calls ran.');
    }

    public static function isCode(string $code): bool
    {
        return strlen($code) <= 64 && preg_match('/\A[a-z]+(_[a-z]+)*\z/', $code) === 1;
    }

    public function code(): string
    {
        return $this->refusalCode;
    }
}
