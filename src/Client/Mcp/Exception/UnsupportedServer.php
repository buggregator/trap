<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * The server implements no version of the Buggregator MCP contract the client reads, or speaks an MCP protocol
 * version the client does not.
 */
final class UnsupportedServer extends \RuntimeException implements McpException {}
