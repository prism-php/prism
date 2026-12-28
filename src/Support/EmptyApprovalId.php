<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\ValueObjects\ToolApprovalResponse;

/**
 * An approval id that is empty, or holds only characters that cannot be seen,
 * names no question. A denial stored under one counts for every question of
 * its step. An approval stored under one counts for no other question.
 *
 * @internal
 */
class EmptyApprovalId
{
    public static function is(string $approvalId): bool
    {
        return ToolCallIdText::bare($approvalId) === '';
    }

    /** Whether this decision denies every question of the step it is stored after. */
    public static function deniesAll(ToolApprovalResponse $decision): bool
    {
        return ! $decision->approved && self::is($decision->approvalId);
    }

    /** Whether this decision, stored after the question's step, denies that question. */
    public static function denies(ToolApprovalResponse $decision, string $approvalId): bool
    {
        return ! $decision->approved && ($decision->approvalId === $approvalId || self::is($decision->approvalId));
    }
}
