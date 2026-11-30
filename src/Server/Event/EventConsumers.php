<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * Whether a sender of the run consumes events, see {@see \Buggregator\Trap\Server\Sender\ConsumesEvents}: without one,
 * no event is stored, and a frame only the event consumers get, as an {@see InterimSnapshot}, need not be made.
 *
 * @internal
 */
final class EventConsumers
{
    public function __construct(
        public readonly bool $active,
    ) {}
}
