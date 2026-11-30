<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\FilesObserver;

use Buggregator\Trap\Module\Profiler\Stacks\SamplingPeriod;

/**
 * A trace whose profile ended while the file stays: a trace that grows after it goes on from the anchor.
 *
 * @internal
 */
final class EndedTrace
{
    /**
     * @param TraceAnchor $anchor The end of the last complete sample; where the reading stopped, for a trace that
     *        stopped.
     * @param bool $stopped Whether the trace takes no more text, see {@see PhpspyFile::$stopped}.
     */
    public function __construct(
        public readonly TraceAnchor $anchor,
        public readonly bool $stopped,
        public readonly SamplingPeriod $sampling,
    ) {}
}
