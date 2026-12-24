<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Log;

use Buggregator\Trap\Client\Mcp\Page;

/**
 * One `logs_list` answer.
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
     * @param bool $hasMore Matching lines were left out: past the limit, or past the server's time limit, which can
     *        leave the page empty.
     * @param int $total All the lines of the stream that match the filter, whatever `since`, the order and the
     *        limit; a lower bound when the server's time limit ended the call.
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
