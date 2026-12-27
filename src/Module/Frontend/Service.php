<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Module\Frontend\Config\Frontend as FrontendConfig;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\EventCollection;
use Buggregator\Trap\Module\Frontend\Message\Projects;
use Buggregator\Trap\Module\Frontend\Message\Settings;
use Buggregator\Trap\Module\Frontend\Message\Success;
use Buggregator\Trap\Module\Frontend\Message\UiEvent;
use Buggregator\Trap\Module\Frontend\Message\Version;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Config\TcpPorts;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\ProvidesEvents;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\RegexpRoute;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Support\Match\PatternFailed;
use Internal\Container\Container;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @internal
 */
final class Service
{
    /** @var list<non-empty-string> UI event types the modules produce */
    private readonly array $eventTypes;

    /** @var list<class-string<UiPorts>> */
    private readonly array $uiPorts;

    private readonly Streams $streams;

    public function __construct(
        private readonly Logger $logger,
        private readonly EventStore $eventsStorage,
        Modules $modules,
        private readonly FrontendConfig $config,
        private readonly TcpPorts $tcpPorts,
        private readonly Container $container,
        private readonly TelemetryStore $telemetry = new TelemetryStore(),
        ?Streams $streams = null,
        private ?EventViewApi $views = null,
    ) {
        $this->streams = $streams ?? new Streams($eventsStorage, $telemetry, new LogJournal($eventsStorage, $telemetry));
        /** @var array<non-empty-string, class-string> $owners Who declared each event type */
        $owners = [];
        foreach ($modules->implementing(ProvidesEvents::class) as $module) {
            foreach ($module->eventTypes() as $type) {
                isset($owners[$type]) and throw new \LogicException(
                    \sprintf('Event type `%s` of %s is already declared by %s.', $type, $module::class, $owners[$type]),
                );
                $owners[$type] = $module::class;
            }
        }

        $this->eventTypes = \array_keys($owners);
        $this->uiPorts = \array_map(
            static fn(ProvidesUiPorts $module): string => $module->uiPorts(),
            $modules->implementing(ProvidesUiPorts::class),
        );
    }

    #[StaticRoute(Method::Get, 'api/version')]
    public function version(): Version
    {
        $this->debug('Get version');
        return new Version();
    }

    #[RegexpRoute(Method::Delete, '#^api/event/(?<uuid>[a-f0-9-]++)$#i')]
    #[AssertSuccess(Method::Delete, 'api/event/0145a0e0-0b1a-4e4a-9b1a', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertFail(Method::Delete, 'api/event/foo-bar-baz'),
        AssertFail(Method::Delete, 'api/event/'),]
    public function eventDelete(string $uuid): Success
    {
        $this->debug('Delete event %s', $uuid);
        $event = $this->event($uuid);
        $event === null or $this->eventsStorage->delete($event->uuid);
        return new Success();
    }

    #[RegexpRoute(Method::Get, '#^api/event/(?<uuid>[a-f0-9-]++)$#i')]
    #[AssertSuccess(Method::Get, 'api/event/0145a0e0-0b1a-4e4a-9b1a', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertFail(Method::Get, 'api/event/foo-bar-baz'),
        AssertFail(Method::Get, 'api/event/'),]
    public function eventShow(string $uuid): UiEvent|Error
    {
        $this->debug('Show event %s', $uuid);
        $event = $this->event($uuid);
        return $event === null
            ? Error::notFound('Event not found')
            : UiEvent::of($event, $this->eventsStorage, view: $this->views()->describe($event));
    }

    /**
     * A pinned event stays on a clear that keeps the pinned ones, and the events limit pushes it out last.
     */
    #[RegexpRoute(Method::Post, '#^api/event/(?<uuid>[a-f0-9-]++)/pin$#i')]
    #[AssertSuccess(Method::Post, 'api/event/0145a0e0-0b1a-4e4a-9b1a/pin', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertFail(Method::Post, 'api/event/0145a0e0-0b1a-4e4a-9b1a'),]
    public function eventPin(string $uuid): Success|Error
    {
        $this->debug('Pin event %s', $uuid);
        $event = $this->event($uuid);
        return $event !== null && $this->eventsStorage->pin($event->uuid)
            ? new Success()
            : Error::notFound('Event not found');
    }

    #[RegexpRoute(Method::Delete, '#^api/event/(?<uuid>[a-f0-9-]++)/pin$#i')]
    #[AssertSuccess(Method::Delete, 'api/event/0145a0e0-0b1a-4e4a-9b1a/pin', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a'])]
    public function eventUnpin(string $uuid): Success|Error
    {
        $this->debug('Unpin event %s', $uuid);
        $event = $this->event($uuid);
        return $event !== null && $this->eventsStorage->pin($event->uuid, false)
            ? new Success()
            : Error::notFound('Event not found');
    }

    /**
     * A value it can't read answers 400 and deletes nothing: read as absent, it would widen the delete.
     *
     * @param array|\stdClass $uuids Events to delete, a non-empty list of strings; when not given, the events
     *        of the type and the project are deleted.
     * @param string|null $type Event type; any when null.
     * @param string|null $project Project key; any when null.
     * @param mixed $keep_pinned Whether the pinned events stay; the UI sends a JSON boolean.
     */
    #[StaticRoute(Method::Delete, 'api/events')]
    #[StaticRoute(Method::Delete, 'api/events/preview')]
    #[AssertSuccess(Method::Delete, '/api/events'),
        AssertSuccess(Method::Delete, '/api/events/preview'),
        AssertFail(Method::Delete, 'api/events/'),
        AssertFail(Method::Delete, 'api/event'),]
    public function eventsDelete(
        // Not `[]`: an empty list given must not read as no list. A request can't give an object, its JSON
        // objects decode to arrays.
        array|\stdClass $uuids = new \stdClass(),
        ?string $type = null,
        ?string $project = null,
        mixed $keep_pinned = false,
    ): Success|Error {
        if (\is_array($uuids)) {
            if ($uuids === [] || !\array_is_list($uuids) || \array_filter($uuids, static fn(mixed $uuid): bool => !\is_string($uuid)) !== []) {
                return new Error('uuids: a non-empty list of event UUIDs', 400);
            }

            /** @var list<string> $uuids */
            $this->debug('Delete %s events', (string) \count($uuids));
            foreach ($uuids as $uuid) {
                $event = $this->event($uuid);
                $event === null or $this->eventsStorage->delete($event->uuid);
            }

            return new Success();
        }

        // FILTER_VALIDATE_BOOL reads a blank string as false
        $keepPinned = $keep_pinned === null || (\is_string($keep_pinned) && \trim($keep_pinned) === '')
            ? null
            : \filter_var($keep_pinned, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
        if ($keepPinned === null) {
            return new Error('keep_pinned: a boolean', 400);
        }

        $type === '' and $type = null;
        $project === '' and $project = null;

        if ($type === null && $project === null && !$keepPinned) {
            $this->debug('Delete all events');
            $this->eventsStorage->clear();
            return new Success();
        }

        $this->debug('Delete events of type %s in project %s', $type ?? 'any', $project ?? 'any');
        foreach (\iterator_to_array($this->eventsStorage) as $event) {
            ($type === null || $event->type === $type)
            && ($project === null || $event->projectKey() === $project)
            && !($keepPinned && $this->eventsStorage->isPinned($event->uuid))
                and $this->eventsStorage->delete($event->uuid, bulk: true);
        }
        // Only the pinned events are left
        $type === null && $project === null and $this->eventsStorage->forgetPushedOut();

        return new Success();
    }

    /**
     * The cursor of now, for `since` of the lists: everything stored so far is before it.
     * `timestamp` is its time in Unix seconds, as buggregator/server answers.
     *
     * @return array{cursor: non-empty-string, timestamp: float}
     */
    #[StaticRoute(Method::Get, 'api/events/cursor')]
    #[AssertSuccess(Method::Get, '/api/events/cursor'),
        AssertFail(Method::Post, 'api/events/cursor'),]
    public function eventsCursor(): array
    {
        $cursor = $this->streams->cursor();

        return ['cursor' => $cursor->encode(), 'timestamp' => (float) \sprintf('%.6F', $cursor->time)];
    }

    /**
     * The HTTP request gives the whole {@see EventQuery}; the WebSocket RPC, which has none, the arguments.
     * `/api/events/preview`, the feed's list, has the previews of the large payloads; `/api/events` the payloads.
     * `meta.has_more` of `/api/events` tells that the limit left out more events. `meta.cursor` is the cursor of the
     * answer, for `since` of the next call.
     *
     * Trap's own `order=oldest` lists the events changed after `since` in the order of their changes, as a reader by
     * cursor takes them, without `offset` and `page`: when the limit leaves out more, `meta.cursor` goes on right
     * after the last event listed.
     *
     * @param string|null $project Project key; all the events when null.
     * @param string|null $window Period of the events till now, as `1h` or `7d`; all the events when null or `all`.
     * @param int|string $limit The number of the newest events; all when 0. A query gives a string.
     */
    #[StaticRoute(Method::Get, 'api/events')]
    #[StaticRoute(Method::Get, 'api/events/preview')]
    #[AssertSuccess(Method::Get, '/api/events'),
        AssertSuccess(Method::Get, '/api/events/preview?project=default'),
        AssertFail(Method::Get, 'api/event'),
        AssertFail(Method::Post, 'api/events'),]
    public function eventsList(
        ?string $project = null,
        ?string $window = null,
        int|string $limit = 0,
        ?ServerRequestInterface $__request = null,
    ): EventCollection|Error {
        $params = [];
        \parse_str($__request?->getUri()->getQuery() ?? '', $params);
        /** @var mixed $since */
        $since = $params['since'] ?? null;
        $conditions = EventQuery::params($__request?->getUri()->getQuery() ?? '');
        try {
            // Not a string, as `since[]=`: read as absent, it would widen the list
            $since === null or \is_string($since) or throw new \InvalidArgumentException('since: a cursor or a time');
            $since = $since === null ? null : $this->streams->since($since);
            $match = $this->views()->take($conditions);
            $oldest = self::oldest($conditions);
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        $cursor = $this->streams->cursor();
        $query = $__request === null
            ? $this->query(null, $project, $window, $limit)
            : EventQuery::fromQueryString($__request->getUri()->getQuery(), $since, $match);
        $preview = $__request !== null && \str_ends_with($__request->getUri()->getPath(), '/preview');
        // The feed's list and the WebSocket RPC go without them: the UI shows none, and they cost a render of each event
        $describe = $__request !== null && !$preview;
        try {
            if ($oldest) {
                [$records, $hasMore] = $query->oldest($this->eventsStorage->inChangeOrder());
                $last = \end($records);
                $hasMore && $last !== false and $cursor = $this->streams->cursorAfter($last);
                $events = \array_map(static fn(Record $record): Event => $record->event, $records);
            } else {
                // The feed and the RPC tell of no more: else a full list would check every other event for one more
                [$events, $hasMore] = $query->page($this->eventsStorage, $describe);
            }
        } catch (PatternFailed $e) {
            return new Error($e->getMessage(), 400);
        }

        return new EventCollection(
            events: \array_map(
                fn(Event $event): UiEvent => UiEvent::of(
                    $event,
                    $this->eventsStorage,
                    $preview,
                    $describe ? $this->views()->describe($event) : null,
                ),
                $events,
            ),
            meta: ['cursor' => $cursor->encode()] + ($describe || $oldest ? ['has_more' => $hasMore] : []),
        );
    }

    /**
     * Values of the filter keys with their event counts, for the feed filters and the Logs page.
     */
    #[StaticRoute(Method::Get, 'api/events/facets')]
    #[AssertSuccess(Method::Get, '/api/events/facets?type=monolog'),
        AssertFail(Method::Post, 'api/events/facets'),]
    public function eventsFacets(?ServerRequestInterface $__request = null): array
    {
        $counts = $this->query($__request)->facetCounts($this->eventsStorage);

        return ['data' => (object) $counts, 'keys' => \array_keys($counts)];
    }

    /**
     * Events per time bucket by level, for the chart of the Logs page.
     *
     * @param int|string $bucket Bucket width in seconds.
     */
    #[StaticRoute(Method::Get, 'api/events/histogram')]
    #[AssertSuccess(Method::Get, '/api/events/histogram?type=monolog&bucket=60'),
        AssertFail(Method::Post, 'api/events/histogram'),]
    public function eventsHistogram(int|string $bucket = 60, ?ServerRequestInterface $__request = null): array|Error
    {
        $bucket = (int) $bucket;
        if ($bucket < 1 || $bucket > EventQuery::MAX_BUCKET) {
            return new Error(\sprintf('bucket: seconds, a positive integer up to %d (366 days)', EventQuery::MAX_BUCKET), 400);
        }

        return $this->query($__request)->histogram($this->eventsStorage, $bucket);
    }

    #[StaticRoute(Method::Get, 'api/projects')]
    #[AssertSuccess(Method::Get, '/api/projects'),
        AssertFail(Method::Get, 'api/project'),]
    public function projects(): Projects
    {
        $keys = [];
        foreach ($this->eventsStorage as $event) {
            $keys[$event->projectKey()] = true;
        }

        // A ping URL names a project that may have no event
        foreach ($this->telemetry->crons->monitors() as $monitor) {
            $keys[$monitor->project] = true;
        }

        return new Projects(\array_keys($keys));
    }

    #[StaticRoute(Method::Get, 'api/settings')]
    #[AssertFail(Method::Get, 'api/setting'),
        AssertFail(Method::Post, 'api/settings'),
        AssertSuccess(Method::Get, '/api/settings'),]
    public function settings(): Settings
    {
        $this->debug('List settings');

        return new Settings($this->eventTypes, $this->ports());
    }

    /**
     * Reads Trap's own `order` of a list: `newest`, as buggregator/server lists, or `oldest`.
     *
     * @param array<non-empty-string, list<string>> $params Of {@see EventQuery::params()}.
     *
     * @throws \InvalidArgumentException For another order, or `oldest` with a page, which the cursor takes the place of.
     */
    private static function oldest(array $params): bool
    {
        $order = $params['order'] ?? ['newest'];
        $order === ['newest'] || $order === ['oldest'] or throw new \InvalidArgumentException('order: newest or oldest');
        if ($order === ['newest']) {
            return false;
        }

        isset($params['offset']) || isset($params['page'])
            and throw new \InvalidArgumentException('order=oldest goes on by `since` with `meta.cursor`, not by offset or page');

        return true;
    }

    /**
     * An event by its UUID, else a Sentry error by its Sentry `event_id`: the Feedback tab links an error
     * by it, as buggregator/server names its events, and the page of the error deletes and pins it by it.
     */
    private function event(string $id): ?Event
    {
        return $this->eventsStorage->get($id) ?? $this->sentryEvent($id);
    }

    private function sentryEvent(string $eventId): ?Event
    {
        $eventId = \strtolower(\str_replace('-', '', $eventId));
        if ($eventId === '') {
            return null;
        }

        foreach ($this->eventsStorage as $event) {
            /** @var mixed $id */
            $id = $event->type === 'sentry' && \is_array($event->payload) ? $event->payload['event_id'] ?? null : null;
            if (\is_string($id) && \strtolower(\str_replace('-', '', $id)) === $eventId) {
                return $event;
            }
        }

        return null;
    }

    private function query(
        ?ServerRequestInterface $request,
        ?string $project = null,
        ?string $window = null,
        int|string $limit = 0,
    ): EventQuery {
        return $request === null
            ? new EventQuery(
                projects: $project === null || $project === '' ? [] : [$project],
                since: EventQuery::since($window),
                limit: \max(0, (int) $limit),
            )
            : EventQuery::fromQueryString($request->getUri()->getQuery());
    }

    /**
     * Ports for the setup guide of the UI. Every TCP port of Trap takes any protocol: a usual port is shown
     * when Trap listens on it, the first TCP port otherwise. Trap has no HTTP proxy. The ports of the modules follow,
     * as the Xdebug debugger one while it is on.
     *
     * @return array<non-empty-string, int>
     */
    private function ports(): array
    {
        $tcp = \array_map(\intval(...), $this->tcpPorts->ports);
        if ($tcp === []) {
            return [];
        }

        $pick = static fn(int $port): int => \in_array($port, $tcp, true) ? $port : $tcp[0];

        $ports = [
            'http' => $pick(\in_array($this->config->port, $tcp, true) ? $this->config->port : 8000),
            'smtp' => $pick(1025),
            'monolog' => $pick(9913),
            'var_dumper' => $pick(9912),
        ];
        foreach ($this->uiPorts as $class) {
            $ports += $this->container->get($class)->uiPorts();
        }

        return $ports;
    }

    /**
     * The container's own, created on first use: a test that builds the service passes its own.
     */
    private function views(): EventViewApi
    {
        return $this->views ??= $this->container->get(EventViewApi::class);
    }

    private function debug(string $pattern, string ...$args): void
    {
        $this->logger->debug("[UI Service] $pattern", ...$args);
    }
}
