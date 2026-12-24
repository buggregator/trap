<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Mcp\Exception\AuthenticationFailed;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Transport;

/**
 * JSON-RPC over one MCP endpoint, with the state a client and its `withTimeout()` copies share: the handshake, the
 * session and the tool list.
 *
 * @see spec/mcp/transport.md
 *
 * @internal
 */
final class Connection
{
    /** The protocol version the client asks for in `initialize`. */
    public const PROTOCOL = '2025-11-25';

    /** The negotiated versions the client takes; `2025-03-26` has no `structuredContent`. */
    public const PROTOCOLS = ['2025-11-25', '2025-06-18'];

    /** The contract versions the client reads; `0`, the draft, has no error kinds. */
    public const CONTRACTS = ['1'];

    /** The `_meta` key of the result of `initialize` with the contract version. */
    public const CONTRACT_META = 'buggregator.dev/contract';

    private const JSON = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;

    private int $lastId = 0;

    /** Only a successful handshake is kept. */
    private ?Handshake $handshake = null;

    /** @var list<string>|null */
    private ?array $tools = null;

    /**
     * @param non-empty-string $url
     * @param non-empty-string|null $token
     */
    public function __construct(
        public readonly string $url,
        private readonly ?string $token,
        private readonly Transport $transport,
    ) {}

    /**
     * Runs the handshake anew: `initialize`, then `notifications/initialized`.
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     */
    public function handshake(float $timeout): Handshake
    {
        $this->handshake = null;
        $this->tools = null;
        [$id, $response] = $this->post('initialize', [
            'protocolVersion' => self::PROTOCOL,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'buggregator-trap-client', 'version' => Version::get()],
        ], $timeout, null);
        try {
            $result = $this->result($response, $id);
        } catch (RpcFailure $rpcFailure) {
            throw new UnsupportedServer(
                "{$this->url} refused the MCP handshake with JSON-RPC error {$rpcFailure->getCode()}: {$rpcFailure->getMessage()}",
                $rpcFailure->getCode(),
                $rpcFailure,
            );
        }

        $info = Data::array($result, 'serverInfo', 'the result of `initialize`');
        /** @var mixed $name */
        $name = $info['name'] ?? null;
        /** @var mixed $version */
        $version = $info['version'] ?? null;
        $server = \sprintf(
            '%s %s at %s',
            \is_string($name) ? $name : 'An unnamed server',
            \is_string($version) ? $version : '(no version)',
            $this->url,
        );
        /** @var mixed $protocol */
        $protocol = $result['protocolVersion'] ?? null;
        /** @var mixed $contract */
        $contract = Data::array($result, '_meta', 'the result of `initialize`')[self::CONTRACT_META] ?? null;
        \is_string($protocol) && \in_array($protocol, self::PROTOCOLS, true) or throw new UnsupportedServer(\sprintf(
            '%s speaks MCP protocol %s; the client speaks %s.',
            $server,
            \is_string($protocol) ? $protocol : '(none given)',
            \implode(', ', self::PROTOCOLS),
        ));
        \is_string($contract) && \in_array($contract, self::CONTRACTS, true) or throw new UnsupportedServer(\sprintf(
            '%s %s; the client reads contract %s. Use a Trap or a Buggregator Server that implements it.',
            $server,
            \is_string($contract)
                ? "implements the Buggregator MCP contract {$contract}"
                : 'implements no version of the Buggregator MCP contract',
            \implode(', ', self::CONTRACTS),
        ));

        $sessionId = $response->header('Mcp-Session-Id');
        $handshake = new Handshake(
            $protocol,
            $contract,
            \is_string($name) ? $name : '',
            \is_string($version) ? $version : '',
            $sessionId === null || $sessionId === '' ? null : $sessionId,
        );

        [, $response] = $this->post('notifications/initialized', null, $timeout, $handshake, notification: true);
        $this->check($response);
        $response->status === 202 || $response->status === 200 or throw $this->unexpected($response);

        return $this->handshake = $handshake;
    }

    /**
     * The kept handshake, or a new one.
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     */
    public function ready(float $timeout): Handshake
    {
        return $this->handshake ?? $this->handshake($timeout);
    }

    /**
     * Sends a request and returns its result. A `404` to a request of a session means the server dropped the
     * session: the handshake runs again once, and the request is repeated.
     *
     * @param array<array-key, mixed>|\stdClass $params
     *
     * @return array<array-key, mixed>
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     * @throws RpcFailure
     */
    public function request(string $method, array|\stdClass $params, float $timeout): array
    {
        $handshake = $this->ready($timeout);
        [$id, $response] = $this->post($method, $params, $timeout, $handshake);
        if ($response->status === 404 && $handshake->sessionId !== null) {
            [$id, $response] = $this->post($method, $params, $timeout, $this->handshake($timeout));
        }

        return $this->result($response, $id);
    }

    /**
     * The names of the tools the server lists, read once.
     *
     * @return list<string>
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     */
    public function tools(float $timeout): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }

        $names = [];
        $cursor = null;
        do {
            try {
                $result = $this->request('tools/list', $cursor === null ? new \stdClass() : ['cursor' => $cursor], $timeout);
            } catch (RpcFailure $e) {
                throw new ProtocolError("`tools/list` failed: {$e->getMessage()}", $e->getCode(), $e);
            }
            foreach (Data::objects($result, 'tools', 'the result of `tools/list`') as $tool) {
                $names[] = Data::string($tool, 'name', 'a tool of `tools/list`');
            }
            $cursor = Data::optionalString($result, 'nextCursor', 'the result of `tools/list`');
        } while ($cursor !== null && $cursor !== '');

        return $this->tools = $names;
    }

    private function start(string $body): string
    {
        return \strlen($body) > 200 ? \substr($body, 0, 200) . '...' : $body;
    }

    /**
     * @param array<array-key, mixed>|\stdClass|null $params Null for none.
     *
     * @return array{int|null, Response}
     *
     * @throws ConnectionFailed
     */
    private function post(
        string $method,
        array|\stdClass|null $params,
        float $timeout,
        ?Handshake $handshake,
        bool $notification = false,
    ): array {
        $id = $notification ? null : ++$this->lastId;
        $message = ['jsonrpc' => '2.0'] + ($id === null ? [] : ['id' => $id]) + ['method' => $method];
        $params === null or $message['params'] = $params;

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ];
        $this->token === null or $headers['Authorization'] = "Bearer {$this->token}";
        if ($handshake instanceof Handshake) {
            $handshake->sessionId === null or $headers['Mcp-Session-Id'] = $handshake->sessionId;
            $headers['MCP-Protocol-Version'] = $handshake->protocolVersion;
        }

        try {
            $body = \json_encode($message, self::JSON);
        } catch (\JsonException $jsonException) {
            throw new \InvalidArgumentException("The params of `{$method}` can't be encoded as JSON: {$jsonException->getMessage()}", 0, $jsonException);
        }

        return [$id, $this->transport->send(new Request($this->url, $headers, $body, $id, $timeout))];
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws RpcFailure
     */
    private function result(Response $response, ?int $id): array
    {
        $this->check($response);
        $response->status === 200 or throw $this->unexpected($response);

        /** @var mixed $message */
        $message = \json_decode($response->body, true);
        \is_array($message) && ($message['id'] ?? null) === $id or throw new ProtocolError(
            "{$this->url} answered with no JSON-RPC response: " . $this->start($response->body),
        );

        /** @var mixed $error */
        $error = $message['error'] ?? null;
        if (\is_array($error)) {
            /** @var mixed $code */
            $code = $error['code'] ?? null;
            /** @var mixed $text */
            $text = $error['message'] ?? null;
            throw new RpcFailure(\is_string($text) ? $text : '(no message)', \is_int($code) ? $code : 0, $error['data'] ?? null);
        }

        /** @var mixed $result */
        $result = $message['result'] ?? null;
        \is_array($result) or throw new ProtocolError(
            "{$this->url} answered with no JSON-RPC result: " . $this->start($response->body),
        );

        return $result;
    }

    /**
     * @throws AuthenticationFailed
     */
    private function check(Response $response): void
    {
        if ($response->status !== 401) {
            return;
        }

        throw $this->token === null
            ? new AuthenticationFailed(
                "{$this->url} asks for a token: pass it to trap()::client() or set TRAP_MCP_TOKEN.",
                tokenSent: false,
            )
            : new AuthenticationFailed("{$this->url} refused the token.", tokenSent: true);
    }

    private function unexpected(Response $response): ConnectionFailed
    {
        $body = \trim($response->body);

        return new ConnectionFailed(
            "{$this->url} answered HTTP {$response->status}" . ($body === '' ? '.' : ': ' . $this->start($body)),
            $response->status,
        );
    }
}
