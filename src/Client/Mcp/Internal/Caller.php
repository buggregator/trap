<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Mcp\CallResult;
use Buggregator\Trap\Client\Mcp\Exception\CallFailed;
use Buggregator\Trap\Client\Mcp\Exception\InvalidArgument;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\TooLarge;
use Buggregator\Trap\Client\Mcp\Exception\ToolFailed;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedTool;

/**
 * Tool calls with the timeout of one client: the client, its queries and its models call through it.
 *
 * @internal
 */
final class Caller
{
    /** The `_meta` key of the kind of a failed tool call. */
    private const ERROR_META = 'buggregator.dev/error';

    private const KINDS = [
        CallFailed::INVALID_ARGUMENT,
        CallFailed::NOT_FOUND,
        CallFailed::LIMIT_EXCEEDED,
        CallFailed::UNAVAILABLE,
        CallFailed::INTERNAL,
    ];

    /**
     * @param float $timeout Seconds to wait for an answer beyond the time the server is asked to spend; the default
     *        length of a wait.
     */
    public function __construct(
        public readonly Connection $connection,
        public readonly float $timeout,
    ) {}

    /**
     * Calls a tool with the HTTP timeout of the client plus the time the server may spend on it.
     *
     * @param array<array-key, mixed> $arguments
     * @param float $serverTime Seconds the server may spend: the wait asked for and its scan limit.
     *
     * @throws CallFailed
     * @throws McpException
     */
    public function call(string $tool, array $arguments, float $serverTime = 0.0): CallResult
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
        } catch (RpcFailure $rpcFailure) {
            throw $this->rpcFailure($rpcFailure, $tool, $arguments, $timeout);
        }

        $where = "the result of `{$tool}`";
        /** @var mixed $structured */
        $structured = $result['structuredContent'] ?? null;
        $structured === null || \is_array($structured) or throw new ProtocolError("`structuredContent` of {$where} is no object.");
        $isError = Data::bool($result, 'isError', $where, false);
        $result = new CallResult(Data::objects($result, 'content', $where), $structured, Data::array($result, '_meta', $where));
        $isError and throw $this->toolError($result, $tool, $arguments);

        return $result;
    }

    /**
     * The `structuredContent` of a tool of the contract that always sends one.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @return array<array-key, mixed>
     *
     * @throws McpException
     */
    public function structured(string $tool, array $arguments, float $serverTime = 0.0): array
    {
        return $this->call($tool, $arguments, $serverTime)->structured
            ?? throw new ProtocolError("`{$tool}` returned no `structuredContent`.");
    }

    /**
     * Reads a resource with `resources/read`, with the HTTP timeout of the client: the server scans nothing for it.
     *
     * @param non-empty-string $uri
     *
     * @return array<array-key, mixed> The result: `contents`.
     *
     * @throws NotFound No resource of the URI: JSON-RPC `-32002`.
     * @throws TooLarge JSON-RPC `-32603` with `data.size` and `data.limit`.
     * @throws McpException
     */
    public function resource(string $uri): array
    {
        try {
            return $this->connection->request('resources/read', ['uri' => $uri], $this->timeout);
        } catch (RpcFailure $rpcFailure) {
            $message = "`resources/read` failed: {$rpcFailure->getMessage()}";
            /** @var mixed $data */
            $data = $rpcFailure->data;
            /** @var mixed $size */
            $size = \is_array($data) ? $data['size'] ?? null : null;
            /** @var mixed $limit */
            $limit = \is_array($data) ? $data['limit'] ?? null : null;

            throw match (true) {
                $rpcFailure->getCode() === -32002 => new NotFound($message, 'resources/read', $uri, [], CallFailed::NOT_FOUND, $rpcFailure),
                $rpcFailure->getCode() === -32603 && \is_int($size) && \is_int($limit) => new TooLarge($message, $uri, $size, $limit, $rpcFailure),
                default => new ProtocolError("`resources/read` of {$uri} failed with JSON-RPC error {$rpcFailure->getCode()}: {$rpcFailure->getMessage()}", $rpcFailure->getCode(), $rpcFailure),
            };
        }
    }

    /**
     * @param non-empty-string $tool
     * @param array<array-key, mixed> $arguments
     */
    private function toolError(CallResult $result, string $tool, array $arguments): CallFailed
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
}
