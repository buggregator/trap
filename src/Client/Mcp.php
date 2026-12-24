<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client;

use Buggregator\Trap\Client\Mcp\Event\Event;
use Buggregator\Trap\Client\Mcp\Event\EventQuery;
use Buggregator\Trap\Client\Mcp\Exception\AuthenticationFailed;
use Buggregator\Trap\Client\Mcp\Exception\CallFailed;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\CallResult;
use Buggregator\Trap\Client\Mcp\Internal\Connection;
use Buggregator\Trap\Client\Mcp\Internal\Data;
use Buggregator\Trap\Client\Mcp\Internal\Limits;
use Buggregator\Trap\Client\Mcp\Internal\Transport\StreamTransport;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Transport;
use Buggregator\Trap\Client\Mcp\Log\LogQuery;
use Buggregator\Trap\Client\Mcp\Mark;
use Buggregator\Trap\Client\Mcp\Process;
use Buggregator\Trap\Client\Mcp\ServerInfo;
use Buggregator\Trap\Client\Mcp\Trace\TraceQuery;
use Buggregator\Trap\Client\Mcp\Trace\TraceTree;

/**
 * A client of the Buggregator MCP contract: reads what an application sent to Trap or Buggregator Server, for tests
 * and scripts. Built by {@see TrapHandle::client()}, or {@see Process::client()} for a Trap of a suite's own.
 *
 * ```php
 * $mcp = trap()::client();
 * $mark = $mcp->mark();
 * // ... run the code under test
 * $mails = $mcp->events()->since($mark)->type('smtp')->waitFor();
 * ```
 *
 * @see spec/mcp/README.md
 */
final class Mcp
{
    public const DEFAULT_URL = 'http://127.0.0.1:8000/mcp';

    private function __construct(
        private readonly Caller $caller,
    ) {}

    /**
     * Builds a client; connects on the first call that needs the server, so a test can build it before Trap is up.
     *
     * @internal Use {@see TrapHandle::client()}.
     *
     * @param string|null $url The MCP endpoint; else `TRAP_MCP_URL`, else {@see DEFAULT_URL}.
     * @param string|null $token The token the server asks for; else `TRAP_MCP_TOKEN`, the variable Trap reads it from.
     * @param float $timeout Seconds to wait for an answer beyond the time the server is asked to spend, and the
     *        default length of a wait.
     * @param Transport|null $transport @internal For the tests of the client.
     *
     * @throws \InvalidArgumentException For a URL other than http:// or https://, or a timeout of 0 or less.
     */
    public static function create(
        ?string $url = null,
        ?string $token = null,
        float $timeout = 5.0,
        ?Transport $transport = null,
    ): self {
        $url ??= self::env('TRAP_MCP_URL') ?? self::DEFAULT_URL;
        $parts = \parse_url($url);
        \is_array($parts) && \in_array(\strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && ($parts['host'] ?? '') !== ''
            or throw new \InvalidArgumentException("The MCP URL must be an http:// or https:// URL, got `{$url}`.");
        /** @var non-empty-string $url */
        $token ??= self::env('TRAP_MCP_TOKEN');

        return new self(new Caller(
            new Connection($url, $token === '' ? null : $token, $transport ?? new StreamTransport()),
            self::checkTimeout($timeout),
        ));
    }

    /**
     * Runs the handshake each time, so after Trap stops or restarts it tells; a caller polls it while Trap starts.
     *
     * @return bool False only while the server can't be reached: the connection is refused, reset or timed out, the
     *         host or network is unreachable, a name lookup fails for now, no answer comes within the timeout, or a
     *         proxy in front of a server still starting answers `502`, `503` or `504`. A name lookup that fails for
     *         now is told from the English messages of glibc, musl and BSD only; elsewhere, as on Windows, it throws.
     *
     * @throws AuthenticationFailed The server asks for another token.
     * @throws ConnectionFailed Retrying can't help: another status than `200`, as `404` of Trap without `--mcp`; a
     *         host name that is not known; a TLS failure.
     * @throws ProtocolError The answer is no JSON-RPC response, as a web page on a wrong path.
     * @throws UnsupportedServer The server implements no contract version or protocol version the client reads.
     */
    public function isReady(): bool
    {
        try {
            $this->caller->connection->handshake($this->caller->timeout);
        } catch (ConnectionFailed $connectionFailed) {
            if ($connectionFailed instanceof AuthenticationFailed || !$connectionFailed->isUnreachable()) {
                throw $connectionFailed;
            }

            return false;
        }

        return true;
    }

    /**
     * What the server told of itself. Runs the handshake if none is kept, and throws where {@see isReady()} returns
     * false.
     *
     * @throws McpException
     */
    public function server(): ServerInfo
    {
        $connection = $this->caller->connection;
        $timeout = $this->caller->timeout;
        $handshake = $connection->ready($timeout);

        return new ServerInfo(
            $handshake->serverName,
            $handshake->serverVersion,
            $handshake->protocolVersion,
            $handshake->contract,
            static fn(): array => $connection->tools($timeout),
        );
    }

    /**
     * A client for the next calls with another timeout; this one keeps its own. The two share the handshake, the
     * session and the tool list.
     *
     * @throws \InvalidArgumentException For a timeout of 0 or less.
     */
    public function withTimeout(float $timeout): self
    {
        return new self(new Caller($this->caller->connection, self::checkTimeout($timeout)));
    }

    /**
     * Calls any tool, as one the client has no method for. The answer may take the client's timeout plus the
     * server's scan limit, and for a `*_wait` tool the wait it asks for too, up to 50 seconds. A tool that waits
     * under another name, as `xdebug_continue` with `wait` or the old `wait_for_events`, gets no wait time: call
     * it through {@see withTimeout()}.
     *
     * @internal Its result is to become a future; the queries call it.
     *
     * @param array<non-empty-string, mixed> $arguments Sent as a JSON object, `{}` when empty.
     *
     * @throws CallFailed The server refused or failed the call; a subclass tells the kind.
     * @throws McpException
     */
    public function call(string $tool, array $arguments = []): CallResult
    {
        // Any tool may scan; a `*_wait` tool waits as long as asked, 30 seconds by default
        $serverTime = Limits::SCAN;
        if (\str_ends_with($tool, '_wait')) {
            /** @var mixed $wait */
            $wait = $arguments['timeout'] ?? null;
            $serverTime += \min(\is_int($wait) || \is_float($wait) ? \max(0.0, (float) $wait) : 30.0, Limits::WAIT);
        }

        return $this->caller->call($tool, $arguments, $serverTime);
    }

    /**
     * The cursors of now of the events, the traces and the logs: three short calls.
     *
     * @throws McpException
     */
    public function mark(): Mark
    {
        return new Mark(
            $this->cursorOfNow('events_list'),
            $this->cursorOfNow('traces_list'),
            $this->cursorOfNow('logs_list'),
        );
    }

    /**
     * A query of events, of all of them until filtered.
     */
    public function events(): EventQuery
    {
        return new EventQuery($this->caller);
    }

    /**
     * A query of traces, of all of them until filtered.
     */
    public function traces(): TraceQuery
    {
        return new TraceQuery($this->caller);
    }

    /**
     * A query of the log lines of every source, of all of them until filtered.
     */
    public function logs(): LogQuery
    {
        return new LogQuery($this->caller);
    }

    /**
     * Reads one trace by its ID, as its spans, errors and repeated queries. The ID matches in any case.
     *
     * @param int $maxSpans The most spans, the earliest first: 1 to 2 000. A tree cut there has
     *        {@see TraceTree::$spansOmitted}.
     *
     * @throws NotFound No trace of the ID: pushed out by newer ones, cleared, or mistyped.
     * @throws McpException
     */
    public function trace(string $traceId, int $maxSpans = 2_000): TraceTree
    {
        return TraceTree::get($this->caller, $traceId, null, $maxSpans);
    }

    /**
     * Reads one trace by its ID, or null when there is none.
     *
     * @throws McpException
     */
    public function findTrace(string $traceId, int $maxSpans = 2_000): ?TraceTree
    {
        try {
            return $this->trace($traceId, $maxSpans);
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * Reads one event by its UUID, with its {@see Event::payload()}. The event has no {@see Event::$text}:
     * {@see Event::read()} gives it.
     *
     * @throws NotFound No event of the UUID: deleted, pushed out by newer ones, or mistyped.
     * @throws McpException
     */
    public function event(string $uuid): Event
    {
        return Event::get($this->caller, $uuid);
    }

    /**
     * Reads one event by its UUID, or null when there is none.
     *
     * @throws McpException
     */
    public function findEvent(string $uuid): ?Event
    {
        try {
            return $this->event($uuid);
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * The first non-empty value of `$_SERVER`, `$_ENV` and `getenv()`: dotenv loaders and test configs often fill
     * only the superglobals. The process environment is configuration the user owns, as an argument of
     * {@see create()} is.
     *
     * @return non-empty-string|null
     *
     * @psalm-taint-escape ssrf
     */
    private static function env(string $name): ?string
    {
        foreach ([$_SERVER[$name] ?? null, $_ENV[$name] ?? null, \getenv($name)] as $value) {
            if (\is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private static function checkTimeout(float $timeout): float
    {
        $timeout > 0.0 && \is_finite($timeout) or throw new \InvalidArgumentException(
            "The timeout must be a number of seconds above 0, got {$timeout}.",
        );

        return $timeout;
    }

    /**
     * @return non-empty-string
     *
     * @throws McpException
     */
    private function cursorOfNow(string $tool): string
    {
        $answer = $this->caller->structured($tool, ['limit' => 0], Limits::SCAN);
        $cursor = Data::string($answer, 'cursor', "the result of `{$tool}`");
        $cursor === '' and throw new ProtocolError("`{$tool}` returned an empty cursor.");

        return $cursor;
    }
}
