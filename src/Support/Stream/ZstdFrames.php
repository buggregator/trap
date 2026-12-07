<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support\Stream;

use Psr\Http\Message\StreamInterface;

/**
 * Cuts zstd frames at their block boundaries, for ext-zstd to decode a piece at a time.
 *
 * `zstd_uncompress_add()` drops the rest of its input once a frame ends, and keeps output it flushes only on more
 * input, which never comes after the last piece. A piece of exactly one block, the frame header before the first
 * and the checksum after the last, decodes to at most one block, 128 KB, which its output buffer takes whole.
 * Skippable frames are skipped; the frames are checked to be complete, which the extension can't tell.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class ZstdFrames
{
    private const MAGIC = 0xFD2FB528;
    private const SKIPPABLE_MAGIC = 0x184D2A50;
    private const MAX_BLOCK_SIZE = 128 * 1024;
    private const SKIP_CHUNK_SIZE = 64 * 1024;

    /**
     * @param int $maxSize Limit of the decoded data in bytes, and of the window a frame may declare: libzstd
     *        allocates the window outside PHP's `memory_limit`, so a few bytes of header could take hundreds of MB.
     *
     * @return \Generator<int, array{string, bool}> A piece and whether it starts a frame.
     *
     * @throws DecodingFailed When the data is no zstd frames or ends inside one.
     * @throws SizeLimitExceeded When a frame declares more content or a larger window than the limit.
     */
    public static function pieces(StreamInterface $from, int $maxSize = \PHP_INT_MAX): \Generator
    {
        while (($magic = $from->read(4)) !== '') {
            $number = self::uint32($magic . self::read($from, 4 - \strlen($magic)));
            if (($number & 0xFFFFFFF0) === self::SKIPPABLE_MAGIC) {
                for ($left = self::uint32(self::read($from, 4)); $left > 0; $left -= self::SKIP_CHUNK_SIZE) {
                    self::read($from, \min($left, self::SKIP_CHUNK_SIZE));
                }
                continue;
            }

            $number === self::MAGIC or throw new DecodingFailed('The request body is not valid zstd data.');
            $descriptor = \ord(self::read($from, 1));
            ($descriptor & 0x08) === 0 or throw new DecodingFailed('The request body is not valid zstd data.');
            $singleSegment = ($descriptor & 0x20) !== 0;
            $windowDescriptor = $singleSegment ? '' : self::read($from, 1);
            $dictionaryId = self::read($from, [0, 1, 2, 4][$descriptor & 0x03]);
            $contentSize = self::read($from, [$singleSegment ? 1 : 0, 2, 4, 8][$descriptor >> 6]);
            $declared = $contentSize === '' ? null : self::contentSize($contentSize);
            $declared === null || $declared <= $maxSize or throw new SizeLimitExceeded(
                "The request body decodes to more than {$maxSize} bytes.",
            );
            // libzstd takes no more buffer than the content needs
            $window = $windowDescriptor === '' ? (int) $declared : self::window($windowDescriptor);
            $declared === null or $window = \min($window, $declared);
            $window <= $maxSize or throw new SizeLimitExceeded(
                "The request body is a zstd frame with a window of {$window} bytes, more than {$maxSize}.",
            );
            $piece = \pack('V', $number) . \chr($descriptor) . $windowDescriptor . $dictionaryId . $contentSize;
            $checksum = ($descriptor & 0x04) !== 0;

            $first = true;
            do {
                $blockHeader = self::read($from, 3);
                $value = self::uint32($blockHeader . "\0");
                $last = ($value & 1) === 1;
                $type = ($value >> 1) & 3;
                $size = $value >> 3;
                $type !== 3 && $size <= self::MAX_BLOCK_SIZE
                    or throw new DecodingFailed('The request body is not valid zstd data.');

                // An RLE block holds one byte repeated `$size` times
                $piece .= $blockHeader . self::read($from, $type === 1 ? 1 : $size);
                $last && $checksum and $piece .= self::read($from, 4);

                yield [$piece, $first];
                $piece = '';
                $first = false;
            } while (!$last);
        }
    }

    /**
     * @throws DecodingFailed When the data ends first.
     */
    private static function read(StreamInterface $from, int $length): string
    {
        $data = '';
        while (\strlen($data) < $length && ($chunk = $from->read($length - \strlen($data))) !== '') {
            $data .= $chunk;
        }

        \strlen($data) === $length or throw new DecodingFailed('The request body ends inside a zstd frame.');
        return $data;
    }

    /**
     * @param non-empty-string $field 1, 2, 4 or 8 bytes, little-endian; the 2-byte form counts from 256.
     */
    private static function contentSize(string $field): int
    {
        return match (\strlen($field)) {
            1 => \ord($field),
            2 => self::uint32($field . "\0\0") + 256,
            4 => self::uint32($field),
            default => self::uint64($field),
        };
    }

    private static function window(string $descriptor): int
    {
        $base = 1 << (10 + (\ord($descriptor) >> 3));
        return $base + ($base >> 3) * (\ord($descriptor) & 0x07);
    }

    /**
     * @return int The value, or `PHP_INT_MAX` for one past the signed PHP integer: past any limit too.
     */
    private static function uint64(string $bytes): int
    {
        $high = self::uint32(\substr($bytes, 4));
        return $high >= 0x80000000 ? \PHP_INT_MAX : $high << 32 | self::uint32(\substr($bytes, 0, 4));
    }

    private static function uint32(string $bytes): int
    {
        /** @var array{1: int} $value */
        $value = \unpack('V', $bytes);
        return $value[1];
    }
}
