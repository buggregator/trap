<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Log;

use Buggregator\Trap\Client\Api\Page;

/**
 * One answer of `GET /api/logs`.
 *
 * @extends Page<LogLine>
 */
final class LogPage extends Page
{
    /**
     * @internal Built by the client.
     *
     * @param list<LogLine> $items
     * @param non-empty-string $cursor The `since` of the next call.
     * @param bool $hasMore Matching lines were left out, past the limit.
     * @param int $total The lines of the stream that match the filter and came after `since`, whatever the order
     *        and the limit.
     */
    public function __construct(
        array $items,
        string $cursor,
        bool $hasMore,
        public readonly int $total,
    ) {
        parent::__construct($items, $cursor, $hasMore);
    }
}
