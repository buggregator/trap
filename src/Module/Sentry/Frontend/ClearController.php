<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\Success;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

/**
 * The UI clears Sentry data along with a clear of all the events, and takes the clear for failed
 * when this call fails.
 *
 * @internal
 */
final class ClearController
{
    private readonly Streams $streams;

    public function __construct(
        private readonly Logger $logger,
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
        ?Streams $streams = null,
    ) {
        $this->streams = $streams ?? new Streams($events, $telemetry, new LogJournal($events, $telemetry));
    }

    /**
     * Deletes the Sentry events of the project, and its traces, logs, metrics, user feedback and cron runs.
     *
     * @param string|null $project Project key; any when null.
     * @param mixed $keep_pinned Whether the pinned events stay; the UI sends `1` in the query.
     * @param string|null $until Only what Trap received at this time or before, as the delete of the events takes it:
     *        Unix seconds, RFC 3339 or a cursor; any when null.
     */
    #[StaticRoute(Method::Delete, 'api/sentry/all')]
    #[AssertSuccess(Method::Delete, 'api/sentry/all?project=default&keep_pinned=1'),
        AssertSuccess(Method::Delete, 'api/sentry/all?until=1767000000.5'),
        AssertFail(Method::Get, 'api/sentry/all'),]
    public function clear(?string $project = null, mixed $keep_pinned = false, ?string $until = null): Success|Error
    {
        try {
            $bound = $until === null ? null : $this->streams->until($until);
        } catch (\InvalidArgumentException $e) {
            return Error::refused($e);
        }
        $keepPinned = \filter_var($keep_pinned, \FILTER_VALIDATE_BOOL);
        $project === '' and $project = null;
        $this->logger->debug('[UI Service] Delete Sentry events of project %s', $project ?? 'any');

        // Feedback on a pinned error stays with it
        $pinnedErrors = [];
        foreach ($keepPinned ? $this->events : [] as $event) {
            /** @var mixed $eventId */
            $eventId = \is_array($event->payload) ? $event->payload['event_id'] ?? null : null;
            $event->type === 'sentry' && \is_string($eventId) && $this->events->isPinned($event->uuid)
                and $pinnedErrors[] = $eventId;
        }

        $this->telemetry->clear($project, $pinnedErrors, $bound?->cursor->time);
        foreach (\iterator_to_array($this->events) as $event) {
            $event->type === 'sentry'
            && ($project === null || $event->projectKey() === $project)
            && $bound?->holdsEvent($event) !== false
            && !($keepPinned && $this->events->isPinned($event->uuid))
                and $this->events->delete($event->uuid, bulk: true);
        }

        return new Success();
    }
}
