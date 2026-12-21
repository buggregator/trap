<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * An answer that is no JSON-RPC response the client can read, or a JSON-RPC error no other exception covers.
 *
 * The code is the JSON-RPC error code, 0 for an answer that is no JSON-RPC response.
 */
final class ProtocolError extends \RuntimeException implements McpException {}
