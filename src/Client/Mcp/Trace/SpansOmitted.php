<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

/**
 * A {@see TraceTree} cut at its `maxSpans`: the earliest spans are in it, the rest left out.
 */
final class SpansOmitted
{
    /**
     * @internal Built by the client.
     *
     * @param string $reason `too_many`.
     * @param int $count The spans the tree would have, without the root transaction.
     * @param int $limit The most spans it got.
     */
    public function __construct(
        public readonly string $reason,
        public readonly int $count,
        public readonly int $limit,
    ) {}
}
