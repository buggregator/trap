<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Internal\Transport;

use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\StreamTransport;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\CannedServer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StreamTransport::class)]
final class StreamTransportTest
{
    private const ANSWER = '{"jsonrpc":"2.0","id":7,"result":{}}';

    /**
     * @return iterable<string, array{int, string, bool, bool}>
     */
    public static function provideConnectFailures(): iterable
    {
        yield 'ETIMEDOUT of Linux' => [110, 'Connection timed out', true, true];
        yield 'ETIMEDOUT of macOS' => [60, 'Operation timed out', true, true];
        yield 'WSAETIMEDOUT' => [10060, 'A connection attempt failed', true, true];
        yield 'timeout told by the message only' => [0, 'Connection timed out', true, true];
        yield 'ECONNREFUSED of Linux' => [111, 'Connection refused', false, true];
        yield 'WSAECONNREFUSED' => [10061, 'No connection could be made', false, true];
        yield 'ECONNRESET' => [104, 'Connection reset by peer', false, true];
        yield 'host that does not resolve' => [0, 'php_network_getaddresses: getaddrinfo failed', false, false];
        yield 'name not known of glibc' => [0, 'getaddrinfo for x failed: Name or service not known', false, false];
        yield 'name not known of macOS' => [0, 'getaddrinfo for x failed: nodename nor servname provided, or not known', false, false];
        yield 'TLS failure' => [0, '', false, false];
        yield 'EHOSTUNREACH of Linux' => [113, 'No route to host', false, true];
        yield 'EHOSTUNREACH of macOS' => [65, 'No route to host', false, true];
        yield 'WSAEHOSTUNREACH' => [10065, 'A socket operation was attempted to an unreachable host', false, true];
        yield 'ENETUNREACH of Linux' => [101, 'Network is unreachable', false, true];
        yield 'ENETUNREACH of macOS' => [51, 'Network is unreachable', false, true];
        yield 'WSAENETUNREACH' => [10051, 'A socket operation was attempted to an unreachable network', false, true];
        yield 'temporary lookup failure of glibc' => [0, 'getaddrinfo for x failed: Temporary failure in name resolution', false, true];
        yield 'EAI_AGAIN' => [0, 'getaddrinfo failed: EAI_AGAIN', false, true];
        yield 'localized lookup failure' => [0, 'php_network_getaddresses: getaddrinfo for x failed: Этот хост неизвестен', false, false];
    }

    public function sendsOnePostWithCloseAndReadsContentLength(): void
    {
        $server = new CannedServer([
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nMcp-Session-Id: s1\r\nContent-Length: "
            . \strlen(self::ANSWER) . "\r\n\r\n" . self::ANSWER,
        ]);

        $response = (new StreamTransport())->send($this->request($server->url()));

        Assert::same($response->status, 200);
        Assert::same($response->body, self::ANSWER);
        Assert::same($response->header('MCP-Session-Id'), 's1');
        Assert::string($server->request())
            ->startsWith("POST /mcp HTTP/1.1\r\n")
            ->contains("\r\nConnection: close\r\n")
            ->contains("\r\nContent-Type: application/json\r\n")
            ->contains("\r\nContent-Length: 7\r\n")
            ->endsWith("\r\n\r\n{\"a\":1}");
    }

    public function readsChunkedBodyArrivingInPieces(): void
    {
        $server = new CannedServer(
            [
                "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5;x=1\r\n{\"jso",
                "\r\n",
                $this->chunk(\substr(self::ANSWER, 5)) . "0\r\nX-Trailer: 1\r\n\r\n",
            ],
            pause: 0.05,
        );

        $response = (new StreamTransport())->send($this->request($server->url()));

        Assert::same($response->body, self::ANSWER);
    }

    public function readsBodyUpToClose(): void
    {
        $server = new CannedServer(["HTTP/1.1 202 Accepted\r\n\r\n", 'late'], pause: 0.05);

        $response = (new StreamTransport())->send($this->request($server->url()));

        Assert::same($response->status, 202);
        Assert::same($response->body, 'late');
    }

    public function takesMatchingEventOfStreamKeptOpen(): void
    {
        $server = new CannedServer(
            [
                "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n",
                $this->chunk("id: 1\r\ndata:\r\n\r\n"),
                $this->chunk(": comment\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\"}\n\n"),
                $this->chunk("data: {\"jsonrpc\":\"2.0\",\"id\":6,\"result\":{}}\n\ndata: {\"jsonrpc\":\"2.0\",\r"),
                $this->chunk("\ndata: \"id\":7,\"result\":{}}\r\n\r\n"),
            ],
            pause: 0.05,
            hold: 10.0,
        );
        $start = \microtime(true);

        $response = (new StreamTransport())->send($this->request($server->url()));

        Assert::same($response->body, "{\"jsonrpc\":\"2.0\",\n\"id\":7,\"result\":{}}");
        Assert::float(\microtime(true) - $start)->lessThan(5.0);
    }

    public function joinsRepeatedHeaders(): void
    {
        $server = new CannedServer(["HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 401 Unauthorized\r\nX-A: 1\r\nx-a: 2\r\nContent-Length: 0\r\n\r\n"]);

        $response = (new StreamTransport())->send($this->request($server->url()));

        Assert::same($response->status, 401);
        Assert::same($response->header('x-a'), '1, 2');
    }

    public function failsWhenNoAnswerComesInTime(): void
    {
        $server = new CannedServer([], hold: 5.0);

        try {
            (new StreamTransport())->send($this->request($server->url(), timeout: 0.3));
            Assert::fail('No exception.');
        } catch (ConnectionFailed $connectionFailed) {
            Assert::string($connectionFailed->getMessage())->contains('within the timeout');
            Assert::true($connectionFailed->timedOut);
            Assert::null($connectionFailed->status);
        }
    }

    public function failsOnBodyCutShortOfContentLength(): never
    {
        $server = new CannedServer(["HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\nshort"]);

        Expect::exception(ConnectionFailed::class)->withMessageContaining('in the middle of the answer');

        (new StreamTransport())->send($this->request($server->url()));
    }

    public function failsOnMalformedChunkSize(): never
    {
        $server = new CannedServer(["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\nabc\r\n0\r\n\r\n"]);

        Expect::exception(ConnectionFailed::class)->withMessageContaining('malformed chunked body');

        (new StreamTransport())->send($this->request($server->url()));
    }

    public function failsOnChunkWithoutLineBreakAfterIt(): never
    {
        $server = new CannedServer(["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcX\r\n0\r\n\r\n"]);

        Expect::exception(ConnectionFailed::class)->withMessageContaining('malformed chunked body');

        (new StreamTransport())->send($this->request($server->url()));
    }

    public function failsWhenTheServerClosesWithoutAnswer(): never
    {
        $server = new CannedServer([]);

        Expect::exception(ConnectionFailed::class)->withMessageContaining('without an answer');

        (new StreamTransport())->send($this->request($server->url()));
    }

    public function failsWhenRefused(): void
    {
        $port = $this->freePort();

        try {
            // Windows retries a refused connect for 2 seconds before it tells
            (new StreamTransport())->send($this->request("http://127.0.0.1:{$port}/mcp", timeout: 5.0));
            Assert::fail('No exception.');
        } catch (ConnectionFailed $connectionFailed) {
            Assert::string($connectionFailed->getMessage())->contains('Unable to connect');
            Assert::true($connectionFailed->isUnreachable());
            Assert::false($connectionFailed->timedOut);
            Assert::null($connectionFailed->status);
        }
    }

    public function takesAnErrorWithoutIdAsTheAnswer(): void
    {
        $error = '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}';
        $server = new CannedServer([
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n",
            "data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/message\"}\n\ndata: {$error}\n\n",
        ], hold: 10.0);

        $response = (new StreamTransport())->send($this->request($server->url()));

        Assert::same($response->body, $error);
    }

    public function failsWhenTheEventStreamEndsBeforeTheAnswer(): void
    {
        $server = new CannedServer([
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n",
            "data: {\"jsonrpc\":\"2.0\",\"id\":6,\"result\":{}}\n\n",
        ]);

        try {
            (new StreamTransport())->send($this->request($server->url()));
            Assert::fail('No exception.');
        } catch (ConnectionFailed $connectionFailed) {
            Assert::string($connectionFailed->getMessage())->contains('closed the event stream before the answer');
            Assert::true($connectionFailed->isUnreachable());
            Assert::null($connectionFailed->status);
        }
    }

    #[DataProvider('provideConnectFailures')]
    public function classifiesConnectFailures(int $code, string $message, bool $timedOut, bool $unreachable): void
    {
        $e = StreamTransport::connectFailure('http://127.0.0.1:1/mcp', $code, $message);

        Assert::same([$e->timedOut, $e->isUnreachable(), $e->status], [$timedOut, $unreachable, null]);
    }

    private function freePort(): int
    {
        $socket = \socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP) ?: throw new \RuntimeException('No socket.');
        \socket_bind($socket, '127.0.0.1', 0);
        \socket_getsockname($socket, $address, $port);
        \socket_close($socket);

        return (int) $port;
    }

    private function request(string $url, float $timeout = 5.0): Request
    {
        \assert($url !== '');

        return new Request($url, ['Content-Type' => 'application/json'], '{"a":1}', 7, $timeout);
    }

    private function chunk(string $data): string
    {
        return \dechex(\strlen($data)) . "\r\n" . $data . "\r\n";
    }
}
