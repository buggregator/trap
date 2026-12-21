<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

/**
 * One `*_wait` answer.
 *
 * @template-covariant T of object
 */
final class WaitResult
{
    /**
     * @internal Built by the client.
     *
     * @param list<T> $items
     * @param non-empty-string $cursor The `since` of the next call.
     * @param bool $hasMore Matching items were left out.
     * @param bool $timedOut The server's `timed_out`: the wait ran out before `count` items came. Not an error.
     */
    public function __construct(
        public readonly array $items,
        public readonly string $cursor,
        public readonly bool $hasMore,
        public readonly bool $timedOut,
    ) {}
}
