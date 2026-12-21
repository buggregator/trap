<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * The server does not know the tool: JSON-RPC `-32602` for a tool `tools/list` does not list.
 */
final class UnsupportedTool extends CallFailed {}
