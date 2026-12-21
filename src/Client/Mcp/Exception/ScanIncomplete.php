<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * `first()` in newest order got only empty pages, each cut by the server's time limit, until the client's timeout
 * ran out: a match may be in the store, unchecked.
 */
final class ScanIncomplete extends CallFailed
{
    /**
     * @param non-empty-string $target
     * @param array<array-key, mixed> $arguments
     */
    public function __construct(string $message, string $target, array $arguments)
    {
        parent::__construct($message, 'tools/call', $target, $arguments, self::LIMIT_EXCEEDED);
    }
}
