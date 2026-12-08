<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Traffic\Parser;

use Buggregator\Trap\Server\Traffic\Parser;
use Buggregator\Trap\Test\Mock\StreamClientMock;
use Buggregator\Trap\Tests\Unit\FiberTrait;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

final class HttpParserTest
{
    use FiberTrait;

    #[Test]
    public function testSimpleGet(): void
    {
        $body = \str_split(
            <<<HTTP
                GET /foo/bar?get=jet&foo=%20bar+ugar HTTP/1.1\r
                Host: 127.0.0.1:9912\r
                User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:109.0) Gecko/20100101 Firefox/113.0\r
                Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\r
                Accept-Language: ru-RU,ru;q=0.8,en-US;q=0.5,en;q=0.3\r
                Accept-Encoding: gzip, deflate, br\r
                DNT: 1\r
                Connection: keep-alive\r
                Cookie: koa.sess=Ijo4NjQwMDAwMH0=; koa.sess.sig=liV7oStLo; csrf-token=Gmch9; csrf-token.sig=X0fR\r
                Upgrade-Insecure-Requests: 1\r
                Sec-Fetch-Dest: document\r
                Sec-Fetch-Mode: navigate\r
                Sec-Fetch-Site: none\r
                Sec-Fetch-User: ?1\r\n\r\n
                HTTP,
            50,
        );

        $request = $this->parseStream($body);

        Assert::same($request->getMethod(), 'GET');
        Assert::same($request->getUri()->getPath(), '/foo/bar');
        Assert::same($request->getProtocolVersion(), '1.1');
        Assert::same($request->getHeader('host'), ['127.0.0.1:9912']);
        Assert::same($request->getHeader('accept-language'), ['ru-RU,ru;q=0.8,en-US;q=0.5,en;q=0.3']);
        Assert::same($request->getCookieParams(), [
            'koa.sess' => 'Ijo4NjQwMDAwMH0=',
            'koa.sess.sig' => 'liV7oStLo',
            'csrf-token' => 'Gmch9',
            'csrf-token.sig' => 'X0fR',
        ]);
    }

    #[Test]
    public function testPathStartingWithSlashesIsNotAuthority(): void
    {
        $request = $this->parseStream(["GET //mcp//x?a=b HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n\r\n"]);

        Assert::same($request->getUri()->getPath(), '/mcp//x');
        Assert::same($request->getUri()->getQuery(), 'a=b');
        Assert::same($request->getUri()->getHost(), '');
    }

    #[Test]
    #[DataSet(['/api/user:42', '/api/user:42', ''])]
    #[DataSet(['/api/user:42/x', '/api/user:42/x', ''])]
    #[DataSet(['/logs/12:30', '/logs/12:30', ''])]
    #[DataSet(['/a:0', '/a:0', ''])]
    #[DataSet(['/media/v1:9000', '/media/v1:9000', ''])]
    #[DataSet(['/:80', '/:80', ''])]
    #[DataSet(['/p:1/q?a=b:2', '/p:1/q', 'a=b:2'])]
    public function testOriginFormTargetWithColonIsPath(string $target, string $path, string $query): void
    {
        $request = $this->parseStream(["GET {$target} HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n\r\n"]);

        Assert::same($request->getUri()->getPath(), $path);
        Assert::same($request->getUri()->getQuery(), $query);
        Assert::same($request->getUri()->getHost(), '');
        Assert::null($request->getUri()->getPort());
    }

    /**
     * Routing of the modules and the HTTP dump read these parts of the URI.
     */
    #[Test]
    #[DataSet(['/', '/', '/', ''])]
    #[DataSet(['/api/1/store/', '/api/1/store/', '/api/1/store/', ''])]
    #[DataSet(['/v1/traces', '/v1/traces', '/v1/traces', ''])]
    #[DataSet(['/api/profiler/store', '/api/profiler/store', '/api/profiler/store', ''])]
    #[DataSet(['/x?a=1&b=%20', '/x?a=1&b=%20', '/x', 'a=1&b=%20'])]
    #[DataSet(['/a+b', '/a+b', '/a+b', ''])]
    #[DataSet(['/%7Euser', '/%7Euser', '/%7Euser', ''])]
    #[DataSet(['/path;param', '/path;param', '/path;param', ''])]
    #[DataSet(['/a|c?q=[1]', '/a%7Cc?q=%5B1%5D', '/a%7Cc', 'q=%5B1%5D'])]
    #[DataSet(['/a?b#c', '/a?b#c', '/a', 'b'])]
    public function testOriginFormTargetUri(string $target, string $uri, string $path, string $query): void
    {
        $request = $this->parseStream(["GET {$target} HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n\r\n"]);

        Assert::same((string) $request->getUri(), $uri);
        Assert::same($request->getUri()->getPath(), $path);
        Assert::same($request->getUri()->getQuery(), $query);
    }

    #[Test]
    public function testIpv6AbsoluteFormTarget(): void
    {
        $request = $this->parseStream(["GET http://[::1]:9912/x?a=b HTTP/1.1\r\nHost: [::1]:9912\r\n\r\n"]);

        Assert::same($request->getUri()->getHost(), '[::1]');
        Assert::same($request->getUri()->getPort(), 9912);
        Assert::same($request->getUri()->getPath(), '/x');
    }

    #[Test]
    #[DataSet(["Bad Header: v\r\n"], 'space in name')]
    #[DataSet(["X-Key: a\x01b\r\n"], 'control character in value')]
    public function testInvalidHeaderIsNotQuotedInException(string $header): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid header.');

        $this->parseStream(["GET / HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n{$header}\r\n"]);
    }

    #[Test]
    public function testAbsoluteFormTargetKeepsAuthority(): void
    {
        $request = $this->parseStream(["GET http://u:p@example.test:81/x?a=b HTTP/1.1\r\nHost: example.test\r\n\r\n"]);

        Assert::same($request->getUri()->getHost(), 'example.test');
        Assert::same($request->getUri()->getUserInfo(), 'u:p');
        Assert::same($request->getUri()->getPath(), '/x');
        Assert::same($request->getUri()->getQuery(), 'a=b');
    }

    #[Test]
    public function testAsteriskFormTarget(): void
    {
        $request = $this->parseStream(["OPTIONS * HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n\r\n"]);

        Assert::same($request->getMethod(), 'OPTIONS');
        Assert::same($request->getRequestTarget(), '*');
    }

    #[Test]
    public function testUnparsableTargetIsNotQuotedInException(): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid request target.');

        $this->parseStream(["GET http:///s3cr3t HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n\r\n"]);
    }

    /*\
     * Parer doesn't fail on wrong cookies
     */
    #[Test]
    public function testWrongCookie(): void
    {
        $body = \str_split(
            <<<HTTP
                GET /foo/bar?get=jet&foo=%20bar+ugar HTTP/1.1\r
                Host: 127.0.0.1:9912\r
                User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:109.0) Gecko/20100101 Firefox/113.0\r
                Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\r
                Accept-Language: ru-RU,ru;q=0.8,en-US;q=0.5,en;q=0.3\r
                Accept-Encoding: gzip, deflate, br\r
                Connection: keep-alive\r
                Cookie: koa.sess; csrf-token.sig=X0fR\r
                Upgrade-Insecure-Requests: 1\r
                Sec-Fetch-User: ?1\r\n\r\n
                HTTP,
            50,
        );

        $request = $this->parseStream($body);

        Assert::same($request->getMethod(), 'GET');
        Assert::same($request->getUri()->getPath(), '/foo/bar');
        Assert::same($request->getProtocolVersion(), '1.1');
        Assert::same($request->getHeader('host'), ['127.0.0.1:9912']);
        Assert::same($request->getHeader('accept-language'), ['ru-RU,ru;q=0.8,en-US;q=0.5,en;q=0.3']);
        Assert::same($request->getCookieParams(), [
            'csrf-token.sig' => 'X0fR',
        ]);
    }

    #[Test]
    public function testPostUrlEncoded(): void
    {
        $body = \str_split(
            <<<HTTP
                POST /foo/bar?get=jet&foo=%20bar+ugar HTTP/1.1\r
                Host: foo.bar.com\r
                User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:109.0) Gecko/20100101 Firefox/113.0\r
                Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\r
                Accept-Language: ru-RU,ru;q=0.8,en-US;q=0.5,en;q=0.3\r
                Accept-Encoding: gzip, deflate, br\r
                DNT: 1\r
                Content-Type: application/x-www-form-urlencoded\r
                Content-Length: 33\r
                Connection: close\r
                Cookie: koa.sess=Ijo4NjQwMDAwMH0=; koa.sess.sig=liV7oStLo; csrf-token=Gmch9; csrf-token.sig=X0fR\r
                Upgrade-Insecure-Requests: 1\r
                Sec-Fetch-Dest: document\r
                Sec-Fetch-Mode: navigate\r
                Sec-Fetch-Site: none\r
                Sec-Fetch-User: ?1\r\n\r
                foo=bar&baz=qux&quux=corge+grault\r\n\r\n
                HTTP,
            50,
        );

        $request = $this->parseStream($body);

        Assert::same($request->getMethod(), 'POST');
        Assert::same($request->getUri()->getPath(), '/foo/bar');
        Assert::same($request->getProtocolVersion(), '1.1');
        Assert::same($request->getHeader('host'), ['foo.bar.com']);
        Assert::same($request->getBody()->__toString(), 'foo=bar&baz=qux&quux=corge+grault');
        Assert::same($request->getParsedBody(), ['foo' => 'bar', 'baz' => 'qux', 'quux' => 'corge grault']);
    }

    /**
     * The next pipelined request stays in the stream: a body read past the request would consume it
     * or wait for bytes that never come.
     */
    #[Test]
    #[DataSet(['POST', "Content-Length: 0\r\n"], 'POST with zero length')]
    #[DataSet(['PUT', "Content-Length: 0\r\n"], 'PUT with zero length')]
    #[DataSet(['DELETE', "Content-Length: 0\r\n"], 'DELETE with zero length')]
    #[DataSet(['POST', ''], 'POST without length')]
    #[DataSet(['DELETE', ''], 'DELETE without length')]
    public function testEmptyBodyIsNotReadFromStream(string $method, string $lengthHeader): void
    {
        $next = "GET /next HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n\r\n";
        $stream = StreamClientMock::createFromGenerator(
            (static function () use ($method, $lengthHeader, $next) {
                yield "{$method} /x HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n{$lengthHeader}\r\n{$next}";
            })(),
        );

        $request = $this->runInFiber(static fn() => (new Parser\Http())->parseStream($stream));

        Assert::same($request->getBody()->__toString(), '');
        Assert::same($stream->getData(), $next);
    }

    #[Test]
    public function testPostMultipartFormData(): void
    {
        $file1 = \file_get_contents(__DIR__ . '/../../../../Stub/deburger.png');
        $file2 = \file_get_contents(__DIR__ . '/../../../../Stub/buggregator.png');
        $body = <<<BODY
                --Asrf456BGe4h\r
                Content-Disposition: form-data; name="Authors"\r
                \r
                @roxblnfk and @butschster\r
                --Asrf456BGe4h\r
                Content-Disposition: form-data; name="MessageTitle"\r
                \r
                Hello guys! The Buggregator is a great tool!\r
                --Asrf456BGe4h\r
                Content-Disposition: form-data; name="MessageText"\r
                \r
                Do you know that Buggregator could be called Deburger? But we decided to name it Buggregator.\r
                --Asrf456BGe4h\r
                Content-Disposition: form-data; name="AttachedFile1"; filename="deburger.png"\r
                Content-Type: image/png\r
                \r
                $file1\r
                --Asrf456BGe4h\r
                Content-Disposition: form-data; name="AttachedFile2"; filename="buggregator.png"\r
                Content-Type: image/png\r
                \r
                $file2\r
                --Asrf456BGe4h--\r\n\r\n
                BODY;
        $length = \strlen($body);
        $headers = <<<HTTP
                POST /send-message.html HTTP/1.1\r
                Host: webmail.example.com\r
                User-Agent: BrowserForDummies/4.67b\r
                Content-Type: multipart/form-data; boundary=Asrf456BGe4h\r
                Content-Length: $length\r
                Connection: keep-alive\r
                Keep-Alive: 300\r\n\r\n
                HTTP;

        $request = $this->parseStream($headers . $body);

        Assert::same($request->getMethod(), 'POST');
        Assert::same($request->getUri()->getPath(), '/send-message.html');
        Assert::same($request->getProtocolVersion(), '1.1');
        Assert::same($request->getHeader('host'), ['webmail.example.com']);
        // POST data
        Assert::equals($request->getParsedBody(), [
            'Authors' => '@roxblnfk and @butschster',
            'MessageTitle' => 'Hello guys! The Buggregator is a great tool!',
            'MessageText' => 'Do you know that Buggregator could be called Deburger? But we decided to name it Buggregator.',
        ]);
        // Uploaded files
        Assert::count($files = $request->getUploadedFiles(), 2);
        /** @var UploadedFileInterface[] $files */
        Assert::same($files['AttachedFile1'][0]->getClientFilename(), 'deburger.png');
        Assert::same($files['AttachedFile1'][0]->getClientMediaType(), 'image/png');
        Assert::same($files['AttachedFile1'][0]->getStream()->__toString(), $file1);

        Assert::same($files['AttachedFile2'][0]->getClientFilename(), 'buggregator.png');
        Assert::same($files['AttachedFile2'][0]->getClientMediaType(), 'image/png');
        Assert::same($files['AttachedFile2'][0]->getStream()->__toString(), $file2);
    }

    #[Test]
    public function testGzippedBody(): void
    {
        $http = \file_get_contents(__DIR__ . '/../../../../Stub/sentry.bin');

        $request = $this->parseStream($http);

        $file = \file_get_contents(__DIR__ . '/../../../../Stub/sentry-body.bin');
        Assert::same($request->getBody()->__toString(), $file);
    }

    #[Test]
    public function testChunkedBody(): void
    {
        $request = $this->parseStream(
            "POST /api/1/store/ HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n"
            . "Content-Type: application/json\r\n\r\n11\r\n{\"hello\":\"world\"}\r\n0\r\n\r\n",
        );

        Assert::same((string) $request->getBody(), '{"hello":"world"}');
        Assert::false($request->hasHeader('Transfer-Encoding'));
        Assert::same($request->getHeaderLine('Content-Length'), '17');
    }

    /**
     * Chunk sizes, extensions, data and line ends arrive split across stream reads.
     */
    #[Test]
    #[DataSet([1])]
    #[DataSet([2])]
    #[DataSet([3])]
    #[DataSet([7])]
    #[DataSet([4096])]
    public function testChunkedBodySplitAcrossReads(int $readSize): void
    {
        $http = "PUT /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "4;name=value\r\nWiki\r\n6\r\npedia \r\nE\r\nin \r\n\r\nchunks.\r\n0\r\nExpires: never\r\n\r\n";

        $request = $this->parseStream(\str_split($http, $readSize));

        Assert::same((string) $request->getBody(), "Wikipedia in \r\n\r\nchunks.");
        Assert::same($request->getHeaderLine('Content-Length'), '24');
        Assert::false($request->hasHeader('Expires'));
    }

    /**
     * A client keeping the connection open after the last chunk gets the request parsed without waiting.
     */
    #[Test]
    public function testChunkedBodyEndsAtTheLastChunk(): void
    {
        $stream = StreamClientMock::createFromGenerator((static function (): \Generator {
            yield "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n";
            yield "3\r\nabc\r\n0\r\n\r\n";
            while (true) {
                yield '';
            }
        })());

        $request = $this->runInFiber(static fn() => (new Parser\Http())->parseStream($stream));

        Assert::same((string) $request->getBody(), 'abc');
    }

    #[Test]
    public function testChunkedBodyOverridesContentLength(): void
    {
        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 2\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "3\r\nabc\r\n0\r\n\r\n",
        );

        Assert::same((string) $request->getBody(), 'abc');
        Assert::same($request->getHeader('Content-Length'), ['3']);
    }

    #[Test]
    public function testChunkedBodyCutByDisconnectKeepsDecodedPart(): void
    {
        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n5\r\nde",
        );

        Assert::same((string) $request->getBody(), 'abcde');
    }

    #[Test]
    public function testChunkedGzippedContent(): void
    {
        $gzip = \gzencode($json = '{"hello":"world"}');
        [$head, $tail] = [\substr($gzip, 0, 10), \substr($gzip, 10)];

        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Encoding: gzip\r\nTransfer-Encoding: chunked\r\n\r\n"
            . \dechex(\strlen($head)) . "\r\n{$head}\r\n" . \dechex(\strlen($tail)) . "\r\n{$tail}\r\n0\r\n\r\n",
        );

        Assert::same((string) $request->getBody(), $json);
    }

    #[Test]
    #[DataSet(['gzip, chunked'])]
    #[DataSet(['GZIP , Chunked'])]
    public function testGzipTransferCodingIsDecodedAfterChunked(string $transferEncoding): void
    {
        $gzip = \gzencode($json = '{"hello":"world"}');

        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: {$transferEncoding}\r\n\r\n"
            . \dechex(\strlen($gzip)) . "\r\n{$gzip}\r\n0\r\n\r\n",
        );

        Assert::same((string) $request->getBody(), $json);
        Assert::false($request->hasHeader('Transfer-Encoding'));
        Assert::same($request->getHeaderLine('Content-Length'), '17');
    }

    #[Test]
    #[DataSet(['deflate, chunked', 'zlib'], 'deflate')]
    #[DataSet(['Deflate, chunked', 'raw'], 'raw deflate')]
    #[DataSet(['gzip, deflate, chunked', 'gzip+zlib'], 'two codings')]
    #[DataSet(['x-gzip,chunked', 'gzip'], 'x-gzip')]
    public function testZlibTransferCodingsAreDecodedInReverseOrder(string $transferEncoding, string $encoder): void
    {
        $body = $json = '{"hello":"world"}';
        foreach (\explode('+', $encoder) as $name) {
            $body = match ($name) {
                'gzip' => \gzencode($body),
                'zlib' => \gzcompress($body),
                'raw' => \gzdeflate($body),
            };
        }

        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: {$transferEncoding}\r\n\r\n"
            . \dechex(\strlen($body)) . "\r\n{$body}\r\n0\r\n\r\n",
        );

        Assert::same((string) $request->getBody(), $json);
        Assert::false($request->hasHeader('Transfer-Encoding'));
    }

    /**
     * Refused before the body is read: the stream would throw on reading it.
     */
    #[Test]
    #[DataSet(['br, chunked', 'The request is in the transfer coding `br`, which Trap does not implement.'])]
    #[DataSet(['compress, chunked', 'The request is in the transfer coding `compress`, which Trap does not implement.'])]
    #[DataSet(['a"b, chunked', 'The request is in the transfer coding unknown, which Trap does not implement.'])]
    public function testUnknownTransferCodingIsNotImplemented(string $transferEncoding, string $message): never
    {
        $stream = StreamClientMock::createFromGenerator((static function () use ($transferEncoding): \Generator {
            yield "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: {$transferEncoding}\r\n\r\n";
            throw new \LogicException('The body is read.');
        })());

        Expect::exception(Parser\UnsupportedTransferCoding::class)->withMessage($message);

        $this->runInFiber(static fn() => (new Parser\Http())->parseStream($stream));
    }

    /**
     * A method without a body is no exception: the framing of the request is unknown all the same.
     */
    #[Test]
    #[DataSet(['foo, chunked', Parser\UnsupportedTransferCoding::class], 'unknown coding')]
    #[DataSet(['gzip', Parser\InvalidRequest::class], 'not chunked last')]
    public function testGetWithAnInvalidTransferCodingIsRefused(string $transferEncoding, string $exception): never
    {
        Expect::exception($exception);

        $this->parseStream("GET /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: {$transferEncoding}\r\n\r\n");
    }

    /**
     * Without `chunked` last the framing is unknown, whatever `Content-Length` says.
     */
    #[Test]
    #[DataSet(["Transfer-Encoding: gzip\r\n"], 'gzip alone')]
    #[DataSet(["Transfer-Encoding: identity\r\n"], 'identity')]
    #[DataSet(["Transfer-Encoding: gzip\r\nContent-Length: 3\r\n"], 'with Content-Length')]
    public function testTransferCodingWithoutChunkedLastIsInvalid(string $headers): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid transfer coding.');

        $this->parseStream("POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\n{$headers}\r\nabc");
    }

    #[Test]
    public function testChunkedUrlEncodedForm(): void
    {
        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\n\r\n4\r\nfoo=\r\n7\r\nbar&a=b\r\n0\r\n\r\n",
        );

        Assert::same($request->getParsedBody(), ['foo' => 'bar', 'a' => 'b']);
    }

    #[Test]
    public function testChunkedMultipartForm(): void
    {
        $body = "--XyZ\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nHello\r\n"
            . "--XyZ\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\nfile\r\ncontent\r\n--XyZ--\r\n";
        $chunked = '';
        foreach (\str_split($body, 16) as $chunk) {
            $chunked .= \dechex(\strlen($chunk)) . "\r\n{$chunk}\r\n";
        }

        $request = $this->parseStream(\str_split(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n"
            . "Content-Type: multipart/form-data; boundary=XyZ\r\n\r\n{$chunked}0\r\n\r\n",
            5,
        ));

        Assert::same($request->getParsedBody(), ['title' => 'Hello']);
        /** @var array<string, list<UploadedFileInterface>> $files */
        $files = $request->getUploadedFiles();
        Assert::same($files['file'][0]->getClientFilename(), 'a.txt');
        Assert::same((string) $files['file'][0]->getStream(), "file\r\ncontent");
    }

    #[Test]
    public function testChunkedBodyOfExactlyTheLimit(): void
    {
        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n4\r\nabcd\r\n0\r\n\r\n",
            maxBodySize: 4,
        );

        Assert::same((string) $request->getBody(), 'abcd');
    }

    #[Test]
    public function testChunkedBodyPastLimit(): void
    {
        $e = $this->parseTooLarge(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n4\r\nabcd\r\n1\r\ne\r\n0\r\n\r\n",
            maxBodySize: 4,
        );

        Assert::same($e->getMessage(), 'The chunked request body is larger than 4 bytes.');
        Assert::null($e->unread);
    }

    #[Test]
    public function testChunkedGzipTransferCodingInflatingPastLimit(): void
    {
        $gzip = \gzencode(\str_repeat('a', 100));

        $e = $this->parseTooLarge(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: gzip, chunked\r\n\r\n"
            . \dechex(\strlen($gzip)) . "\r\n{$gzip}\r\n0\r\n\r\n",
            maxBodySize: 64,
        );

        Assert::same($e->getMessage(), 'The request body decodes to more than 64 bytes.');
        Assert::same($e->unread, 0);
    }

    #[Test]
    public function testGzipContentEncodingInflatingPastLimitIsReadWhole(): void
    {
        $gzip = \gzencode(\str_repeat('a', 100));

        $e = $this->parseTooLarge(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Encoding: gzip\r\nContent-Length: "
            . \strlen($gzip) . "\r\n\r\n{$gzip}",
            maxBodySize: 64,
        );

        Assert::same($e->unread, 0);
    }

    #[Test]
    public function testContentLengthOfExactlyTheLimit(): void
    {
        $request = $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 4\r\n\r\nabcd",
            maxBodySize: 4,
        );

        Assert::same((string) $request->getBody(), 'abcd');
    }

    /**
     * The body of a declared length past the limit is refused before a byte of it is awaited.
     */
    #[Test]
    public function testContentLengthPastLimitIsRejectedBeforeTheBodyIsRead(): void
    {
        $stream = StreamClientMock::createFromGenerator((static function (): \Generator {
            yield "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 5\r\n\r\n";
            throw new \LogicException('The body is read.');
        })());

        try {
            $this->runInFiber(static fn() => (new Parser\Http(4))->parseStream($stream));
            Assert::fail('The body is accepted.');
        } catch (Parser\BodyTooLarge $e) {
            Assert::same($e->getMessage(), 'The request body is larger than 4 bytes.');
            Assert::same($e->unread, 5);
        }
    }

    #[Test]
    public function testContentLengthPastIntegerRangeIsTooLarge(): void
    {
        $e = $this->parseTooLarge(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 99999999999999999999999\r\n\r\nabc",
            maxBodySize: 4,
        );

        Assert::same($e->unread, \PHP_INT_MAX);
    }

    #[Test]
    #[DataSet(['Content-Length: 5, 5'], 'list of equal lengths')]
    #[DataSet(['Content-Length: 3, 5'], 'list of different lengths')]
    #[DataSet(["Content-Length: 5\r\nContent-Length: 5"], 'repeated header')]
    #[DataSet(["Content-Length: 5\r\ncontent-length: 3"], 'repeated header in another case')]
    #[DataSet(['Content-Length: +5'], 'sign')]
    #[DataSet(['Content-Length: 5.0'], 'fraction')]
    #[DataSet(['Content-Length: 0x5'], 'hex')]
    #[DataSet(['Content-Length: 5abc'], 'trailing garbage')]
    #[DataSet(['Content-Length:'], 'empty')]
    #[DataSet(['Content-Length:   '], 'blank')]
    public function testContentLengthNotASingleNumberIsRejected(string $header): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid Content-Length.');

        $this->parseStream("POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\n{$header}\r\n\r\nabcde");
    }

    #[Test]
    #[DataSet(['GET'])]
    #[DataSet(['HEAD'])]
    #[DataSet(['OPTIONS'])]
    public function testContentLengthNotASingleNumberIsRejectedForMethodWithoutBody(string $method): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid Content-Length.');

        $this->parseStream("{$method} /x HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 5, 5\r\n\r\nabcde");
    }

    #[Test]
    #[DataSet(['Content-Length: 3, 3'], 'list')]
    #[DataSet(['Content-Length: x'], 'not a number')]
    #[DataSet(['Content-Length:'], 'empty')]
    public function testContentLengthNotASingleNumberIsRejectedWithChunkedBody(string $header): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid Content-Length.');

        $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\n{$header}\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n",
        );
    }

    #[Test]
    #[DataSet(['chunked, chunked'], 'chunked twice')]
    #[DataSet(['chunked, gzip'], 'chunked not last')]
    #[DataSet(['chunked, gzip, chunked'], 'chunked twice and last')]
    public function testChunkedNotOnlyLastCodingIsRejected(string $transferEncoding): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid transfer coding.');

        $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: {$transferEncoding}\r\n\r\n3\r\nabc\r\n0\r\n\r\n",
        );
    }

    #[Test]
    public function testChunkedSplitAcrossTransferEncodingHeadersIsRejected(): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid transfer coding.');

        $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "3\r\nabc\r\n0\r\n\r\n",
        );
    }

    #[Test]
    public function testBrokenChunkedFraming(): never
    {
        Expect::exception(Parser\InvalidRequest::class)->withMessage('Invalid chunked body.');

        $this->parseStream(
            "POST /x HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\nnot-a-size\r\n",
        );
    }

    private function parseStream(array|string $body, int $maxBodySize = 0): ServerRequestInterface
    {
        $stream = StreamClientMock::createFromGenerator(
            (static function () use ($body) {
                if (\is_string($body)) {
                    yield $body;
                    return;
                }
                yield from $body;
            })(),
        );
        return $this->runInFiber(static fn() => (new Parser\Http($maxBodySize))->parseStream($stream));
    }

    private function parseTooLarge(array|string $body, int $maxBodySize): Parser\BodyTooLarge
    {
        try {
            $this->parseStream($body, $maxBodySize);
        } catch (Parser\BodyTooLarge $e) {
            return $e;
        }

        Assert::fail('The body is accepted.');
    }
}
