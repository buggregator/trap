<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client;

use Buggregator\Trap\Client\Mcp\Event;
use Buggregator\Trap\Client\Mcp\EventQuery;
use Buggregator\Trap\Client\Mcp\Exception\AuthenticationFailed;
use Buggregator\Trap\Client\Mcp\Exception\CallFailed;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\InvalidArgument;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\ToolFailed;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedTool;
use Buggregator\Trap\Client\Mcp\Internal\Connection;
use Buggregator\Trap\Client\Mcp\Internal\Data;
use Buggregator\Trap\Client\Mcp\Internal\Limits;
use Buggregator\Trap\Client\Mcp\Internal\RpcFailure;
use Buggregator\Trap\Client\Mcp\Mark;
use Buggregator\Trap\Client\Mcp\Result;
use Buggregator\Trap\Client\Mcp\ServerInfo;
use Buggregator\Trap\Client\Mcp\Transport;
use Buggregator\Trap\Client\Mcp\Transport\StreamTransport;

/**
 * A client of the Buggregator MCP contract: reads what an application sent to Trap or Buggregator Server, for tests
 * and scripts.
 *
 * ```php
 * $mcp = Mcp::create();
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

    /** The `_meta` key of the kind of a failed tool call. */
    private const ERROR_META = 'buggregator.dev/error';

    private const KINDS = [
        CallFailed::INVALID_ARGUMENT,
        CallFailed::NOT_FOUND,
        CallFailed::LIMIT_EXCEEDED,
        CallFailed::UNAVAILABLE,
        CallFailed::INTERNAL,
    ];

    private function __construct(
        private readonly Connection $connection,
        private readonly float $timeout,
    ) {}

    /**
     * Builds a client; connects on the first call that needs the server, so a test can build it before Trap is up.
     *
     * @param string|null $url The MCP endpoint; else `TRAP_MCP_URL`, else {@see DEFAULT_URL}.
     * @param string|null $token The token the server asks for; else `TRAP_MCP_TOKEN`, the variable Trap reads it from.
     * @param float $timeout Seconds to wait for an answer beyond the time the server is asked to spend, and the
     *        default length of a wait.
     * @param Transport|null $transport Another way to send the requests, as a fake one in tests.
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

        return new self(
            new Connection($url, $token === '' ? null : $token, $transport ?? new StreamTransport()),
            self::checkTimeout($timeout),
        );
    }

    /**
     * Runs the handshake each time, so after Trap stops or restarts it tells; a caller polls it while Trap starts.
     *
     * @return bool False only while the server can't be reached: no connection, no answer within the timeout, or
     *         `502`, `503` or `504` of a proxy in front of a server still starting.
     *
     * @throws AuthenticationFailed The server asks for another token.
     * @throws ConnectionFailed The server answered another status than `200`, as `404` of Trap without `--mcp`.
     * @throws ProtocolError The answer is no JSON-RPC response, as a web page on a wrong path.
     * @throws UnsupportedServer The server implements no contract version or protocol version the client reads.
     */
    public function isReady(): bool
    {
        try {
            $this->connection->handshake($this->timeout);
        } catch (ConnectionFailed $e) {
            if ($e instanceof AuthenticationFailed || !$e->isUnreachable()) {
                throw $e;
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
        $handshake = $this->connection->ready($this->timeout);
        $connection = $this->connection;
        $timeout = $this->timeout;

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
        return new self($this->connection, self::checkTimeout($timeout));
    }

    /**
     * Seconds to wait for an answer beyond the time the server is asked to spend; the default length of a wait.
     */
    public function timeout(): float
    {
        return $this->timeout;
    }

    /**
     * Calls any tool, as one the client has no method for.
     *
     * @param array<non-empty-string, mixed> $arguments Sent as a JSON object, `{}` when empty.
     *
     * @throws CallFailed The server refused or failed the call; a subclass tells the kind.
     * @throws McpException
     */
    public function call(string $tool, array $arguments = []): Result
    {
        return $this->callTool($tool, $arguments);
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
        return new EventQuery($this);
    }

    /**
     * Reads one event by its UUID. The event has no {@see Event::$text}: {@see Event::read()} gives it.
     *
     * @throws NotFound No event of the UUID: deleted, pushed out by newer ones, or mistyped.
     * @throws McpException
     */
    public function event(string $uuid): Event
    {
        $uuid === '' and throw new \InvalidArgumentException('The UUID of an event must not be empty.');

        // `events_list` has no UUID filter: the payload format is the one call that gives the fields by UUID
        return Event::fromArray($this->callStructured('event_get', ['uuid' => $uuid, 'format' => 'payload']), $this);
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
     * @internal Calls a tool with the HTTP timeout of this client plus the time the server may spend on it.
     *
     * @param array<array-key, mixed> $arguments
     * @param float $serverTime Seconds the server may spend: the wait asked for and its scan limit.
     *
     * @throws McpException
     */
    public function callTool(string $tool, array $arguments, float $serverTime = 0.0): Result
    {
        $tool === '' and throw new \InvalidArgumentException('The tool name must not be empty.');
        $arguments !== [] && \array_is_list($arguments) and throw new \InvalidArgumentException(
            'The arguments of a tool are an object: a map of names to values, not a list.',
        );

        $timeout = $this->timeout + $serverTime;
        try {
            $result = $this->connection->request('tools/call', [
                'name' => $tool,
                'arguments' => $arguments === [] ? new \stdClass() : $arguments,
            ], $timeout);
        } catch (RpcFailure $e) {
            throw $this->rpcFailure($e, $tool, $arguments, $timeout);
        }

        $where = "the result of `{$tool}`";
        /** @var mixed $structured */
        $structured = $result['structuredContent'] ?? null;
        $structured === null || \is_array($structured) or throw new ProtocolError("`structuredContent` of {$where} is no object.");
        $isError = Data::bool($result, 'isError', $where, false);
        $result = new Result(Data::objects($result, 'content', $where), $structured, Data::array($result, '_meta', $where));
        $isError and throw self::toolError($result, $tool, $arguments);

        return $result;
    }

    /**
     * @internal The `structuredContent` of a tool of the contract that always sends one.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @return array<array-key, mixed>
     *
     * @throws McpException
     */
    public function callStructured(string $tool, array $arguments, float $serverTime = 0.0): array
    {
        return $this->callTool($tool, $arguments, $serverTime)->structured
            ?? throw new ProtocolError("`{$tool}` returned no `structuredContent`.");
    }

    /**
     * @param non-empty-string $tool
     * @param array<array-key, mixed> $arguments
     */
    private static function toolError(Result $result, string $tool, array $arguments): CallFailed
    {
        /** @var mixed $kind */
        $kind = $result->meta[self::ERROR_META] ?? null;
        // An unknown or missing kind is `internal`: the list grows within a contract version
        $kind = \in_array($kind, self::KINDS, true) ? $kind : CallFailed::INTERNAL;
        $text = $result->text();
        $message = "`{$tool}` failed: " . ($text === '' ? '(no message)' : $text);

        return match ($kind) {
            CallFailed::INVALID_ARGUMENT => new InvalidArgument($message, 'tools/call', $tool, $arguments, $kind),
            CallFailed::NOT_FOUND => new NotFound($message, 'tools/call', $tool, $arguments, $kind),
            default => new ToolFailed($message, 'tools/call', $tool, $arguments, $kind),
        };
    }

    /**
     * The process environment is configuration the user owns, as an argument of {@see create()} is.
     *
     * @return non-empty-string|null
     *
     * @psalm-taint-escape ssrf
     */
    private static function env(string $name): ?string
    {
        // Dotenv loaders and test configs often fill only the superglobals
        /** @var mixed $value */
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? \getenv($name);

        return \is_string($value) && $value !== '' ? $value : null;
    }

    private static function checkTimeout(float $timeout): float
    {
        $timeout > 0.0 && \is_finite($timeout) or throw new \InvalidArgumentException(
            "The timeout must be a number of seconds above 0, got {$timeout}.",
        );

        return $timeout;
    }

    /**
     * JSON-RPC `-32602` stands both for an unknown tool and, from a server whose SDK checks the schema, for a bad
     * argument: the tool list tells them apart. It is never read before a call, as the renamed tools answer while
     * unlisted.
     *
     * @param non-empty-string $tool
     * @param array<array-key, mixed> $arguments
     *
     * @throws McpException
     */
    private function rpcFailure(RpcFailure $e, string $tool, array $arguments, float $timeout): McpException
    {
        if ($e->getCode() !== -32602) {
            return new ProtocolError("`{$tool}` failed with JSON-RPC error {$e->getCode()}: {$e->getMessage()}", $e->getCode(), $e);
        }

        return \in_array($tool, $this->connection->tools($timeout), true)
            ? new InvalidArgument("`{$tool}` failed: {$e->getMessage()}", 'tools/call', $tool, $arguments, CallFailed::INVALID_ARGUMENT, $e)
            : new UnsupportedTool("The server has no tool `{$tool}`: {$e->getMessage()}", 'tools/call', $tool, $arguments, CallFailed::INTERNAL, $e);
    }

    /**
     * @return non-empty-string
     *
     * @throws McpException
     */
    private function cursorOfNow(string $tool): string
    {
        $cursor = Data::string($this->callStructured($tool, ['limit' => 0], Limits::SCAN), 'cursor', "the result of `{$tool}`");
        $cursor === '' and throw new ProtocolError("`{$tool}` returned an empty cursor.");

        return $cursor;
    }
}
