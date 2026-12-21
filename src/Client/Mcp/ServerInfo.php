<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp\Exception\McpException;

/**
 * What the server told of itself in the handshake.
 */
final class ServerInfo
{
    /**
     * @internal Built by the client.
     *
     * @param string $name The product, as `Buggregator Trap`: for messages, not to branch on.
     * @param string $version The version of the product.
     * @param string $protocolVersion The negotiated MCP protocol version.
     * @param string $contract The version of the Buggregator MCP contract the server implements.
     * @param \Closure(): list<string> $tools Reads the tool names, once.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly string $protocolVersion,
        public readonly string $contract,
        private readonly \Closure $tools,
    ) {}

    /**
     * Whether `tools/list` lists the tool. The list is read on the first call and kept.
     *
     * @throws McpException
     */
    public function hasTool(string $name): bool
    {
        return \in_array($name, ($this->tools)(), true);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'name' => $this->name,
            'version' => $this->version,
            'protocolVersion' => $this->protocolVersion,
            'contract' => $this->contract,
        ];
    }
}
