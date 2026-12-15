<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Stub;

use Psr\Http\Message\StreamInterface;

/**
 * A stream that tells no size and, unless seekable, reads once, as a pipe. Counts the bytes read.
 */
final class OnceStream implements StreamInterface
{
    public int $bytesRead = 0;
    private int $position = 0;

    public function __construct(
        private readonly string $bytes,
        private readonly bool $seekable = false,
    ) {}

    public function close(): void {}

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= \strlen($this->bytes);
    }

    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        $this->seekable or throw new \RuntimeException('Not seekable.');
        $this->position = $offset;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Not writable.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $chunk = \substr($this->bytes, $this->position, $length);
        $this->position += \strlen($chunk);
        $this->bytesRead += \strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        return $this->read(\PHP_INT_MAX);
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }

    public function __toString(): string
    {
        return $this->getContents();
    }
}
