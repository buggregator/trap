<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client;

use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Event\EventQuery;
use Buggregator\Trap\Client\Api\Exception\ApiException;
use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Connection;
use Buggregator\Trap\Client\Api\Internal\Reader;
use Buggregator\Trap\Client\Api\Internal\Transport\StreamTransport;
use Buggregator\Trap\Client\Api\Internal\Transport\Transport;
use Buggregator\Trap\Client\Api\Log\LogQuery;
use Buggregator\Trap\Client\Api\Mark;
use Buggregator\Trap\Client\Api\Process;
use Buggregator\Trap\Client\Api\ServerInfo;
use Buggregator\Trap\Client\Api\Trace\TraceQuery;
use Buggregator\Trap\Client\Api\Trace\TraceTree;

/**
 * A client of the HTTP API of Trap: reads what an application sent to Trap, for tests and scripts. Built by
 * {@see TrapHandle::client()}, or {@see Process::client()} for a Trap of a suite's own.
 *
 * ```php
 * $api = trap()::client();
 * $mark = $api->mark();
 * // ... run the code under test
 * $mails = $api->events()->since($mark)->type('smtp')->waitFor();
 * ```
 */
final class Api
{
    public const DEFAULT_URL = 'http://127.0.0.1:8000';

    private function __construct(
        private readonly Caller $caller,
    ) {}

    /**
     * Builds a client; reads the server on the first call that needs it, so a test can build it before Trap is up.
     *
     * @internal Use {@see TrapHandle::client()}.
     *
     * @param string|null $url The root of Trap's HTTP API, as `http://127.0.0.1:8000`; a path in it prefixes the
     *        routes, as of a reverse proxy. Else `TRAP_URL`, else {@see DEFAULT_URL}.
     * @param float $timeout Seconds to wait for an answer beyond the time the server is asked to spend, and the
     *        default length of a wait.
     * @param Transport|null $transport @internal For the tests of the client.
     *
     * @throws \InvalidArgumentException For a URL other than http:// or https:// with a host, or with a query or a
     *         fragment; for a timeout of 0 or less.
     */
    public static function create(
        ?string $url = null,
        float $timeout = 5.0,
        ?Transport $transport = null,
    ): self {
        $url ??= self::env('TRAP_URL') ?? self::DEFAULT_URL;
        $parts = \parse_url($url);
        \is_array($parts)
            && \in_array(\strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            or throw new \InvalidArgumentException(
                "The URL of Trap must be an http:// or https:// URL without a query, as http://127.0.0.1:8000, got `{$url}`.",
            );
        $root = \rtrim($url, '/');
        /** @var non-empty-string $root */

        return new self(new Caller(
            new Connection($root, $transport ?? new StreamTransport()),
            self::checkTimeout($timeout),
        ));
    }

    /**
     * Reads the settings of the server each time, so after Trap stops or restarts it tells; a caller polls it while
     * Trap starts.
     *
     * @return bool False only while the server can't be reached: the connection is refused, reset or timed out, the
     *         host or network is unreachable, a name lookup fails for now, no answer comes within the timeout, or a
     *         proxy in front of a server still starting answers `502`, `503` or `504`. A name lookup that fails for
     *         now is told from the English messages of glibc, musl and BSD only; elsewhere, as on Windows, it throws.
     *
     * @throws ConnectionFailed Retrying can't help: another status than `200` or `404`; a host name that is not
     *         known; a TLS failure.
     * @throws ProtocolError The settings are no JSON object, as a web page on a wrong path.
     * @throws UnsupportedServer `404` to the settings, as of a Trap before 1.31 without `--ui`, or a server that
     *         implements no version of the HTTP API the client reads.
     */
    public function isReady(): bool
    {
        try {
            $this->caller->connection->settings($this->caller->timeout);
        } catch (ConnectionFailed $connectionFailed) {
            $connectionFailed->isUnreachable() or throw $connectionFailed;

            return false;
        }

        return true;
    }

    /**
     * What the server told of itself. Reads its settings if none are kept, and throws where {@see isReady()} returns
     * false.
     *
     * @throws ApiException
     */
    public function server(): ServerInfo
    {
        $settings = $this->caller->connection->ready($this->caller->timeout);

        return new ServerInfo($settings->version, $settings->api);
    }

    /**
     * A client for the next calls with another timeout; this one keeps its own. The two share the settings read.
     *
     * @throws \InvalidArgumentException For a timeout of 0 or less.
     */
    public function withTimeout(float $timeout): self
    {
        return new self(new Caller($this->caller->connection, self::checkTimeout($timeout)));
    }

    /**
     * The cursor of now of the events, the traces and the logs: one request.
     *
     * @throws ApiException
     */
    public function mark(): Mark
    {
        $cursor = Reader::cursorOfNow($this->caller);

        return new Mark($cursor, $cursor, $cursor);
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
     * @throws ApiException
     */
    public function trace(string $traceId, int $maxSpans = 2_000): TraceTree
    {
        return TraceTree::get($this->caller, $traceId, null, $maxSpans);
    }

    /**
     * Reads one trace by its ID, or null when there is none.
     *
     * @throws ApiException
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
     * @throws ApiException
     */
    public function event(string $uuid): Event
    {
        return Event::get($this->caller, $uuid);
    }

    /**
     * Reads one event by its UUID, or null when there is none.
     *
     * @throws ApiException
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
}
