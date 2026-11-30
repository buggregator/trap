<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\FilesObserver;

/**
 * A place in a trace file and what tells the file read up to it: its first bytes, the bytes before the place, and
 * the identity of the file. A file written anew or truncated differs there. A process that samples the same idle
 * loop writes the same bytes over and over, so the bytes before the place alone may match a file written anew;
 * a file removed and written anew has another identity where the file system tells one.
 *
 * @internal
 */
final class TraceAnchor
{
    /** Bytes compared at the start and before the place */
    public const MARK_SIZE = 64;

    /**
     * @param int<0, max> $offset
     * @param string $head The first bytes of the file read, up to {@see self::MARK_SIZE}.
     * @param string $mark The bytes before the offset, up to {@see self::MARK_SIZE}.
     * @param string $identity The device and inode of the file; empty where the file system tells none.
     */
    private function __construct(
        public readonly int $offset,
        private readonly string $head,
        private readonly string $mark,
        private readonly string $identity,
    ) {}

    /**
     * @param resource $handle
     * @param int<0, max> $offset
     * @param int<0, max> $read Bytes of the file read, past the offset maybe: the first of them tell the file too.
     */
    public static function take($handle, int $offset, int $read = 0): self
    {
        $length = \min($offset, self::MARK_SIZE);

        return new self(
            $offset,
            self::bytes($handle, 0, \min(\max($offset, $read), self::MARK_SIZE)),
            self::bytes($handle, $offset - $length, $length),
            self::identity($handle),
        );
    }

    /**
     * Whether the file is the one the anchor was taken in, with the same bytes where they were.
     *
     * @param resource $handle
     * @param int<0, max> $size The bytes the file has at least: read past the anchor.
     * @param string|null $path The path of the file, to open it again when its identity differs: a file system
     *        that tells another one each time it is opened, as some network and virtual ones do, tells nothing.
     */
    public function continues($handle, int $size = 0, ?string $path = null): bool
    {
        $length = \min($this->offset, self::MARK_SIZE);
        $stat = \fstat($handle);
        if (($stat !== false && $stat['size'] < \max($this->offset, $size, \strlen($this->head)))
            // Shorter bytes than the offset takes: the file was shorter than that when the anchor was taken
            || \strlen($this->head) < $length || \strlen($this->mark) !== $length
            || self::bytes($handle, 0, \strlen($this->head)) !== $this->head
            || self::bytes($handle, $this->offset - $length, $length) !== $this->mark
        ) {
            return false;
        }

        $now = self::identity($handle);
        if ($this->identity === '' || $now === '' || $this->identity === $now) {
            return true;
        }

        $again = $path === null ? false : @\fopen($path, 'rb');
        if ($again === false) {
            return false;
        }
        try {
            return self::identity($again) !== $now;
        } finally {
            \fclose($again);
        }
    }

    /**
     * @param resource $handle
     */
    private static function identity($handle): string
    {
        $stat = \fstat($handle);

        return $stat === false || $stat['ino'] === 0 ? '' : "{$stat['dev']}:{$stat['ino']}";
    }

    /**
     * @param resource $handle
     */
    private static function bytes($handle, int $offset, int $length): string
    {
        return $length === 0 || \fseek($handle, $offset) !== 0 ? '' : (string) \fread($handle, $length);
    }
}
