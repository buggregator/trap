<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Support\Stream;

use Buggregator\Trap\Support\Stream\DecodingFailed;
use Buggregator\Trap\Support\Stream\SizeLimitExceeded;
use Buggregator\Trap\Support\Stream\ZstdFrames;
use Nyholm\Psr7\Stream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ZstdFrames::class)]
final class ZstdFramesTest
{
    private const RAW = 0;
    private const RLE = 1;
    private const RESERVED = 3;
    private const CLI_FIXTURE = __DIR__ . '/../../../Stub/zstd/cli-checksum.zst';

    public function testFrameIsCutAtEachBlock(): void
    {
        $header = self::header();
        $first = self::block(self::RAW, 5, 'hello');
        $second = self::block(self::RLE, 1000, '!', last: true);

        $pieces = self::pieces($header . $first . $second);

        Assert::same($pieces, [[$header . $first, true], [$second, false]]);
    }

    public function testChecksumGoesWithTheLastBlock(): void
    {
        $header = self::header(checksum: true);
        $block = self::block(self::RAW, 2, 'hi', last: true);

        $pieces = self::pieces($header . $block . 'CRC!');

        Assert::same($pieces, [[$header . $block . 'CRC!', true]]);
    }

    public function testEachFrameStartsWithItsHeader(): void
    {
        $first = self::header() . self::block(self::RAW, 1, 'a', last: true);
        $second = self::header() . self::block(self::RAW, 1, 'b', last: true);

        Assert::same(self::pieces($first . $second), [[$first, true], [$second, true]]);
    }

    public function testFrameHeaderWithWindowDictionaryAndContentSizeIsKeptWhole(): void
    {
        // Window descriptor, a 4-byte dictionary ID and a 2-byte content size
        $header = \pack('V', 0xFD2FB528) . \chr(0x40 | 0x03) . "\x00" . 'DICT' . "\x05\x00";
        $block = self::block(self::RAW, 1, 'x', last: true);

        Assert::same(self::pieces($header . $block), [[$header . $block, true]]);
    }

    public function testSkippableFramesAreSkipped(): void
    {
        $frame = self::header() . self::block(self::RAW, 1, 'a', last: true);
        $skippable = \pack('V', 0x184D2A5F) . \pack('V', 3) . 'xyz';

        Assert::same(self::pieces($skippable . $frame . $skippable), [[$frame, true]]);
    }

    public function testDataEndingInsideABlockFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body ends inside a zstd frame.');

        self::pieces(self::header() . \substr(self::block(self::RAW, 5, 'hello', last: true), 0, -1));
    }

    public function testDataEndingBeforeTheLastBlockFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body ends inside a zstd frame.');

        self::pieces(self::header() . self::block(self::RAW, 5, 'hello'));
    }

    public function testDataEndingBeforeTheChecksumFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body ends inside a zstd frame.');

        self::pieces(self::header(checksum: true) . self::block(self::RAW, 1, 'a', last: true) . 'CR');
    }

    public function testDataEndingInsideTheMagicNumberFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body ends inside a zstd frame.');

        self::pieces(self::header() . self::block(self::RAW, 1, 'a', last: true) . "\x28\xB5");
    }

    public function testDataOfAnotherFormatFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body is not valid zstd data.');

        self::pieces('plain text, no zstd');
    }

    public function testReservedBlockTypeFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body is not valid zstd data.');

        self::pieces(self::header() . self::block(self::RESERVED, 1, 'a', last: true));
    }

    public function testBlockLargerThan128KbFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body is not valid zstd data.');

        self::pieces(self::header() . self::block(self::RLE, 128 * 1024 + 1, 'a', last: true));
    }

    /**
     * The zstd CLI 1.5.7 output (`zstd -q`, checksum on) for 788 890 bytes of text with a run of 300 000 `A`,
     * after a skippable frame.
     */
    public function testCliFrameIsCutAtEachBlockWithTheChecksumLast(): void
    {
        $data = (string) \file_get_contents(self::CLI_FIXTURE);

        $pieces = self::pieces($data);

        Assert::count($pieces, 8);
        Assert::same(\array_column($pieces, 1), [true, false, false, false, false, false, false, false]);
        Assert::same(\implode('', \array_column($pieces, 0)), \substr($data, 13), 'Only the skippable frame is left out.');
        Assert::same(\strlen($pieces[4][0]), 4, 'The run of `A` is an RLE block: a header and one byte.');
        Assert::same(\strlen($pieces[7][0]), 3 + 589 + 4, 'The last block comes with the checksum.');
    }

    public function testWindowLargerThanTheLimitFails(): never
    {
        // Window descriptor 0x58: 2^(10 + 11) = 2 MB, no content size
        $frame = \pack('V', 0xFD2FB528) . "\x00\x58" . self::block(self::RAW, 1, 'a', last: true);

        Expect::exception(SizeLimitExceeded::class)
            ->withMessage('The request body is a zstd frame with a window of 2097152 bytes, more than 1048576.');

        self::pieces($frame, maxSize: 1024 * 1024);
    }

    public function testContentSizePastTheLimitFails(): never
    {
        // Single segment with a 4-byte content size of 2 MB
        $frame = \pack('V', 0xFD2FB528) . \chr(0x20 | 0x80) . \pack('V', 2 << 20) . self::block(self::RAW, 1, 'a', true);

        Expect::exception(SizeLimitExceeded::class)->withMessage('The request body decodes to more than 1048576 bytes.');

        self::pieces($frame, maxSize: 1024 * 1024);
    }

    public function testEightByteContentSizePastThePhpIntegerFails(): never
    {
        $frame = \pack('V', 0xFD2FB528) . \chr(0x20 | 0xC0) . \str_repeat("\xFF", 8) . self::block(self::RAW, 1, 'a', true);

        Expect::exception(SizeLimitExceeded::class)
            ->withMessage('The request body decodes to more than 1099511627776 bytes.');

        self::pieces($frame, maxSize: 1 << 40);
    }

    public function testContentSizeSmallerThanTheWindowBoundsIt(): void
    {
        // A 2 MB window, but a 2-byte content size of 256 + 10 bytes
        $frame = \pack('V', 0xFD2FB528) . "\x40\x58\x0A\x00" . self::block(self::RAW, 1, 'a', last: true);

        Assert::count(self::pieces($frame, maxSize: 1024), 1);
    }

    /**
     * A single-segment frame header with a one-byte content size.
     */
    private static function header(bool $checksum = false): string
    {
        return \pack('V', 0xFD2FB528) . \chr(0x20 | ($checksum ? 0x04 : 0)) . "\x05";
    }

    private static function block(int $type, int $size, string $content, bool $last = false): string
    {
        return \substr(\pack('V', ($last ? 1 : 0) | $type << 1 | $size << 3), 0, 3) . $content;
    }

    /**
     * @return list<array{string, bool}>
     */
    private static function pieces(string $data, int $maxSize = \PHP_INT_MAX): array
    {
        return \iterator_to_array(ZstdFrames::pieces(Stream::create($data), $maxSize), false);
    }
}
