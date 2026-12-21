<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

/**
 * The cursors of now of the event, trace and log streams: a test takes a mark, runs the code, and reads or waits
 * for what came after it.
 *
 * The cursors are opaque: the client reads nothing out of them.
 */
final class Mark
{
    /**
     * @param non-empty-string $events The cursor of the event stream.
     * @param non-empty-string $traces The cursor of the trace stream.
     * @param non-empty-string $logs The cursor of the log stream.
     */
    public function __construct(
        public readonly string $events,
        public readonly string $traces,
        public readonly string $logs,
    ) {}
}
