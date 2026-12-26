<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A decision about a tool call that asked for approval. Only true, 1 and "1"
 * approve it. Every other value denies it, and false, 0 and "0" are the ones
 * that say so: after any other the model reads UNCLEAR, not the reason given.
 *
 * @implements Arrayable<string, mixed>
 */
readonly class ToolApprovalResponse implements Arrayable
{
    /** What the model reads after an answer that says neither yes nor no. */
    public const UNCLEAR = 'Not approved: the stored answer was not a clear yes.';

    public bool $approved;

    protected bool $unclear;

    /** @param  mixed  $approved  the decision, as the application stored it */
    public function __construct(
        public string $approvalId,
        mixed $approved,
        public ?string $reason = null,
    ) {
        $this->approved = in_array($approved, [true, 1, '1'], true);
        $this->unclear = ! $this->approved && ! in_array($approved, [false, 0, '0'], true);
    }

    /**
     * What the model reads as the reason of a denial, or null when none was given.
     *
     * @internal
     */
    public function reasonForModel(): ?string
    {
        // One that an earlier version serialized does not have it.
        return (get_object_vars($this)['unclear'] ?? false) ? self::UNCLEAR : $this->reason;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'approval_id' => $this->approvalId,
            'approved' => $this->approved,
            'reason' => $this->reason,
        ];
    }
}
