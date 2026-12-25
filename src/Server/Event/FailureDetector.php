<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * Tells the events that mean the application failed, for `GET /api/assert/no-errors`: an error a Sentry SDK sent,
 * a Monolog record of an error level.
 *
 * @internal
 */
interface FailureDetector
{
    /**
     * @return non-empty-string|null A line that names the failure; null for an event that is no failure of this kind,
     *         an event of another type included.
     */
    public function failure(Event $event): ?string;
}
