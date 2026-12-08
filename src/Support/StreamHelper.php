<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support;

use Buggregator\Trap\Support\Stream\ConcurrentReadStream;
use Buggregator\Trap\Support\Stream\DecodingFailed;
use Buggregator\Trap\Support\Stream\SizeLimitExceeded;
use Buggregator\Trap\Support\Stream\ZstdFrames;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class StreamHelper
{
    private const CHUNK_SIZE = 1 * 1024 * 1024; // 1 Mb
    private const WRITE_STREAM_CHUNK_SIZE = 8 * 1024 * 1024; // 8 Mb
    private const MAX_FILE_MEMORY_SIZE = 4 * 1024 * 1024; // 4MB

    /** Deflate expands at most ~1032:1, so one chunk inflates to under 17 MB in memory */
    private const INFLATE_CHUNK_SIZE = 16 * 1024; // 16 KB

    /**
     * A brotli meta-block of up to 16 MB takes about 13 bytes, so one chunk decompresses to tens of MB at most.
     * The extension returns all the output of a chunk at once: only a small chunk bounds it. The price is time:
     * each call allocates a 512 KB buffer, about 65 thousand calls per compressed MB.
     */
    private const BROTLI_CHUNK_SIZE = 16;

    /** Input bytes decoded between two suspensions of the fiber */
    private const DECODE_SLICE = 16 * 1024;

    /** Content codings the server decodes, each with its extension loaded */
    private const CONTENT_CODINGS = ['gzip', 'x-gzip', 'deflate', 'zlib', 'br', 'zstd'];

    /**
     * @param non-empty-string $substr
     *
     * @return int<0, max>|false Relative position from current caret position
     */
    public static function strpos(StreamInterface $stream, string $substr): int|false
    {
        $caret = $stream->tell();
        $ssLen = \strlen($substr);
        \assert($ssLen > 0);
        \assert($stream->isSeekable());

        $delta = 0;
        $result = false;
        $prefix = '';
        while (!$stream->eof()) {
            $read = $prefix . $stream->read(self::CHUNK_SIZE + $ssLen);

            $readLen = \strlen($read);
            if ($readLen < $ssLen) {
                break;
            }

            if (false !== ($pos = \strpos($read, $substr))) {
                $result = $delta + $pos;
                break;
            }

            $prefix = \substr($read, - $ssLen);
            $delta += \strlen($read) - $ssLen;

            unset($read);
            Activity::report();
            \Fiber::suspend();
        }

        $stream->seek($caret, \SEEK_SET);

        \assert($result >= 0);
        return $result;
    }

    /**
     *
     * Write bytes from $from (current position) to $to (current position) until $boundary by chunks
     *
     * @param non-empty-string $boundary
     *
     * @return int<0, max> Bytes written
     */
    public static function writeStreamUntil(StreamInterface $from, StreamInterface $to, string $boundary): int
    {
        $result = 0;
        while (!$from->eof()) {
            $read = $from->read(self::WRITE_STREAM_CHUNK_SIZE);
            if (false !== ($pos = \strpos($read, $boundary))) {
                $from->seek($pos - \strlen($read), \SEEK_CUR);
                $read = \substr($read, 0, $pos);

                $result += \strlen($read);
                $to->write($read);
                unset($read);
                Activity::report();
                \Fiber::suspend();
                break;
            }

            $result += \strlen($read);
            $to->write($read);

            unset($read);
            Activity::report();
            \Fiber::suspend();
        }

        return $result;
    }

    /**
     * Copies the data from $from (current position) up to $boundary into a new file stream through write filters.
     *
     * A filter holds back data the next write may complete, as a split escape; a stream gets no more writes
     * after the copy, so the filters are removed, which runs them with the closing flag and writes the rest out.
     *
     * @param non-empty-string $boundary
     * @param list<non-empty-string> $writeFilters Filter names, applied in order.
     */
    public static function copyUntilThroughFilters(
        StreamInterface $from,
        string $boundary,
        array $writeFilters,
    ): StreamInterface {
        $handle = \fopen('php://temp/maxmemory:' . self::MAX_FILE_MEMORY_SIZE, 'w+b')
            ?: throw new \RuntimeException('Unable to create a temporary stream.');
        $filters = [];
        foreach ($writeFilters as $name) {
            $filters[] = \stream_filter_append($handle, $name, \STREAM_FILTER_WRITE)
                ?: throw new \RuntimeException("Unable to append the stream filter `$name`.");
        }

        $to = Stream::create($handle);
        self::writeStreamUntil($from, $to, $boundary);
        // In order: a removed filter writes its rest through the filters after it
        foreach ($filters as $filter) {
            \stream_filter_remove($filter);
        }

        return $to;
    }

    /**
     * Write $bytes from $from (current position) to $to (current position) by chunks
     *
     * @param positive-int $bytes
     */
    public static function writeStream(StreamInterface $from, StreamInterface $to, int $bytes): void
    {
        $written = 0;
        while (!$from->eof() && $written < $bytes) {
            $diff = $bytes - $written;
            $toRead = $diff > self::WRITE_STREAM_CHUNK_SIZE && ((float) self::WRITE_STREAM_CHUNK_SIZE * 1.2 > $diff)
                ? $diff
                : \min($diff, self::WRITE_STREAM_CHUNK_SIZE);
            $read = $from->read($toRead);
            $to->write($read);
            $written += \strlen($read);

            unset($read);
            Activity::report();
            \Fiber::suspend();
        }
    }

    /**
     * @return bool Whether {@see self::decodeBody()} decodes the content coding here: its extension is loaded.
     */
    public static function canDecode(string $coding): bool
    {
        return match ($coding) {
            'gzip', 'x-gzip', 'deflate', 'zlib' => \function_exists('inflate_init'),
            'br' => \function_exists('brotli_uncompress_init'),
            'zstd' => \function_exists('zstd_uncompress_init'),
            default => false,
        };
    }

    /**
     * @return list<non-empty-lowercase-string> The content codings {@see self::decodeBody()} decodes here.
     */
    public static function decodableCodings(): array
    {
        return \array_values(\array_filter(self::CONTENT_CODINGS, self::canDecode(...)));
    }

    /**
     * Replace a request body in a content coding with the decoded one, streamed to a file stream.
     *
     * gzip may hold several members, decoded one after another. A `br` body cut short, or with data after its
     * end, can't be told from a whole one: ext-brotli reports neither, and the decoded part is kept.
     *
     * @param string $coding `gzip`, `x-gzip`, `deflate` or `zlib` (zlib-wrapped or raw), `br` or `zstd`, in lower case.
     * @param int<0, max> $maxSize Limit of the decoded body size in bytes.
     *
     * @throws SizeLimitExceeded When the body decodes past the limit; nothing past it is written.
     * @throws DecodingFailed When the body is corrupted, cut short, or not in the coding.
     * @throws \RuntimeException When the coding cannot be decoded here, see {@see self::canDecode()}.
     */
    public static function decodeBody(
        ServerRequestInterface $request,
        string $coding,
        int $maxSize = \PHP_INT_MAX,
    ): ServerRequestInterface {
        self::canDecode($coding) or throw new \RuntimeException(
            "The request body is in the content coding `{$coding}`, which the server cannot decode.",
        );
        $from = $request->getBody();
        $from->rewind();

        $stream = self::createFileStream();
        $size = $unsuspended = 0;
        try {
            $decoded = match ($coding) {
                'br' => self::unbrotli($from),
                'zstd' => self::unzstd($from, $maxSize),
                default => self::inflate($from, $coding),
            };
            foreach ($decoded as $read => $data) {
                $size += \strlen($data);
                $size > $maxSize and throw new SizeLimitExceeded(
                    "The request body decodes to more than {$maxSize} bytes.",
                );

                $data === '' or $stream->write($data);
                unset($data);
                if (($unsuspended += $read) >= self::DECODE_SLICE) {
                    $unsuspended = 0;
                    Activity::report();
                    \Fiber::suspend();
                }
            }
        } catch (\Throwable $e) {
            $stream->close();
            throw $e;
        }

        return $request->withBody($stream);
    }

    /**
     * @param array<non-empty-string|int, mixed> $readFilters filter name => filter options
     * @param array<non-empty-string|int, mixed> $writeFilters filter name => filter options
     * @param int<0, max> $maxMemory Bytes kept in memory; the rest goes to a temporary file.
     */
    public static function createFileStream(
        array $readFilters = [],
        array $writeFilters = [],
        int $maxMemory = self::MAX_FILE_MEMORY_SIZE,
    ): StreamInterface {
        $stream = \fopen('php://temp/maxmemory:' . $maxMemory, 'w+b')
            ?: throw new \RuntimeException('Unable to create a temporary stream.');

        /** @var mixed $options */
        foreach ($readFilters as $filter => $options) {
            \is_string($filter)
                ? \stream_filter_append($stream, $filter, \STREAM_FILTER_READ, $options)
                : \stream_filter_append($stream, (string) $options, \STREAM_FILTER_READ);
        }

        /** @var mixed $options */
        foreach ($writeFilters as $filter => $options) {
            \is_string($filter)
                ? \stream_filter_append($stream, $filter, \STREAM_FILTER_WRITE, $options)
                : \stream_filter_append($stream, (string) $options, \STREAM_FILTER_WRITE);
        }

        return Stream::create($stream);
    }

    /**
     * Wrap a {@see StreamInterface} to read it concurrently.
     * The new stream keeps its own read position and seeks the origin stream before each read.
     *
     * @throws \InvalidArgumentException If the stream is not seekable.
     */
    public static function concurrentReadStream(StreamInterface $stream): StreamInterface
    {
        return new ConcurrentReadStream($stream);
    }

    /**
     * @return \Generator<int<0, max>, string> Decoded data by the count of input bytes read for it.
     *
     * @throws DecodingFailed
     */
    private static function inflate(StreamInterface $from, string $coding): \Generator
    {
        $encoding = match ($coding) {
            // RFC 9110 defines `deflate` as zlib-wrapped, but some clients send raw deflate data
            // `zlib` is the name the OpenTelemetry Collector sends for the same data
            'deflate', 'zlib' => self::startsWithZlibHeader($from) ? \ZLIB_ENCODING_DEFLATE : \ZLIB_ENCODING_RAW,
            default => \ZLIB_ENCODING_GZIP,
        };
        $context = self::inflateInit($encoding);
        // Bytes given to the current context: the rest of a chunk after a gzip member is the next member
        $given = 0;

        while (($chunk = $from->read(self::INFLATE_CHUNK_SIZE)) !== '') {
            $read = \strlen($chunk);
            while ($chunk !== '') {
                if (\inflate_get_status($context) === \ZLIB_STREAM_END) {
                    $encoding === \ZLIB_ENCODING_GZIP or throw new DecodingFailed(
                        "The request body has data after the end of its {$coding} stream.",
                    );
                    $context = self::inflateInit($encoding);
                    $given = 0;
                }

                $data = @\inflate_add($context, $chunk, \ZLIB_SYNC_FLUSH);
                $data === false and throw new DecodingFailed("The request body is not valid {$coding} data.");
                $given += \strlen($chunk);
                yield $read => $data;
                $read = 0;

                $unused = \inflate_get_status($context) === \ZLIB_STREAM_END
                    ? $given - \inflate_get_read_len($context)
                    : 0;
                $chunk = $unused > 0 ? \substr($chunk, -$unused) : '';
            }
        }

        \inflate_get_status($context) === \ZLIB_STREAM_END
            or throw new DecodingFailed("The request body ends before the end of its {$coding} data.");
    }

    /**
     * @return \Generator<int<0, max>, string> Decoded data by the count of input bytes read for it.
     *
     * @throws DecodingFailed
     */
    private static function unbrotli(StreamInterface $from): \Generator
    {
        $context = brotli_uncompress_init() ?: throw new \RuntimeException('Unable to initialize brotli.');
        while (($chunk = $from->read(self::BROTLI_CHUNK_SIZE)) !== '') {
            $data = @brotli_uncompress_add($context, $chunk);
            $data === false and throw new DecodingFailed('The request body is not valid br data.');
            yield \strlen($chunk) => $data;
        }
    }

    /**
     * @return \Generator<int<0, max>, string> Decoded data by the count of input bytes read for it.
     *
     * @throws DecodingFailed
     */
    private static function unzstd(StreamInterface $from, int $maxSize): \Generator
    {
        $context = null;
        foreach (ZstdFrames::pieces($from, $maxSize) as [$piece, $startsFrame]) {
            if ($startsFrame || $context === null) {
                $context = zstd_uncompress_init() ?: throw new \RuntimeException('Unable to initialize zstd.');
            }
            $data = @zstd_uncompress_add($context, $piece);
            $data === false and throw new DecodingFailed('The request body is not valid zstd data.');
            yield \strlen($piece) => $data;
        }
    }

    /**
     * @throws \RuntimeException
     */
    private static function inflateInit(int $encoding): \InflateContext
    {
        return \inflate_init($encoding) ?: throw new \RuntimeException('Unable to initialize inflating.');
    }

    /**
     * The RFC 1950 header: compression method 8 in the low bits of the first byte, both bytes a multiple of 31.
     */
    private static function startsWithZlibHeader(StreamInterface $stream): bool
    {
        $header = $stream->read(2);
        $stream->rewind();

        return \strlen($header) === 2
            && (\ord($header[0]) & 0x0F) === 8
            && ((\ord($header[0]) << 8) | \ord($header[1])) % 31 === 0;
    }
}
