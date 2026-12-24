<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Event;

/**
 * What a clear of events did, summed over the calls it took.
 */
final class ClearResult
{
    /**
     * @internal Built by the client.
     *
     * @param int $removed The number of deleted events.
     * @param int $keptPinned The number of matching pinned events that stay.
     */
    public function __construct(
        public readonly int $removed,
        public readonly int $keptPinned,
    ) {}
}
