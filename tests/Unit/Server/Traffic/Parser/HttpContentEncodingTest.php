<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Traffic\Parser;

use Buggregator\Trap\Server\Traffic\Parser;
use Buggregator\Trap\Support\StreamHelper;
use Buggregator\Trap\Test\Mock\StreamClientMock;
use Buggregator\Trap\Tests\Unit\FiberTrait;
use Psr\Http\Message\ServerRequestInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(Parser\Http::class)]
#[Covers(StreamHelper::class)]
final class HttpContentEncodingTest
{
    use FiberTrait;

    private const BODY = '{"message":"Hello, Trap!","items":[1,2,3,4,5,6,7,8,9,10]}';

    #[DataSet(['gzip', 'gzip'], 'gzip')]
    #[DataSet(['x-gzip', 'gzip'], 'x-gzip')]
    #[DataSet(['GZIP', 'gzip'], 'upper case')]
    #[DataSet(['  Gzip  ', 'gzip'], 'mixed case with spaces')]
    #[DataSet(['identity, gzip', 'gzip'], 'after identity')]
    #[DataSet(['deflate', 'zlib'], 'zlib-wrapped deflate')]
    #[DataSet(['deflate', 'raw'], 'raw deflate')]
    #[DataSet(['Deflate', 'zlib'], 'deflate in mixed case')]
    #[DataSet(['zlib', 'zlib'], 'zlib, as the OpenTelemetry Collector names deflate')]
    #[DataSet(['gzip, deflate', 'gzip+zlib'], 'two codings in the order applied')]
    #[Test]
    public function testBodyIsDecoded(string $header, string $encoder): void
    {
        $request = $this->parse(["Content-Encoding: {$header}"], self::encode(self::BODY, $encoder));

        Assert::same((string) $request->getBody(), self::BODY);
    }

    #[Test]
    public function testCodingsOverSeveralHeaderLinesAreDecodedInReverseOrder(): void
    {
        $request = $this->parse(
            ['Content-Encoding: gzip', 'Content-Encoding: deflate'],
            self::encode(self::BODY, 'gzip+zlib'),
        );

        Assert::same((string) $request->getBody(), self::BODY);
    }

    #[Test]
    public function testHeadersStayAsSent(): void
    {
        $encoded = self::encode(self::BODY, 'zlib');

        $request = $this->parse(['Content-Encoding: deflate'], $encoded);

        Assert::same($request->getHeaderLine('Content-Encoding'), 'deflate');
        Assert::same($request->getHeaderLine('Content-Length'), (string) \strlen($encoded));
    }

    #[Test]
    public function testDecodedFormIsParsed(): void
    {
        $request = $this->parse(
            ['Content-Encoding: gzip', 'Content-Type: application/x-www-form-urlencoded'],
            \gzencode('title=Hello'),
        );

        Assert::same($request->getParsedBody(), ['title' => 'Hello']);
    }

    #[Test]
    public function testDecodedMultipartFormIsParsed(): void
    {
        $body = "--XyZ\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nHello\r\n--XyZ--\r\n";

        $request = $this->parse(
            ['Content-Encoding: gzip', 'Content-Type: multipart/form-data; boundary=XyZ'],
            \gzencode($body),
        );

        Assert::same($request->getParsedBody(), ['title' => 'Hello']);
    }

    #[Test]
    public function testGzipMembersAreDecodedOneAfterAnother(): void
    {
        $request = $this->parse(['Content-Encoding: gzip'], \gzencode('first,') . \gzencode('second'));

        Assert::same((string) $request->getBody(), 'first,second');
    }

    /**
     * Members past one read chunk: the next one starts inside a chunk the previous one ended in.
     */
    #[Test]
    public function testGzipMembersLargerThanAChunkAreDecoded(): void
    {
        [$first, $second] = [\random_bytes(40 * 1024), \random_bytes(30 * 1024)];

        $request = $this->parse(['Content-Encoding: gzip'], \gzencode($first) . \gzencode($second));

        Assert::same((string) $request->getBody(), $first . $second);
    }

    #[DataSet(['gzip', 'plain text, no gzip'], 'gzip label on plain text')]
    #[DataSet(['deflate', 'plain text, no deflate'], 'deflate label on plain text')]
    #[DataSet(['gzip', "\x1f\x8b\x08\x00garbage"], 'gzip header with garbage')]
    #[DataSet(['gzip', 'gzip+trailing'], 'data after the gzip end')]
    #[DataSet(['deflate', 'zlib+trailing'], 'data after the deflate end')]
    #[DataSet(['deflate', 'gzip'], 'gzip labelled deflate')]
    #[DataSet(['gzip', 'zlib'], 'zlib labelled gzip')]
    #[DataSet(['gzip', 'gzip/2'], 'gzip cut in half')]
    #[DataSet(['deflate', 'zlib/2'], 'zlib cut in half')]
    #[DataSet(['deflate', 'raw/2'], 'raw deflate cut in half')]
    #[DataSet(['gzip', 'gzip-1'], 'gzip without the last byte of its trailer')]
    #[Test]
    public function testCorruptedOrTruncatedBodyIsInvalid(string $coding, string $body): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessageMatchingRegex(
            "/^The request body (is not valid|ends before the end of its|has data after the end of its) {$coding}/",
        );

        $this->parse(["Content-Encoding: {$coding}"], self::mangle($body));
    }

    #[Test]
    public function testCorruptedChunkedGzipTransferCodingIsInvalid(): never
    {
        $gzip = \substr(\gzencode(\str_repeat(self::BODY, 100)), 0, -8);

        Expect::exception(Parser\InvalidRequest::class)
            ->withMessage('The request body ends before the end of its gzip data.');

        $this->parseRaw(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: gzip, chunked\r\n\r\n"
            . \dechex(\strlen($gzip)) . "\r\n{$gzip}\r\n0\r\n\r\n",
        );
    }

    #[Test]
    public function testBrotliBodyOfManyBlocksIsDecoded(): void
    {
        self::requireFunction('brotli_compress', 'ext-brotli');
        $body = self::compressible();

        $request = $this->parse(['Content-Encoding: br'], brotli_compress($body));

        Assert::same((string) $request->getBody(), $body);
    }

    #[Test]
    public function testCorruptedBrotliBodyIsInvalid(): never
    {
        self::requireFunction('brotli_compress', 'ext-brotli');

        Expect::exception(Parser\InvalidRequest::class)->withMessage('The request body is not valid br data.');

        $this->parse(['Content-Encoding: br'], 'plain text, no br at all');
    }

    /**
     * ext-brotli doesn't tell a cut stream from a whole one: the decoded part is kept.
     */
    #[Test]
    public function testTruncatedBrotliBodyKeepsTheDecodedPart(): void
    {
        self::requireFunction('brotli_compress', 'ext-brotli');
        $body = self::compressible();
        $encoded = brotli_compress($body);

        $request = $this->parse(['Content-Encoding: br'], \substr($encoded, 0, \intdiv(\strlen($encoded), 2)));

        Assert::true(\str_starts_with($body, (string) $request->getBody()));
    }

    #[Test]
    public function testZstdBodyOfManyBlocksIsDecoded(): void
    {
        self::requireFunction('zstd_compress', 'ext-zstd');
        $body = self::compressible();

        $request = $this->parse(['Content-Encoding: zstd'], zstd_compress($body));

        Assert::same((string) $request->getBody(), $body);
    }

    #[Test]
    public function testZstdFramesAreDecodedOneAfterAnother(): void
    {
        self::requireFunction('zstd_compress', 'ext-zstd');
        [$first, $second] = [self::compressible(), \strrev(self::compressible())];

        $request = $this->parse(['Content-Encoding: zstd'], zstd_compress($first) . zstd_compress($second));

        Assert::same((string) $request->getBody(), $first . $second);
    }

    /**
     * The zstd CLI sets the checksum flag, which ext-zstd's `zstd_compress()` never does; the fixture has an RLE
     * block and a skippable frame too, see {@see ZstdFramesTest}.
     */
    #[Test]
    public function testZstdCliBodyWithChecksumIsDecoded(): void
    {
        self::requireFunction('zstd_compress', 'ext-zstd');

        $request = $this->parse(
            ['Content-Encoding: zstd'],
            (string) \file_get_contents(__DIR__ . '/../../../../Stub/zstd/cli-checksum.zst'),
        );

        Assert::same((string) $request->getBody(), self::zstdCliContent());
    }

    #[DataSet(['br', 'brotli'])]
    #[DataSet(['zstd', 'zstd'])]
    #[Test]
    public function testBodyDecodedPastTheLimitIsRejectedInEveryCoding(string $coding, string $extension): never
    {
        self::requireFunction("{$extension}_compress", "ext-{$extension}");
        $encoded = $coding === 'br' ? brotli_compress(self::compressible()) : zstd_compress(self::compressible());

        Expect::exception(Parser\BodyTooLarge::class)->withMessage('The request body decodes to more than 300000 bytes.');

        $this->parse(["Content-Encoding: {$coding}"], $encoded, maxSize: 300_000);
    }

    #[Test]
    public function testTruncatedZstdBodyIsInvalid(): never
    {
        self::requireFunction('zstd_compress', 'ext-zstd');
        $encoded = zstd_compress(self::compressible());

        Expect::exception(Parser\InvalidRequest::class)->withMessage('The request body ends inside a zstd frame.');

        $this->parse(['Content-Encoding: zstd'], \substr($encoded, 0, -1));
    }

    #[Test]
    public function testCorruptedZstdBodyIsInvalid(): never
    {
        self::requireFunction('zstd_compress', 'ext-zstd');

        Expect::exception(Parser\InvalidRequest::class)->withMessage('The request body is not valid zstd data.');

        $this->parse(['Content-Encoding: zstd'], 'plain text, no zstd at all');
    }

    #[DataSet(['compress', 'compressed'], 'unknown coding')]
    #[DataSet(['utf-8', self::BODY], 'junk coding on a plain body')]
    #[DataSet(['aes128gcm', "\x01\x02 encrypted"], 'web push')]
    #[Test]
    public function testUndecodableBodyStaysAsSent(string $coding, string $body): void
    {
        $request = $this->parse(["Content-Encoding: {$coding}"], $body);

        Assert::same((string) $request->getBody(), $body);
        Assert::same($request->getAttribute(Parser\Http::UNDECODED_CODING), $coding);
    }

    #[DataSet(['br', 'brotli_uncompress_init'])]
    #[DataSet(['zstd', 'zstd_uncompress_init'])]
    #[Test]
    public function testCodingOfAMissingExtensionStaysUndecoded(string $coding, string $function): void
    {
        \function_exists($function) and throw new SkipTest("The extension of `{$coding}` is loaded.");

        $request = $this->parse(["Content-Encoding: {$coding}"], 'compressed');

        Assert::same((string) $request->getBody(), 'compressed');
        Assert::same($request->getAttribute(Parser\Http::UNDECODED_CODING), $coding);
    }

    /**
     * A decodable coding around an undecodable one is left too: the body stays whole, as sent.
     */
    #[Test]
    public function testDecodableCodingAroundAnUndecodableOneStaysAsSent(): void
    {
        $body = \gzencode('compressed');

        $request = $this->parse(['Content-Encoding: compress, gzip'], $body);

        Assert::same((string) $request->getBody(), $body);
        Assert::same($request->getAttribute(Parser\Http::UNDECODED_CODING), 'compress');
    }

    #[Test]
    public function testUndecodableFormIsNotParsed(): void
    {
        $request = $this->parse(
            ['Content-Encoding: compress', 'Content-Type: application/x-www-form-urlencoded'],
            'title=Hello',
        );

        Assert::null($request->getParsedBody());
    }

    #[Test]
    public function testZlibCodingsAreDecodable(): void
    {
        Assert::array(StreamHelper::decodableCodings())->contains('gzip')->contains('x-gzip')->contains('deflate')->contains('zlib');
    }

    #[Test]
    public function testEmptyBodyIsNotDecoded(): void
    {
        $request = $this->parse(['Content-Encoding: gzip, compress'], '');

        Assert::same((string) $request->getBody(), '');
        Assert::null($request->getAttribute(Parser\Http::UNDECODED_CODING));
    }

    #[Test]
    public function testBodyDecodedPastTheLimitIsRejected(): never
    {
        Expect::exception(Parser\BodyTooLarge::class)->withMessage('The request body decodes to more than 64 bytes.');

        $this->parse(['Content-Encoding: deflate'], \gzcompress(\str_repeat('a', 65)), maxSize: 64);
    }

    #[Test]
    public function testBodyDecodedToExactlyTheLimitIsKept(): void
    {
        $request = $this->parse(['Content-Encoding: deflate'], \gzdeflate(\str_repeat('a', 64)), maxSize: 64);

        Assert::same((string) $request->getBody(), \str_repeat('a', 64));
    }

    private static function encode(string $body, string $encoder): string
    {
        foreach (\explode('+', $encoder) as $name) {
            $body = match ($name) {
                'gzip' => \gzencode($body),
                'zlib' => \gzcompress($body),
                'raw' => \gzdeflate($body),
            };
        }

        return $body;
    }

    /**
     * @param string $recipe A literal body; or an encoder of {@see self::encode()} with `/2` to cut the result
     *        in half, `-1` to drop its last byte, `+trailing` to append garbage.
     */
    private static function mangle(string $recipe): string
    {
        if (\preg_match('/^(gzip|zlib|raw)(\/2|-1|\+trailing)?$/', $recipe, $match) !== 1) {
            return $recipe;
        }

        $encoded = self::encode(\str_repeat(self::BODY, 100), $match[1]);
        return match ($match[2] ?? '') {
            '/2' => \substr($encoded, 0, \intdiv(\strlen($encoded), 2)),
            '-1' => \substr($encoded, 0, -1),
            '+trailing' => $encoded . 'trailing',
            default => $encoded,
        };
    }

    /**
     * About 1 MB that compresses to many blocks: repeated text broken by numbers.
     */
    private static function compressible(): string
    {
        $body = '';
        for ($i = 0; \strlen($body) < 1024 * 1024; ++$i) {
            $body .= self::BODY . $i;
        }

        return $body;
    }

    /**
     * The content of the zstd CLI fixture.
     */
    private static function zstdCliContent(): string
    {
        $body = '';
        for ($i = 0; $i < 12000; ++$i) {
            $body .= "line {$i}: Hello, Trap!\n";
        }
        $body .= \str_repeat('A', 300000);
        for ($i = 12000; $i < 20000; ++$i) {
            $body .= "line {$i}: Hello, Trap!\n";
        }

        return $body;
    }

    /**
     * The CI job with the compression extensions sets `TRAP_TEST_COMPRESSION=1`, so a test can't skip there.
     */
    private static function requireFunction(string $function, string $extension): void
    {
        if (\function_exists($function)) {
            return;
        }

        \getenv('TRAP_TEST_COMPRESSION') === '1' and Assert::fail("{$extension} is not loaded.");
        throw new SkipTest("{$extension} is not loaded.");
    }

    /**
     * @param list<string> $headers
     */
    private function parse(array $headers, string $body, int $maxSize = 0): ServerRequestInterface
    {
        return $this->parseRaw(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\n" . \implode("\r\n", $headers) . "\r\n"
            . 'Content-Length: ' . \strlen($body) . "\r\n\r\n" . $body,
            $maxSize,
        );
    }

    private function parseRaw(string $http, int $maxSize = 0): ServerRequestInterface
    {
        $stream = StreamClientMock::createFromGenerator((static function () use ($http) {
            yield $http;
        })());

        return $this->runInFiber(static fn() => (new Parser\Http($maxSize))->parseStream($stream));
    }
}
