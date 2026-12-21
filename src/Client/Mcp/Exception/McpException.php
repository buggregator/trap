<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * Marks every exception the MCP client throws for what the server or the connection did.
 *
 * A mistake in the calling code, as an empty filter or a terminal method the query can't run, is a
 * `\InvalidArgumentException` or a `\LogicException` instead.
 */
interface McpException extends \Throwable {}
