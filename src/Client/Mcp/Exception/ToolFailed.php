<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * A tool result with `isError: true` of a kind without a class of its own: see {@see CallFailed::$kind}.
 */
final class ToolFailed extends CallFailed {}
