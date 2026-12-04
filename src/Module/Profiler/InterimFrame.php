<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler;

use Buggregator\Trap\Server\Event\InterimSnapshot;

/**
 * The profile of a file still being written: an update of its event, which a {@see Frame} of the same profile
 * UUID ends.
 *
 * @internal
 * @psalm-internal Buggregator
 */
final class InterimFrame extends Frame implements InterimSnapshot
{
    /**
     * Not encoded to be measured: no sender gets the frame, and the encoding of a large profile blocks the server.
     */
    #[\Override]
    public function getSize(): int
    {
        return 0;
    }
}
