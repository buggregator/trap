<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Log;

use Buggregator\Trap\Client\Mcp\WaitResult;

/**
 * One `logs_wait` answer.
 *
 * @extends WaitResult<LogLine>
 */
final class LogWaitResult extends WaitResult
{
    /**
     * @internal Built by the client.
     *
     * @param list<LogLine> $items
     * @param non-empty-string $cursor The `since` of the next call.
     * @param bool $hasMore Matching lines were left out.
     * @param bool $timedOut The server's `timed_out`: the wait ran out before `count` lines came. Not an error.
     * @param int $total All the lines of the stream that match the filter, whatever `since` and `count`.
     */
    public function __construct(
        array $items,
        string $cursor,
        bool $hasMore,
        bool $timedOut,
        public readonly int $total,
    ) {
        parent::__construct($items, $cursor, $hasMore, $timedOut);
    }
}
