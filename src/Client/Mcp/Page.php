<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

/**
 * One `*_list` answer.
 *
 * @template-covariant T of object
 */
final class Page
{
    /**
     * @internal Built by the client.
     *
     * @param list<T> $items
     * @param non-empty-string $cursor The `since` of the next call.
     * @param bool $hasMore Matching items were left out: past the limit, or past the server's time limit, which can
     *        leave the page empty.
     */
    public function __construct(
        public readonly array $items,
        public readonly string $cursor,
        public readonly bool $hasMore,
    ) {}
}
