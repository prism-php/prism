<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Streaming\StreamDeadline;
use RuntimeException;

/**
 * A response body sink that refuses to grow past a byte cap or past a stream
 * deadline.
 *
 * It is a PHP stream wrapper, so the HTTP client (and Laravel's HTTP fake)
 * can write to it as an ordinary resource. The first refused write writes
 * nothing and returns 0, which stops the transfer at once under curl (a short
 * write aborts it, on Guzzle 7 and 8) and under Guzzle's stream handler.
 * Every later write throws, whatever its size, so a writer that ignores a
 * short write still stops. An
 * exception on the first refusal would not do: inside Guzzle 7's curl write
 * callback it does not abort the transfer. The reason is kept for the caller
 * to read with refusal().
 *
 * @internal
 */
class BoundedSink
{
    public const PROTOCOL = 'prism-bounded-sink';

    public const REFUSED_SIZE = 'size';

    public const REFUSED_DEADLINE = 'deadline';

    public const REFUSED_DISCARDED = 'discarded';

    /** @var resource|null */
    public $context;

    /** @var array<string, array{max: int, deadline: ?StreamDeadline, refused: ?string, discard: bool, written: int}> */
    private static array $sinks = [];

    /** @var resource|null */
    private $buffer;

    private string $id = '';

    private int $max = 0;

    private ?StreamDeadline $deadline = null;

    private int $written = 0;

    private bool $refused = false;

    /**
     * Open a sink capped at $maxBytes and bounded by $deadline.
     *
     * @return array{0: resource, 1: string} the sink, and the id to read its refusal by
     */
    public static function open(int $maxBytes, ?StreamDeadline $deadline): array
    {
        if (! in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        $id = bin2hex(random_bytes(8));
        self::$sinks[$id] = ['max' => $maxBytes, 'deadline' => $deadline, 'refused' => null, 'discard' => false, 'written' => 0];

        $sink = fopen(self::PROTOCOL.'://'.$id, 'w+b');

        if ($sink === false) {
            unset(self::$sinks[$id]);

            throw new RuntimeException('Could not open a bounded response sink.');
        }

        return [$sink, $id];
    }

    /**
     * Take nothing more: the body is not wanted (a redirect being followed).
     * The next write is refused as REFUSED_DISCARDED, which stops the
     * transfer without counting as a size or deadline refusal.
     */
    public static function discard(string $id): void
    {
        if (isset(self::$sinks[$id])) {
            self::$sinks[$id]['discard'] = true;
        }
    }

    /** Bytes the sink has taken. */
    public static function written(string $id): int
    {
        return self::$sinks[$id]['written'] ?? 0;
    }

    /** Why the sink refused a write, if it did: REFUSED_SIZE, REFUSED_DEADLINE or REFUSED_DISCARDED. */
    public static function refusal(string $id): ?string
    {
        return self::$sinks[$id]['refused'] ?? null;
    }

    /** Forget the sink's bookkeeping; the sink itself stays readable. */
    public static function release(string $id): void
    {
        unset(self::$sinks[$id]);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $id = substr($path, strlen(self::PROTOCOL.'://'));

        if (! isset(self::$sinks[$id])) {
            return false;
        }

        $buffer = fopen('php://temp', 'w+b');

        if ($buffer === false) {
            return false;
        }

        $this->buffer = $buffer;
        $this->id = $id;
        $this->max = self::$sinks[$id]['max'];
        $this->deadline = self::$sinks[$id]['deadline'];

        return true;
    }

    public function stream_write(string $data): int
    {
        if (! is_resource($this->buffer)) {
            return 0;
        }

        // Every write after the first refusal is refused, even one that would
        // fit: the body is already incomplete.
        if ($this->refused) {
            throw new RuntimeException('The response sink already refused the body.');
        }

        if (self::$sinks[$this->id]['discard'] ?? false) {
            return $this->refuse(self::REFUSED_DISCARDED);
        }

        if ($this->deadline instanceof StreamDeadline && $this->deadline->elapsed() > $this->deadline->seconds) {
            return $this->refuse(self::REFUSED_DEADLINE);
        }

        if ($this->written + strlen($data) > $this->max) {
            return $this->refuse(self::REFUSED_SIZE);
        }

        $written = fwrite($this->buffer, $data);

        if ($written === false) {
            return 0;
        }

        $this->written += $written;

        if (isset(self::$sinks[$this->id])) {
            self::$sinks[$this->id]['written'] = $this->written;
        }

        return $written;
    }

    public function stream_read(int $count): string|false
    {
        return is_resource($this->buffer) ? fread($this->buffer, max(1, $count)) : false;
    }

    public function stream_eof(): bool
    {
        return ! is_resource($this->buffer) || feof($this->buffer);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return is_resource($this->buffer) && fseek($this->buffer, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return is_resource($this->buffer) ? (int) ftell($this->buffer) : 0;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return is_resource($this->buffer) ? fstat($this->buffer) : false;
    }

    public function stream_close(): void
    {
        if (is_resource($this->buffer)) {
            fclose($this->buffer);
        }

        $this->buffer = null;
    }

    protected function refuse(string $reason): int
    {
        if (isset(self::$sinks[$this->id]) && self::$sinks[$this->id]['refused'] === null) {
            self::$sinks[$this->id]['refused'] = $reason;
        }

        if ($this->refused) {
            throw new RuntimeException('The response sink refused the body ('.$reason.').');
        }

        $this->refused = true;

        return 0;
    }
}
