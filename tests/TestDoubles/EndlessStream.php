<?php

declare(strict_types=1);

namespace Tests\TestDoubles;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A response body that never ends on its own: an optional prefix, then one
 * unit (a ping, a delta, a comment line) repeated without end.
 *
 * Every newline it hands out advances a fake clock by $secondsPerLine, so a
 * test can drive the stream past a deadline without waiting for it. The
 * $safetyLines cap (and ten real seconds) is a guard for the TEST, not a behaviour under test: if
 * nothing stops the stream, it reports end of stream after that many lines,
 * so a missing deadline fails the test instead of hanging the suite.
 */
final class EndlessStream implements StreamInterface
{
    public float $now = 0.0;

    public int $linesServed = 0;

    public bool $closed = false;

    public bool $hitSafetyCap = false;

    private readonly int $startedAt;

    public function __construct(
        private readonly string $unit,
        private string $buffer = '',
        private readonly float $secondsPerLine = 1.0,
        private readonly int $safetyLines = 5000,
    ) {
        $this->startedAt = hrtime(true);
    }

    public function __toString(): string
    {
        throw new RuntimeException('An endless stream has no string form.');
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Read from a closed endless stream.');
        }

        if ($this->eof()) {
            return '';
        }

        while (strlen($this->buffer) < $length) {
            $this->buffer .= $this->unit;
        }

        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        $lines = substr_count($chunk, "\n");
        $this->linesServed += $lines;
        $this->now += $lines * $this->secondsPerLine;

        return $chunk;
    }

    public function eof(): bool
    {
        // Ten real seconds is the same guard for tests on the real clock.
        if ($this->linesServed >= $this->safetyLines || hrtime(true) - $this->startedAt > 10_000_000_000) {
            $this->hitSafetyCap = true;

            return true;
        }

        return false;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->closed = true;

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return 0;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('An endless stream is not seekable.');
    }

    public function rewind(): void
    {
        throw new RuntimeException('An endless stream is not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('An endless stream is not writable.');
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function getContents(): string
    {
        throw new RuntimeException('An endless stream has no end to read to.');
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
