<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Event\Event;

/**
 * Tells the error events of traces: an {@see EventView} of a module implements it for its events, as the Sentry
 * one for Sentry errors. The trace tools count and list them with the trace of their ID.
 *
 * @internal
 */
interface TraceErrors
{
    /**
     * @return TraceError|null Null for an event that is no error of a trace, or of another module.
     */
    public function traceError(Event $event): ?TraceError;
}
