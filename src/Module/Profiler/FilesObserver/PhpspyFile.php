<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\FilesObserver;

use Buggregator\Trap\Module\Profiler\Stacks\PhpspyTrace;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Support\Uuid;

/**
 * A phpspy trace being followed, see {@see Phpspy}: what is read of it, and the profile built last.
 *
 * @internal
 */
final class PhpspyFile
{
    /** @var non-empty-string UUID of the profile, kept by its updates */
    public readonly string $uuid;

    /** @var int<0, max> Offset in the file of the text of {@see self::$trace} */
    public readonly int $start;

    /** @var int<0, max> Bytes of the file read */
    public int $offset;

    /**
     * Where the next profile goes on: the end of the last complete sample, see {@see PhpspyTrace::settled()};
     * where the reading stopped, for a trace that stopped. Taken as the trace is read, as the file may not open
     * when the profile ends.
     */
    public TraceAnchor $anchor;

    /** Whether the trace takes no more text: it has text that is not phpspy's, or passed a limit of a sample */
    public bool $stopped = false;

    public ?Profile $profile = null;

    /** @var int<0, max> Samples of {@see self::$profile} */
    public int $built = 0;

    /** When {@see self::$profile} was built, by the clock of the converter */
    public float $builtAt = -\INF;

    /**
     * @param TraceAnchor $from Where the trace is read from.
     * @param float $interval Seconds between the updates of the profile, at least.
     * @param float $grownAt When the last bytes were read, by the clock of the converter: the mtime of a file
     *        has whole seconds only.
     */
    public function __construct(
        public readonly PhpspyTrace $trace,
        TraceAnchor $from,
        public float $interval,
        public float $grownAt,
    ) {
        $this->start = $this->offset = $from->offset;
        $this->anchor = $from;
        $this->uuid = Uuid::uuid4();
    }
}
