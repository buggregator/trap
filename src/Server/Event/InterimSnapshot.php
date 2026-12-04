<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * A snapshot of an event still being made, as a profile built while its file grows: only the event consumers
 * get it, as an update of the event. The senders get the frame that ends the event, once.
 *
 * @internal
 */
interface InterimSnapshot extends Snapshot {}
