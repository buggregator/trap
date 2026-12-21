<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Internal\Silently;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;

/**
 * Buffered reads of an HTTP answer from a blocking stream, all of them within one deadline.
 *
 * @internal
 */
final class SocketReader
{
    private const READ_SIZE = 65536;

    private string $buffer = '';
    private bool $eof = false;

    /**
     * @param resource $stream
     * @param float $deadline Unix time, in seconds, by which the answer must be read.
     */
    public function __construct(
        private readonly mixed $stream,
        private readonly float $deadline,
        private readonly string $url,
    ) {}

    /**
     * A line without its line break; null at the end of the stream.
     *
     * @throws ConnectionFailed
     */
    public function line(): ?string
    {
        while (($end = \strpos($this->buffer, "\n")) === false) {
            if (!$this->fill()) {
                if ($this->buffer === '') {
                    return null;
                }
                $line = $this->buffer;
                $this->buffer = '';

                return \rtrim($line, "\r");
            }
        }

        $line = \substr($this->buffer, 0, $end);
        $this->buffer = \substr($this->buffer, $end + 1);

        return \rtrim($line, "\r");
    }

    /**
     * What is buffered or comes with the next read, at most `$max` bytes; null at the end of the stream.
     *
     * @param positive-int $max
     *
     * @throws ConnectionFailed
     */
    public function some(int $max = \PHP_INT_MAX): ?string
    {
        if ($this->buffer === '' && !$this->fill()) {
            return null;
        }

        $part = \substr($this->buffer, 0, $max);
        $this->buffer = \substr($this->buffer, \strlen($part));

        return $part;
    }

    /**
     * Exactly `$length` bytes.
     *
     * @throws ConnectionFailed When the stream ends before.
     */
    public function bytes(int $length): string
    {
        $bytes = '';
        while (\strlen($bytes) < $length) {
            $part = $this->some(\max(1, $length - \strlen($bytes)));
            $part ?? throw new ConnectionFailed("The connection to {$this->url} closed in the middle of the answer.");
            $bytes .= $part;
        }

        return $bytes;
    }

    private static function timedOut(string $url): ConnectionFailed
    {
        return new ConnectionFailed("No answer from {$url} within the timeout.", timedOut: true);
    }

    /**
     * @return bool False at the end of the stream.
     *
     * @throws ConnectionFailed When the deadline passes first.
     */
    private function fill(): bool
    {
        if ($this->eof) {
            return false;
        }

        $stream = $this->stream;
        while (true) {
            $left = (int) (($this->deadline - \microtime(true)) * 1_000_000.0);
            $left > 0 or throw self::timedOut($this->url);
            Silently::run(static fn(): bool => \stream_set_timeout($stream, \intdiv($left, 1_000_000), $left % 1_000_000));
            $data = Silently::run(static fn(): string|false => \fread($stream, self::READ_SIZE));
            if (\is_string($data) && $data !== '') {
                $this->buffer .= $data;
                return true;
            }

            /** @var array{timed_out: bool, eof: bool} $meta */
            $meta = \stream_get_meta_data($stream);
            $meta['timed_out'] and throw self::timedOut($this->url);
            if ($meta['eof'] || $data === false) {
                $this->eof = true;
                return false;
            }
        }
    }
}
