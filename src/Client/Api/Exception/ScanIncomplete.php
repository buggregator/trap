<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * `first()` in newest order got only empty pages, each cut by the server's time limit, until the client's timeout
 * ran out: a match may be in the store, unchecked.
 */
final class ScanIncomplete extends RequestFailed
{
    /**
     * @param non-empty-string $path
     * @param array<array-key, mixed> $parameters
     */
    public function __construct(string $message, string $path, array $parameters)
    {
        parent::__construct($message, 'GET', $path, $parameters, self::LIMIT_EXCEEDED, 200);
    }
}
