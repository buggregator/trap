<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Traffic\Dispatcher;

use Buggregator\Trap\Module\HttpDump\Frame as HttpFrame;
use Buggregator\Trap\Module\HttpDump\Http\Dump;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Http\RequestHandler;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Server\Traffic\Dispatcher\Http;
use Buggregator\Trap\Server\Traffic\StreamClient;
use Buggregator\Trap\Support\StreamHelper;
use Buggregator\Trap\Test\Mock\StreamClientMock;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(Http::class)]
#[Test]
final class HttpTest
{
    private string $sent = '';

    public static function detectProvider()
    {
        yield ["GET /foo HTTP/1.1\r\n", true];
        yield ["GET /foo HTTP/1.1\r\nHost: 127.0.0.1:9912\r\nUser-Agent: Mozilla/5.0 (Windows NT 10", true];
        yield ["GET /foo HTTP/1.1\r\nHost: 127.0.0.1:9912\r\n", true,];
        yield ['POST /foo HT', null];
        yield ['GET /foo HTTP/1.1', null];
        yield ["BUGGREGATOR /foo HTTP/1.1\r\n", false];
        yield ["DELETE /foo HTTP/1.1\r\n", true];
        yield ["GET  HTTP/1.1\r\n", false];
        yield [<<<HTTP
            GET /_nuxt/index.30fc2cdf.js HTTP/1.1\r
            Host: 127.0.0.
            HTTP, true];
        yield ['GET /_nuxt/index.30fc2cdf.js HTTP/1.1\r', null];
        yield [<<<HTTP
        GET /_nuxt/_plugin-vue_export-helper.c27b6911.js HTTP/1.1\r
        Host: 127.0.0.1:8000\r
        Connection: keep-alive\r
        sec-ch-ua: "Chromium";v="118", "YaBrowser";v="23", "Not=A?Brand";v="99"\r
        Origin: http://127.0.0.1:8000\r
        DNT: 1\r
        sec-ch-ua-mobile: ?0\r
        User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/118.0.5993.731 YaBrowser/23.11.1.731 Yowser/2.5 Safari/537.36\r
        sec-ch-ua-platform: "Windows"\r
        Accept: application/signed-exchange;v=b3;q=0.7,*/*;q=0.8\r
        Purpose: prefetch\r
        Sec-Fetch-Site: same-origin\r
        Sec-Fetch-Mode: cors\r
        Sec-Fetch-Dest: empty\r
        Referer: http://127.0.0.1:8000/\r
        Accept-Encoding: gzip, deflate, br\r
        Accept-Language: ru,en;q=0.9\r
        \r\n
        HTTP, true];
    }

    #[BeforeTest]
    public function resetSent(): void
    {
        $this->sent = '';
    }

    #[DataProvider('detectProvider')]
    public function testDetect(string $data, ?bool $expected): void
    {
        $dispatcher = new Http();
        Assert::same($dispatcher->detect($data, 0.0), $expected);
    }

    public function testRequestNoMiddlewareAnswersGets404AndNoFrame(): void
    {
        $frames = $this->dispatch(new Http(), $this->createStream());

        Assert::same($frames, []);
        Assert::string($this->sent)->startsWith('HTTP/1.1 404');
    }

    public function testDumpMiddlewareGetsBeginAt(): void
    {
        $stream = $this->createStream();

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::count($frames, 1);
        Assert::instanceOf($frames[0], HttpFrame::class);
        Assert::same($frames[0]->request->getUri()->getPath(), '/foo');
        Assert::same($frames[0]->time, $stream->getCreatedAt());
        Assert::string($this->sent)->startsWith('HTTP/1.1 404');
    }

    public function testSilentModeYieldsNoFramesButStillResponds(): void
    {
        $frames = $this->dispatch(new Http(silentMode: true), $this->createStream());

        Assert::same($frames, []);
        Assert::string($this->sent)->startsWith('HTTP/1.1 404');
    }

    public function testCustomHandlerRunsBeforeMiddlewaresAndGetsBeginAt(): void
    {
        $stream = $this->createStream();
        $handler = new class implements RequestHandler {
            public ?ServerRequestInterface $request = null;

            public function handle(StreamClient $streamClient, ServerRequestInterface $request, callable $next): iterable
            {
                $this->request = $request;
                yield new HttpFrame($request);
                $streamClient->disconnect();
            }
        };

        $frames = $this->dispatch(new Http(handlers: [$handler]), $stream);

        Assert::count($frames, 1);
        Assert::same($frames[0]->request, $handler->request);
        Assert::same($handler->request?->getAttribute('begin_at'), $stream->getCreatedAt());
        Assert::same($this->sent, '', 'The middleware handler must not respond.');
    }

    public function testGzipBodyInflatingPastLimitIsAnsweredWith413BeforeHandlers(): void
    {
        $handler = new class implements RequestHandler {
            public bool $called = false;

            public function handle(StreamClient $streamClient, ServerRequestInterface $request, callable $next): iterable
            {
                $this->called = true;
                yield from $next($streamClient, $request);
            }
        };
        $dispatcher = new Http([new Dump()], [$handler], maxBodySize: 1024);

        $frames = $this->dispatch($dispatcher, $this->createGzipPostStream(\str_repeat('a', 1025)));

        Assert::same($frames, []);
        Assert::false($handler->called);
        Assert::string($this->sent)->startsWith('HTTP/1.1 413');
        Assert::string($this->sent)->contains('more than 1024 bytes. The limit is set with TRAP_HTTP_MAX_BODY_SIZE.');
    }

    public function testUnparsableTargetIsAnsweredWith400WithoutQuotingIt(): void
    {
        $stream = $this->createStream("GET http:///s3cr3t HTTP/1.1\r\n", "Host: localhost\r\n", "\r\n");

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 400')
            ->endsWith('Invalid request target.')
            ->notContains('s3cr3t');
    }

    #[DataSet(["S3cr3t Header: v\r\n"], 'space in name')]
    #[DataSet(["X-Key: s3cr3t\x01\r\n"], 'control character in value')]
    public function testInvalidHeaderIsAnsweredWith400WithoutQuotingIt(string $header): void
    {
        $stream = $this->createStream("GET /foo HTTP/1.1\r\n", "Host: localhost\r\n", $header, "\r\n");

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 400')
            ->endsWith('Invalid header.')
            ->notContains('s3cr3t');
    }

    #[DataSet(['/api/user:42'])]
    #[DataSet(['/logs/12:30'])]
    #[DataSet(['*'])]
    #[DataSet(['http://[::1]:9912/x'])]
    public function testValidTargetIsNotAnsweredWith400(string $target): void
    {
        $stream = $this->createStream("GET {$target} HTTP/1.1\r\n", "Host: localhost\r\n", "\r\n");

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::count($frames, 1);
        Assert::string($this->sent)->startsWith('HTTP/1.1 404');
    }

    public function testGzipBodyWithinLimitReachesMiddlewaresInflated(): void
    {
        $dispatcher = new Http([new Dump()], maxBodySize: 1024);

        $frames = $this->dispatch($dispatcher, $this->createGzipPostStream($body = \str_repeat('a', 1024)));

        Assert::count($frames, 1);
        Assert::instanceOf($frames[0], HttpFrame::class);
        Assert::same((string) $frames[0]->request->getBody(), $body);
    }

    #[DataSet([0], 'zero')]
    #[DataSet([-1], 'negative')]
    public function testNonPositiveGzipBodyLimitFallsBackToDefault(int $limit): void
    {
        $dispatcher = new Http([new Dump()], maxBodySize: $limit);

        $frames = $this->dispatch($dispatcher, $this->createGzipPostStream($body = \str_repeat('a', 1024)));

        Assert::count($frames, 1);
        Assert::instanceOf($frames[0], HttpFrame::class);
        Assert::same((string) $frames[0]->request->getBody(), $body);
    }

    public function testChunkedBodyReachesMiddlewaresDecoded(): void
    {
        $stream = $this->createChunkedPostStream("11\r\n", '{"hello":"world"}', "\r\n0\r\n\r\n");

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::count($frames, 1);
        Assert::instanceOf($frames[0], HttpFrame::class);
        Assert::same((string) $frames[0]->request->getBody(), '{"hello":"world"}');
        Assert::false($frames[0]->request->hasHeader('Transfer-Encoding'));
    }

    public function testChunkedBodyPastLimitIsAnsweredWith413(): void
    {
        $dispatcher = new Http([new Dump()], maxBodySize: 4);

        $frames = $this->dispatch($dispatcher, $this->createChunkedPostStream("5\r\nabcde\r\n0\r\n\r\n"));

        Assert::same($frames, []);
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 413')
            ->contains('The chunked request body is larger than 4 bytes.');
    }

    public function testUndecodableBodyIsDumpedAsSent(): void
    {
        $stream = $this->createStream(
            "POST /hooks/push HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Encoding: aes128gcm\r\n",
            "Content-Length: 4\r\n",
            "\r\n",
            "\x01\x02\x03\x04",
        );

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::count($frames, 1);
        Assert::instanceOf($frames[0], HttpFrame::class);
        Assert::same((string) $frames[0]->request->getBody(), "\x01\x02\x03\x04");
        Assert::same($frames[0]->request->getHeaderLine('Content-Encoding'), 'aes128gcm');
        Assert::string($this->sent)->startsWith('HTTP/1.1 404');
    }

    public function testUndecodableBodyTakenByAModuleIsAnsweredWith415(): void
    {
        $output = new BufferedOutput();
        $stream = $this->createStream(
            "POST /api/1/envelope/ HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Encoding: compress\r\n",
            "Content-Length: 4\r\n",
            "\r\n",
            'abcd',
        );
        $module = new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                \Fiber::suspend(new HttpFrame($request, new \DateTimeImmutable()));
                return new Response(200);
            }
        };

        $frames = $this->dispatch(new Http([$module, new Dump()], logger: new Logger($output)), $stream);

        Assert::same($frames, []);
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 415')
            ->contains("\r\nAccept-Encoding: " . (\implode(', ', StreamHelper::decodableCodings()) ?: 'identity') . "\r\n")
            ->endsWith('The request body is in the content coding `compress`, which Trap does not decode.');
        Assert::string($output->fetch())
            ->contains('HTTP: request rejected with 415: The request body is in the content coding');
    }

    public function testContentLengthPastLimitIsAnsweredWith413AndClosed(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Length: 5\r\n",
            "\r\n",
            'abcde',
        );

        $frames = $this->dispatch(new Http([new Dump()], maxBodySize: 4), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 413')
            ->contains("\r\nConnection: close\r\n")
            ->endsWith('The request body is larger than 4 bytes. The limit is set with TRAP_HTTP_MAX_BODY_SIZE.');
    }

    /**
     * A client that sends the whole body before it reads gets the 413: the connection isn't closed on
     * unread data, which would reset it.
     */
    public function testRefusedBodyIsReadToItsLengthBeforeClosing(): void
    {
        $left = ['abc', 'def', 'ghij', 'next request'];
        $stream = StreamClientMock::createFromGenerator((function () use (&$left): \Generator {
            $this->sent .= (string) yield "POST /foo HTTP/1.1\r\nHost: localhost\r\nContent-Length: 10\r\n\r\n";
            while ($left !== []) {
                $got = yield \array_shift($left);
                if (!\is_string($got)) {
                    return;
                }
                $this->sent .= $got;
            }
        })());

        $frames = $this->dispatch(new Http([new Dump()], maxBodySize: 4), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)->startsWith('HTTP/1.1 413');
        // Read to the declared length, and no further: the mock may have queued the rest without it being read
        Assert::same($stream->getData() . \implode('', $left), 'next request');
    }

    /**
     * A client may declare any length and send nothing: the connection is closed after the time budget.
     */
    public function testRefusedBodyIsReadForLimitedTime(): void
    {
        // A client that neither sends nor closes after the answer
        $stream = StreamClientMock::createFromGenerator((function (): \Generator {
            $got = yield "POST /foo HTTP/1.1\r\nHost: localhost\r\nContent-Length: 1000\r\n\r\n";
            while (\is_string($got)) {
                $this->sent .= $got;
                $got = yield '';
            }
        })());

        $start = \microtime(true);
        $frames = $this->dispatch(new Http([new Dump()], maxBodySize: 4, discardSeconds: 0.05), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)->startsWith('HTTP/1.1 413');
        Assert::float(\microtime(true) - $start)->greaterThanOrEqual(0.05)->lessThan(1.0);
    }

    public function testBodyOfInvalidRequestIsReadBeforeClosing(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\nHost: localhost\r\nContent-Length: 3, 3\r\n\r\n",
            'abc',
            'def',
        );

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 400')
            ->contains("\r\nConnection: close\r\n")
            ->endsWith('Invalid Content-Length.');
        Assert::same($stream->getData(), '');
    }

    public function testContentLengthOfExactlyTheLimitReachesMiddlewares(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Length: 4\r\n",
            "\r\n",
            'abcd',
        );

        $frames = $this->dispatch(new Http([new Dump()], maxBodySize: 4), $stream);

        Assert::count($frames, 1);
        Assert::instanceOf($frames[0], HttpFrame::class);
        Assert::same((string) $frames[0]->request->getBody(), 'abcd');
    }

    /**
     * Refused before the body is read; the body that follows is read and dropped, not left to reset the connection.
     */
    public function testUnknownTransferCodingIsAnsweredWith501EvenForTheDump(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Transfer-Encoding: compress, chunked\r\n",
            "\r\n",
            "3\r\nabc\r\n0\r\n\r\n",
        );

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 501')
            ->contains("\r\nConnection: close\r\n")
            ->notContains('Accept-Encoding')
            ->endsWith('The request is in the transfer coding `compress`, which Trap does not implement.');
        Assert::same($stream->getData(), '');
    }

    public function testTransferCodingWithoutChunkedIsAnsweredWith400(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Transfer-Encoding: gzip\r\n",
            "Content-Length: 3\r\n",
            "\r\n",
            'abc',
        );

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 400')
            ->contains("\r\nConnection: close\r\n")
            ->endsWith('Invalid transfer coding.');
        Assert::same($stream->getData(), '');
    }

    public function testCorruptedGzipBodyIsAnsweredWith400(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Encoding: gzip\r\n",
            "Content-Length: 10\r\n",
            "\r\n",
            'plain text',
        );

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 400')
            ->contains("\r\nConnection: close\r\n")
            ->endsWith('The request body is not valid gzip data.');
    }

    /**
     * The corrupt body is read whole before the answer: nothing is left to drop, so the connection closes at once.
     */
    public function testCorruptedBodyAnswerDoesNotWaitForMore(): void
    {
        // A client that neither sends nor closes after the answer
        $stream = StreamClientMock::createFromGenerator((function (): \Generator {
            $got = yield "POST /foo HTTP/1.1\r\nHost: localhost\r\nContent-Encoding: gzip\r\nContent-Length: 10\r\n\r\n"
                . 'plain text';
            while (\is_string($got)) {
                $this->sent .= $got;
                $got = yield '';
            }
        })());

        $start = \microtime(true);
        $frames = $this->dispatch(new Http([new Dump()], discardSeconds: 5.0), $stream);

        Assert::same($frames, []);
        Assert::string($this->sent)->startsWith('HTTP/1.1 400');
        Assert::float(\microtime(true) - $start)->lessThan(1.0);
    }

    public function testDeflateBodyDecodedPastTheLimitIsAnsweredWith413(): void
    {
        $deflate = (string) \gzcompress(\str_repeat('a', 100));
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Encoding: deflate\r\n",
            'Content-Length: ' . \strlen($deflate) . "\r\n",
            "\r\n",
            $deflate,
        );

        $frames = $this->dispatch(new Http([new Dump()], maxBodySize: 64), $stream);

        Assert::same($frames, []);
        Assert::string($this->sent)
            ->startsWith('HTTP/1.1 413')
            ->contains("\r\nConnection: close\r\n")
            ->endsWith('The request body decodes to more than 64 bytes. The limit is set with TRAP_HTTP_MAX_BODY_SIZE.');
    }

    public function testBrokenChunkedFramingIsAnsweredWith400(): void
    {
        $frames = $this->dispatch(new Http([new Dump()]), $this->createChunkedPostStream("zz\r\nabc\r\n0\r\n\r\n"));

        Assert::same($frames, []);
        Assert::string($this->sent)->startsWith('HTTP/1.1 400')->endsWith('Invalid chunked body.');
    }

    public function testChunkedAppliedTwiceIsAnsweredWith400(): void
    {
        $stream = $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Transfer-Encoding: chunked, chunked\r\n",
            "\r\n",
            "3\r\nabc\r\n0\r\n\r\n",
        );

        $frames = $this->dispatch(new Http([new Dump()]), $stream);

        Assert::same($frames, []);
        Assert::string($this->sent)->startsWith('HTTP/1.1 400')->endsWith('Invalid transfer coding.');
    }

    private static function isClosingAnswer(string $sent): bool
    {
        [$head, $body] = \explode("\r\n\r\n", $sent, 2) + [1 => null];
        if ($body === null || !\str_contains($head . "\r\n", "\r\nConnection: close\r\n")) {
            return false;
        }

        return \preg_match('/\r\nContent-Length: (\d+)/', $head, $m) === 1 && \strlen($body) >= (int) $m[1];
    }

    private function createChunkedPostStream(string ...$body): StreamClient
    {
        return $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Transfer-Encoding: chunked\r\n",
            "\r\n",
            ...$body,
        );
    }

    private function createGzipPostStream(string $body): StreamClient
    {
        $gzip = \gzencode($body);

        return $this->createStream(
            "POST /foo HTTP/1.1\r\n",
            "Host: localhost\r\n",
            "Content-Encoding: gzip\r\n",
            'Content-Length: ' . \strlen($gzip) . "\r\n",
            "\r\n",
            $gzip,
        );
    }

    private function createStream(string ...$chunks): StreamClient
    {
        $chunks = $chunks ?: ["GET /foo HTTP/1.1\r\n", "Host: localhost\r\n", "\r\n"];

        return StreamClientMock::createFromGenerator((function () use ($chunks): \Generator {
            foreach ($chunks as $chunk) {
                $this->sent .= (string) yield $chunk;
            }
            while (true) {
                $got = yield '';
                if (!\is_string($got)) {
                    return;
                }
                $this->sent .= $got;
                // A client closes the connection once it has read an answer that closes it
                if (self::isClosingAnswer($this->sent)) {
                    return;
                }
            }
        })());
    }

    /**
     * @return list<Frame>
     */
    private function dispatch(Http $dispatcher, StreamClient $stream): array
    {
        // The middleware handler suspends its fiber between steps.
        $fiber = new \Fiber(static fn(): array => \iterator_to_array($dispatcher->dispatch($stream), false));
        $fiber->start();
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }

        return $fiber->getReturn();
    }
}
