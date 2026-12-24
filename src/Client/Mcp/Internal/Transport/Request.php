<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal\Transport;

/**
 * One `POST` of a JSON-RPC message to the MCP endpoint.
 *
 * @internal
 */
final class Request
{
    /**
     * @param non-empty-string $url The endpoint, as `http://127.0.0.1:8000/mcp`.
     * @param array<non-empty-string, string> $headers Every header the request carries, `Content-Type` among them.
     * @param string $body The JSON-RPC message.
     * @param int|null $id The JSON-RPC `id` of a request, to find its answer in an event stream; null for a
     *        notification.
     * @param float $timeout Seconds for the whole exchange: connecting, sending, and reading the answer.
     */
    public function __construct(
        public readonly string $url,
        public readonly array $headers,
        public readonly string $body,
        public readonly ?int $id,
        public readonly float $timeout,
    ) {}
}
