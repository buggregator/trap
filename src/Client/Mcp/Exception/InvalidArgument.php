<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * The server refused the arguments of a call: kind `invalid_argument`, or JSON-RPC `-32602` for a tool the server
 * lists.
 */
final class InvalidArgument extends CallFailed {}
