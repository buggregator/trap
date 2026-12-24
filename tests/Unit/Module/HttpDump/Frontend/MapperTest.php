<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\HttpDump\Frontend;

use Buggregator\Trap\Module\HttpDump\Frame as HttpFrame;
use Buggregator\Trap\Module\HttpDump\Frontend\Mapper;
use Buggregator\Trap\Module\HttpDump\Frontend\Payload;
use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Traffic\Parser\Http as HttpParser;
use Buggregator\Trap\Test\Mock\StreamClientMock;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Message\ServerRequestInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(Mapper::class)]
#[Covers(Payload::class)]
#[Test]
final class MapperTest
{
    public function testMapsRequestWithRawBody(): void
    {
        $request = (new ServerRequest('PUT', 'http://example.com/api/items?x=1', ['X-Foo' => 'bar'], 'raw payload'))
            ->withQueryParams(['x' => '1'])
            ->withCookieParams(['sid' => 'abc']);
        $time = new \DateTimeImmutable('2024-01-02 03:04:05.123456');

        $event = (new Mapper())->map(new HttpFrame($request, $time));

        Assert::same($event->type, 'http-dump');
        Assert::string($event->uuid)->notSame('');
        Assert::same($event->timestamp, (float) $time->format('U.u'));
        Assert::same($event->payload->jsonSerialize()['received_at'], '2024-01-02 03:04:05');
        Assert::same($event->payload->jsonSerialize()['host'], 'example.com');
        Assert::same($event->payload->jsonSerialize()['request']['method'], 'PUT');
        Assert::same($event->payload->jsonSerialize()['request']['uri'], 'api/items');
        Assert::same($event->payload->jsonSerialize()['request']['headers'], $request->getHeaders());
        Assert::same($event->payload->jsonSerialize()['request']['body'], 'raw payload');
        Assert::same($event->payload->jsonSerialize()['request']['body_size'], 11);
        Assert::false($event->payload->jsonSerialize()['request']['body_truncated']);
        Assert::same($event->payload->jsonSerialize()['request']['query'], ['x' => '1']);
        Assert::same($event->payload->jsonSerialize()['request']['post'], []);
        Assert::same($event->payload->jsonSerialize()['request']['cookies'], ['sid' => 'abc']);
        Assert::same($event->payload->jsonSerialize()['request']['files'], []);
        Assert::count($event->assets, 0);
    }

    public function testPathIsDecoded(): void
    {
        $request = new ServerRequest('GET', 'http://example.com/files/a%20b/100%25/caf%C3%A9/a%2Fb');

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->payload->jsonSerialize()['request']['uri'], 'files/a b/100%/café/a/b');
    }

    public function testFacetsAreHostWithoutPortAndTraceOfHeaders(): void
    {
        $request = new ServerRequest('GET', 'http://shop.test:8080/', [
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        ]);

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->facets, ['host' => ['shop.test'], 'trace' => ['4bf92f3577b34da6a3ce929d0e0e4736']]);
    }

    public function testLargeBodyIsCutToPreviewWithItsSize(): void
    {
        $size = Mapper::BODY_PREVIEW_SIZE + 10;
        $request = new ServerRequest('POST', '/upload', [], \str_repeat('a', Mapper::BODY_PREVIEW_SIZE) . '0123456789');

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->payload->jsonSerialize()['request']['body'], \str_repeat('a', Mapper::BODY_PREVIEW_SIZE));
        Assert::same($event->payload->jsonSerialize()['request']['body_size'], $size);
        Assert::true($event->payload->jsonSerialize()['request']['body_truncated']);
        // The frame keeps the whole body for the console and the other senders
        Assert::same($request->getBody()->getSize(), $size);
        Assert::same($request->getBody()->tell(), 0);
    }

    /**
     * A body in a coding Trap can't decode is dumped as sent, under the same cut as a plain one.
     */
    public function testUndecodableBodyIsCutAsSent(): void
    {
        $body = \str_repeat("\x01\x02", Mapper::BODY_PREVIEW_SIZE);
        $length = \strlen($body);
        $stream = StreamClientMock::createFromGenerator((static function () use ($body, $length): \Generator {
            yield "POST /push HTTP/1.1\r\nHost: localhost\r\nContent-Encoding: aes128gcm\r\n"
                . "Content-Length: {$length}\r\n\r\n{$body}";
        })());
        $fiber = new \Fiber(static fn(): ServerRequestInterface => (new HttpParser())->parseStream($stream));
        $fiber->start();
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }

        $event = (new Mapper())->map(new HttpFrame($fiber->getReturn()));

        Assert::same($event->payload->jsonSerialize()['request']['body'], \substr($body, 0, Mapper::BODY_PREVIEW_SIZE));
        Assert::same($event->payload->jsonSerialize()['request']['body_size'], $length);
        Assert::true($event->payload->jsonSerialize()['request']['body_truncated']);
        Assert::same($event->payload->jsonSerialize()['request']['headers']['Content-Encoding'], ['aes128gcm']);
    }

    public function testFeedGetsBodyCutForTheCard(): void
    {
        $body = \str_repeat('b', Payload::CARD_BODY_SIZE) . 'tail';
        $event = (new Mapper())->map(new HttpFrame(new ServerRequest('POST', '/upload', ['Host' => 'x'], $body)));
        \assert($event->payload instanceof Payload);

        $preview = $event->payload->preview();

        Assert::same($preview['request']['body'], \str_repeat('b', Payload::CARD_BODY_SIZE));
        Assert::same($preview['request']['body_size'], \strlen($body));
        Assert::true($preview['request']['body_truncated']);
        Assert::same($preview['request']['method'], 'POST');
        Assert::same($preview['host'], 'x');
        // The page of the event gets the body the event keeps
        Assert::same($event->payload->jsonSerialize()['request']['body'], $body);
        Assert::false($event->payload->jsonSerialize()['request']['body_truncated']);
    }

    public function testFeedGetsShortBodyWhole(): void
    {
        $event = (new Mapper())->map(new HttpFrame(new ServerRequest('POST', '/upload', [], 'short')));
        \assert($event->payload instanceof Payload);

        Assert::same($event->payload->preview(), $event->payload->jsonSerialize());
    }

    public function testBodyOfExactlyPreviewSizeIsWhole(): void
    {
        $request = new ServerRequest('POST', '/upload', [], \str_repeat('a', Mapper::BODY_PREVIEW_SIZE));

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same(\strlen($event->payload->jsonSerialize()['request']['body']), Mapper::BODY_PREVIEW_SIZE);
        Assert::false($event->payload->jsonSerialize()['request']['body_truncated']);
    }

    public function testParsedBodyReplacesRawBody(): void
    {
        $request = (new ServerRequest('POST', '/form', [], 'a=1&b=2'))
            ->withParsedBody(['a' => '1', 'b' => '2']);

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->payload->jsonSerialize()['request']['body'], '');
        Assert::same($event->payload->jsonSerialize()['request']['body_size'], 7);
        Assert::false($event->payload->jsonSerialize()['request']['body_truncated']);
        Assert::same($event->payload->jsonSerialize()['request']['post'], ['a' => '1', 'b' => '2']);
        Assert::false($event->payload->jsonSerialize()['request']['post_truncated']);
        Assert::same($event->payload->jsonSerialize()['request']['uri'], 'form');
    }

    public function testFormFieldsAreCutToPreviewSizeTogether(): void
    {
        $request = (new ServerRequest('POST', '/form'))->withParsedBody([
            'a' => 'short',
            'big' => \str_repeat("\x01", Mapper::BODY_PREVIEW_SIZE),
            'late' => 'dropped',
        ]);

        $event = (new Mapper())->map(new HttpFrame($request));

        $budget = Mapper::BODY_PREVIEW_SIZE - \strlen('a' . 'short' . 'big');
        Assert::same($event->payload->jsonSerialize()['request']['post'], [
            'a' => 'short',
            'big' => \str_repeat("\x01", $budget),
        ]);
        Assert::true($event->payload->jsonSerialize()['request']['post_truncated']);
        Assert::same($request->getParsedBody()['big'], \str_repeat("\x01", Mapper::BODY_PREVIEW_SIZE));
    }

    public function testNestedFormFieldsShareTheBudget(): void
    {
        $request = (new ServerRequest('POST', '/form'))->withParsedBody([
            'list' => [\str_repeat('x', Mapper::BODY_PREVIEW_SIZE), 'next'],
        ]);

        $event = (new Mapper())->map(new HttpFrame($request));

        $budget = Mapper::BODY_PREVIEW_SIZE - \strlen('list') - 1;
        Assert::same($event->payload->jsonSerialize()['request']['post'], ['list' => [\str_repeat('x', $budget)]]);
        Assert::true($event->payload->jsonSerialize()['request']['post_truncated']);
    }

    public function testFormFieldsWithinPreviewSizeAreWhole(): void
    {
        $fields = ['a' => \str_repeat('a', Mapper::BODY_PREVIEW_SIZE - 1)];
        $request = (new ServerRequest('POST', '/form'))->withParsedBody($fields);

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->payload->jsonSerialize()['request']['post'], $fields);
        Assert::false($event->payload->jsonSerialize()['request']['post_truncated']);
    }

    public function testFeedGetsFormFieldsCutForTheCard(): void
    {
        $fields = ['f' => \str_repeat("\x01", 5 * 1024 * 1024)];
        $request = (new ServerRequest('POST', '/form'))->withParsedBody($fields);
        $event = (new Mapper())->map(new HttpFrame($request));
        \assert($event->payload instanceof Payload);

        $preview = $event->payload->preview();

        Assert::same($preview['request']['post'], ['f' => \str_repeat("\x01", Payload::CARD_BODY_SIZE - 1)]);
        Assert::true($preview['request']['post_truncated']);
        Assert::same(\strlen($event->payload->jsonSerialize()['request']['post']['f']), Mapper::BODY_PREVIEW_SIZE - 1);
    }

    public function testFeedGetsShortFormFieldsWhole(): void
    {
        $request = (new ServerRequest('POST', '/form'))->withParsedBody(['a' => '1']);
        $event = (new Mapper())->map(new HttpFrame($request));
        \assert($event->payload instanceof Payload);

        Assert::same($event->payload->preview(), $event->payload->jsonSerialize());
    }

    public function testUploadedFilesBecomeAttachedAssets(): void
    {
        $a = new UploadedFile(Stream::create('aaa'), 3, \UPLOAD_ERR_OK, 'a.txt', 'text/plain');
        $b = new UploadedFile(Stream::create('bbbbb'), 5, \UPLOAD_ERR_OK, 'b.png', 'image/png');
        $request = (new ServerRequest('POST', '/upload'))
            ->withUploadedFiles(['single' => $a, 'many' => [['deep' => $b]]]);

        $event = (new Mapper())->map(new HttpFrame($request));

        $assets = \iterator_to_array($event->assets);
        Assert::count($assets, 2);
        foreach ($assets as $key => $asset) {
            Assert::instanceOf($asset, AttachedFile::class);
            Assert::same($key, $asset->uuid);
        }
        [$first, $second] = \array_values($assets);
        Assert::same($first->file, $a);
        Assert::same($second->file, $b);
        Assert::same($event->payload->jsonSerialize()['request']['files'], [
            [
                'uuid' => $first->uuid,
                'name' => 'a.txt',
                'uri' => "/api/http-dump/attachments/{$event->uuid}/{$first->uuid}",
                'size' => 3,
                'mime' => 'text/plain',
            ],
            [
                'uuid' => $second->uuid,
                'name' => 'b.png',
                'uri' => "/api/http-dump/attachments/{$event->uuid}/{$second->uuid}",
                'size' => 5,
                'mime' => 'image/png',
            ],
        ]);
        Assert::false($event->payload->jsonSerialize()['request']['files_truncated']);
    }

    public function testFormFieldsPastTheCountAreDropped(): void
    {
        $fields = \array_fill_keys(\array_map(static fn(int $i): string => "f{$i}", \range(1, Payload::MAX_FIELDS + 1)), '');
        $request = (new ServerRequest('POST', '/form'))->withParsedBody(['nested' => $fields]);

        $event = (new Mapper())->map(new HttpFrame($request));

        // The `nested` array is a field of its own
        Assert::count($event->payload->jsonSerialize()['request']['post']['nested'], Payload::MAX_FIELDS - 1);
        Assert::true($event->payload->jsonSerialize()['request']['post_truncated']);
    }

    public function testFormFieldsOfExactlyTheCountAreWhole(): void
    {
        $fields = \array_fill_keys(\array_map(static fn(int $i): string => "f{$i}", \range(1, Payload::MAX_FIELDS)), '');
        $request = (new ServerRequest('POST', '/form'))->withParsedBody($fields);

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->payload->jsonSerialize()['request']['post'], $fields);
        Assert::false($event->payload->jsonSerialize()['request']['post_truncated']);
    }

    public function testBodyIsCutAtTheStartOfASplitCharacter(): void
    {
        $body = \str_repeat('a', Mapper::BODY_PREVIEW_SIZE - 1) . "\u{0436}tail";

        $event = (new Mapper())->map(new HttpFrame(new ServerRequest('POST', '/upload', [], $body)));

        Assert::same($event->payload->jsonSerialize()['request']['body'], \str_repeat('a', Mapper::BODY_PREVIEW_SIZE - 1));
        Assert::same($event->payload->jsonSerialize()['request']['body_size'], \strlen($body));
        Assert::true($event->payload->jsonSerialize()['request']['body_truncated']);
    }

    #[DataSet(["\u{0436}\u{0436}", 3, "\u{0436}"], 'two-byte character split')]
    #[DataSet(["\u{20AC}x", 2, ''], 'three-byte character split')]
    #[DataSet(["a\u{1F600}", 4, 'a'], 'four-byte character split')]
    #[DataSet(["\u{0436}\u{0436}", 2, "\u{0436}"], 'cut between characters')]
    #[DataSet(["\x80\x80\x80\x80\x80\x80", 4, "\x80\x80\x80\x80"], 'continuation bytes only')]
    #[DataSet(["\xFF\xFF\xFF", 2, "\xFF\xFF"], 'bytes that are never UTF-8')]
    #[DataSet(["a\xFF\x80", 2, "a\xFF"], 'FF before a continuation byte')]
    #[DataSet(["a\xF8\x80\x80", 3, "a\xF8\x80"], 'F8 before continuation bytes')]
    #[DataSet(["a\xF5\x80\x80", 3, "a\xF5\x80"], 'F5 before continuation bytes')]
    #[DataSet(["a\xC0\x80", 2, "a\xC0"], 'C0 before a continuation byte')]
    #[DataSet(["a\xC1\x80", 2, "a\xC1"], 'C1 before a continuation byte')]
    #[DataSet(["a\xF4\x8F\xBF\xBF", 4, 'a'], 'F4 leads a four-byte character')]
    #[DataSet(['abc', 0, ''], 'nothing')]
    #[DataSet(['abc', 5, 'abc'], 'shorter than the length')]
    public function testTextIsCutWithoutSplittingACharacter(string $text, int $length, string $expected): void
    {
        Assert::same(Payload::cutText($text, $length), $expected);
    }

    public function testFileNameAndMediaTypeOfMultipartAreCut(): void
    {
        // Three bytes a character: the cut keeps whole characters
        $name = \str_repeat("\u{20AC}", Mapper::MAX_FILE_META_SIZE * 10);
        $mime = 'text/' . \str_repeat('x', Mapper::MAX_FILE_META_SIZE * 10);
        $request = $this->parseMultipart(
            "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"{$name}\"\r\nContent-Type: {$mime}\r\n\r\n"
            . "content\r\n--B--\r\n",
        );

        $event = (new Mapper())->map(new HttpFrame($request));

        $files = $event->payload->jsonSerialize()['request']['files'];
        Assert::count($files, 1);
        Assert::same($files[0]['name'], \str_repeat("\u{20AC}", \intdiv(Mapper::MAX_FILE_META_SIZE, 3)));
        Assert::same($files[0]['mime'], \substr($mime, 0, Mapper::MAX_FILE_META_SIZE));
        Assert::same($files[0]['size'], 7);
        Assert::true($event->payload->jsonSerialize()['request']['files_truncated']);
        \assert($event->payload instanceof Payload);
        Assert::same($event->payload->preview()['request']['files'], $files);
    }

    public function testFilesPastTheCountOfMultipartAreNeitherListedNorAssets(): void
    {
        $body = '';
        foreach (\range(1, Mapper::MAX_FILES + 2) as $i) {
            $body .= "--B\r\nContent-Disposition: form-data; name=\"f{$i}\"; filename=\"{$i}.txt\"\r\n"
                . "Content-Type: text/plain\r\n\r\nfile {$i}\r\n";
        }
        $request = $this->parseMultipart($body . "--B--\r\n");

        $event = (new Mapper())->map(new HttpFrame($request));

        $files = $event->payload->jsonSerialize()['request']['files'];
        Assert::count($files, Mapper::MAX_FILES);
        Assert::same($files[Mapper::MAX_FILES - 1]['name'], Mapper::MAX_FILES . '.txt');
        Assert::true($event->payload->jsonSerialize()['request']['files_truncated']);
        Assert::same(\array_keys(\iterator_to_array($event->assets)), \array_column($files, 'uuid'));
        // The frame keeps every file for the console and the other senders
        Assert::count($request->getUploadedFiles(), Mapper::MAX_FILES + 2);
    }

    public function testFilesOfMultipartWithinTheLimitsAreWhole(): void
    {
        $request = $this->parseMultipart(
            "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\n"
            . "abc\r\n--B--\r\n",
        );

        $event = (new Mapper())->map(new HttpFrame($request));

        Assert::same($event->payload->jsonSerialize()['request']['files'][0]['name'], 'a.txt');
        Assert::same($event->payload->jsonSerialize()['request']['files'][0]['mime'], 'text/plain');
        Assert::false($event->payload->jsonSerialize()['request']['files_truncated']);
    }

    private function parseMultipart(string $body): ServerRequestInterface
    {
        $length = \strlen($body);
        $stream = StreamClientMock::createFromGenerator((static function () use ($body, $length): \Generator {
            yield "POST /upload HTTP/1.1\r\nHost: localhost\r\nContent-Type: multipart/form-data; boundary=B\r\n"
                . "Content-Length: {$length}\r\n\r\n{$body}";
        })());

        // The parser waits for data in a fiber
        $fiber = new \Fiber(static fn(): ServerRequestInterface => (new HttpParser())->parseStream($stream));
        $fiber->start();
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }

        /** @var ServerRequestInterface */
        return $fiber->getReturn();
    }
}
