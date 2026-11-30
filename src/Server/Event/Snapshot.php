<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * A frame that carries its whole event: the {@see EventStore} keeps it in place of the frames of the event of
 * the same UUID, not beside them.
 *
 * @internal
 */
interface Snapshot {}
