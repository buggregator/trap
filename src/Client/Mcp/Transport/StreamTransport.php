<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Transport;

use Buggregator\Trap\Client\Internal\Silently;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Internal\EventStream;
use Buggregator\Trap\Client\Mcp\Internal\SocketReader;
use Buggregator\Trap\Client\Mcp\Transport;

/**
 * HTTP/1.1 on blocking PHP streams, one request per connection.
 *
 * A request holds the PHP process until its answer is read, a wait included: requests from parallel fibers run one
 * after another. Each request opens a connection with `Connection: close` and closes it once the answer is read, so
 * a late answer is never read as the answer to another request, and closing stops a wait on the server.
 *
 * @internal
 */
final class StreamTransport implements Transport
{
    /** `ETIMEDOUT` of Linux, BSD and macOS, and Winsock. */
    private const TIMED_OUT = [110, 60, 10060];

    /**
     * Errors a server still starting or a network still coming up gives, of Linux, BSD and macOS, and Winsock:
     * `ECONNREFUSED`, `ECONNRESET`, `ECONNABORTED`, `EHOSTUNREACH`, `ENETUNREACH`.
     */
    private const RETRYABLE = [
        111, 61, 10061,
        104, 54, 10054,
        103, 53, 10053,
        113, 65, 10065,
        101, 51, 10051,
    ];

    /**
     * A name lookup that may succeed later, `EAI_AGAIN`. PHP gives a failed lookup no error number, only the
     * message, so it is told from the English messages of glibc, musl and BSD; a localized one, as of Windows, is not.
     */
    private const TEMPORARY_LOOKUP = '/temporary failure in name resolution|eai_again|try again/i';

    /**
     * A failed connect, told retryable or not by the socket error.
     *
     * @param int $errorCode The socket error number of `stream_socket_client()`, 0 for none.
     */
    public static function connectFailure(string $url, int $errorCode, string $errorMessage): ConnectionFailed
    {
        $timedOut = \in_array($errorCode, self::TIMED_OUT, true) || \stripos($errorMessage, 'timed out') !== false;

        return new ConnectionFailed(
            \sprintf('Unable to connect to %s: %s', $url, $errorMessage === '' ? "error {$errorCode}" : $errorMessage),
            timedOut: $timedOut,
            // A host name that is not known or a TLS failure stays so: polling would only run out its time
            unreachable: $timedOut
                || \in_array($errorCode, self::RETRYABLE, true)
                || \preg_match(self::TEMPORARY_LOOKUP, $errorMessage) === 1,
        );
    }

    #[\Override]
    public function send(Request $request): Response
    {
        $deadline = \microtime(true) + $request->timeout;
        [$scheme, $host, $port, $target] = self::parseUrl($request->url);
        $stream = self::connect($scheme, $host, $port, $request);
        try {
            $head = "POST {$target} HTTP/1.1\r\nHost: {$host}:{$port}\r\n";
            foreach ($request->headers as $name => $value) {
                $head .= "{$name}: {$value}\r\n";
            }
            $head .= 'Content-Length: ' . \strlen($request->body) . "\r\nConnection: close\r\n\r\n";
            // No half-close after the request: a server may take it for a disconnect and stop a wait
            self::write($stream, $head . $request->body, $deadline, $request->url);

            $reader = new SocketReader($stream, $deadline, $request->url);
            do {
                [$status, $headers] = self::readHead($reader, $request->url);
            } while ($status < 200);

            $chunks = self::body($reader, $headers, $status, $request->url);
            // An error status keeps its body for the message: no answer is looked for in it
            if ($status === 200 && self::isEventStream($headers['content-type'] ?? '')) {
                return new Response($status, $headers, self::findMessage($chunks, $request->id, $request->url));
            }

            $body = '';
            foreach ($chunks as $chunk) {
                $body .= $chunk;
            }

            return new Response($status, $headers, $body);
        } finally {
            Silently::run(static fn(): bool => \fclose($stream));
        }
    }

    /**
     * @return array{'http'|'https', non-empty-string, int, non-empty-string}
     */
    private static function parseUrl(string $url): array
    {
        $parts = \parse_url($url);
        $parts === false and $parts = [];
        $scheme = \strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        ($scheme === 'http' || $scheme === 'https') && $host !== '' or throw new ConnectionFailed(
            "The MCP endpoint `{$url}` is no http:// or https:// URL.",
            unreachable: false,
        );
        $path = $parts['path'] ?? '';
        $target = $path === '' ? '/' : $path;
        isset($parts['query']) and $target .= '?' . $parts['query'];

        return [$scheme, $host, $parts['port'] ?? ($scheme === 'https' ? 443 : 80), $target];
    }

    /**
     * @param non-empty-string $host
     *
     * @return resource
     */
    private static function connect(string $scheme, string $host, int $port, Request $request): mixed
    {
        $context = \stream_context_create(['ssl' => ['peer_name' => \trim($host, '[]'), 'SNI_enabled' => true]]);
        $timeout = \max(0.001, $request->timeout);
        $errorCode = 0;
        $errorMessage = '';
        $stream = Silently::run(static function () use ($scheme, $host, $port, $timeout, $context, &$errorCode, &$errorMessage): mixed {
            return \stream_socket_client(
                ($scheme === 'https' ? 'tls' : 'tcp') . "://{$host}:{$port}",
                $errorCode,
                $errorMessage,
                $timeout,
                \STREAM_CLIENT_CONNECT,
                $context,
            );
        });
        if (\is_resource($stream)) {
            return $stream;
        }

        throw self::connectFailure($request->url, $errorCode, $errorMessage);
    }

    /**
     * @param resource $stream
     */
    private static function write(mixed $stream, string $data, float $deadline, string $url): void
    {
        while ($data !== '') {
            $left = (int) (($deadline - \microtime(true)) * 1_000_000.0);
            $left > 0 or throw new ConnectionFailed("Sending the request to {$url} took too long.", timedOut: true);
            Silently::run(static fn(): bool => \stream_set_timeout($stream, \intdiv($left, 1_000_000), $left % 1_000_000));
            $written = Silently::run(static fn(): int|false => \fwrite($stream, $data));
            if ($written === false || $written === 0) {
                /** @var array{timed_out: bool} $meta */
                $meta = \stream_get_meta_data($stream);
                throw $meta['timed_out']
                    ? new ConnectionFailed("Sending the request to {$url} took too long.", timedOut: true)
                    : new ConnectionFailed("Unable to send the request to {$url}.");
            }
            $data = \substr($data, $written);
        }
    }

    /**
     * @return array{int, array<lowercase-string, string>}
     */
    private static function readHead(SocketReader $reader, string $url): array
    {
        $line = $reader->line();
        $line ?? throw new ConnectionFailed("{$url} closed the connection without an answer.");
        \preg_match('#^HTTP/\d(?:\.\d)? (\d{3})#', $line, $match) === 1 or throw new ConnectionFailed(
            "{$url} answered something else than HTTP: " . \substr($line, 0, 100),
            unreachable: false,
        );

        $headers = [];
        while (($line = $reader->line() ?? throw self::cut($url)) !== '') {
            [$name, $value] = \explode(':', $line, 2) + [1 => ''];
            $name = \strtolower(\trim($name));
            $value = \trim($value);
            $headers[$name] = isset($headers[$name]) ? "{$headers[$name]}, {$value}" : $value;
        }

        return [(int) $match[1], $headers];
    }

    /**
     * The decoded body, in pieces as they arrive.
     *
     * @param array<lowercase-string, string> $headers
     *
     * @return \Generator<int, string>
     */
    private static function body(SocketReader $reader, array $headers, int $status, string $url): \Generator
    {
        if ($status === 204 || $status === 304) {
            return;
        }

        $codings = \array_map('trim', \explode(',', \strtolower($headers['transfer-encoding'] ?? '')));
        if (\end($codings) === 'chunked') {
            while (true) {
                $line = $reader->line() ?? throw self::cut($url);
                $size = \trim(\explode(';', $line, 2)[0]);
                \preg_match('/^[0-9a-f]{1,15}$/i', $size) === 1 or throw self::malformed($url);
                $size = (int) \hexdec($size);
                if ($size === 0) {
                    // The trailer, up to the empty line
                    while (($line = $reader->line()) !== null && $line !== '');
                    return;
                }
                yield $reader->bytes($size);
                $reader->line() === '' or throw self::malformed($url);
            }
        }

        if (isset($headers['content-length'])) {
            $left = (int) $headers['content-length'];
            while ($left > 0) {
                $part = $reader->some($left) ?? throw self::cut($url);
                $left -= \strlen($part);
                yield $part;
            }

            return;
        }

        while (($part = $reader->some()) !== null) {
            yield $part;
        }
    }

    /**
     * Reads the events until the one that answers the request, so a stream the server keeps open after it does not
     * hold the client.
     *
     * @param \Generator<int, string> $chunks
     *
     * @return string The `data` of the answer; empty for a notification.
     *
     * @throws ConnectionFailed When the stream ends without the answer, as a server that broke off.
     */
    private static function findMessage(\Generator $chunks, ?int $id, string $url): string
    {
        if ($id === null) {
            return '';
        }

        $events = new EventStream();
        foreach ($chunks as $chunk) {
            foreach ($events->feed($chunk) as $data) {
                if (\trim($data) === '') {
                    continue;
                }

                /** @var mixed $message */
                $message = \json_decode($data, true);
                if (!\is_array($message)) {
                    continue;
                }

                /** @var mixed $messageId */
                $messageId = $message['id'] ?? null;
                // An error without an ID answers a request the server could not read: this one
                if ($messageId === $id && (\array_key_exists('result', $message) || \array_key_exists('error', $message))
                    || $messageId === null && \array_key_exists('error', $message)
                ) {
                    return $data;
                }
            }
        }

        throw new ConnectionFailed("{$url} closed the event stream before the answer.");
    }

    private static function isEventStream(string $contentType): bool
    {
        return \strtolower(\trim(\explode(';', $contentType, 2)[0])) === 'text/event-stream';
    }

    private static function malformed(string $url): ConnectionFailed
    {
        return new ConnectionFailed("{$url} sent a malformed chunked body.", unreachable: false);
    }

    private static function cut(string $url): ConnectionFailed
    {
        return new ConnectionFailed("The connection to {$url} closed in the middle of the answer.");
    }
}
