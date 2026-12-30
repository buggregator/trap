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
use Buggregator\Trap\Server\Stream\Since;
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
    /** The parameters of a delete of events besides the conditions and the feed filters. */
    private const DELETE_PARAMS = ['type', 'project', 'q', 'window', 'from', 'to', 'since'];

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

    /**
     * An event that is not there is no error, as in buggregator/server: Trap's own `deleted` tells 1 or 0.
     */
    #[RegexpRoute(Method::Delete, '#^api/event/(?<uuid>[a-f0-9-]++)$#i')]
    #[AssertSuccess(Method::Delete, 'api/event/0145a0e0-0b1a-4e4a-9b1a', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertFail(Method::Delete, 'api/event/foo-bar-baz'),
        AssertFail(Method::Delete, 'api/event/'),]
    public function eventDelete(string $uuid): Success
    {
        $this->debug('Delete event %s', $uuid);
        $event = $this->event($uuid);
        $event === null or $this->eventsStorage->delete($event->uuid);

        return new Success(data: ['deleted' => $event === null ? 0 : 1]);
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
     * Trap's own `uuid` and `is_pinned` tell the event as the store keeps it now.
     */
    #[RegexpRoute(Method::Post, '#^api/event/(?<uuid>[a-f0-9-]++)/pin$#i')]
    #[AssertSuccess(Method::Post, 'api/event/0145a0e0-0b1a-4e4a-9b1a/pin', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertFail(Method::Post, 'api/event/0145a0e0-0b1a-4e4a-9b1a'),]
    public function eventPin(string $uuid): Success|Error
    {
        $this->debug('Pin event %s', $uuid);

        return $this->pin($uuid, true);
    }

    #[RegexpRoute(Method::Delete, '#^api/event/(?<uuid>[a-f0-9-]++)/pin$#i')]
    #[AssertSuccess(Method::Delete, 'api/event/0145a0e0-0b1a-4e4a-9b1a/pin', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a'])]
    public function eventUnpin(string $uuid): Success|Error
    {
        $this->debug('Unpin event %s', $uuid);

        return $this->pin($uuid, false);
    }

    /**
     * Deletes the events of the body of buggregator/server, `{type, project, uuids, keep_pinned, until}`, all without one,
     * among the events of Trap's own filters of the query: the ones of {@see eventsList()} with `since`, as
     * `?where[level]=error&since=<cursor>`. Answers Trap's own `removed`, the number of deleted events, and
     * `kept_pinned`, the matching pinned events `keep_pinned` kept.
     *
     * `until` bounds the delete to the events Trap stored at that time or before, as the UI sends it when its «Undo»
     * ends: an event that came or changed later stays, a listed one too.
     *
     * A value it can't read answers 400 and deletes nothing: read as absent, it would widen the delete. So does a
     * field of the body it does not take, and a page of the query: `limit`, `offset`, `page`, `order`.
     *
     * @param array|\stdClass $uuids Events to delete, a non-empty list of strings; the type and the project are not
     *        read then.
     * @param string|null $type Event type; any when null.
     * @param string|null $project Project key; any when null.
     * @param mixed $keep_pinned Whether the pinned events stay; the UI sends a JSON boolean.
     * @param mixed $until Unix seconds by the clock of Trap, a positive number, or a cursor; no bound when not given.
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
        // Not null: a null given, as the WebSocket passes it, must not read as no bound
        mixed $until = new \stdClass(),
        ?ServerRequestInterface $__request = null,
    ): Success|Error {
        try {
            if ($__request !== null) {
                // The fields of the body only: the query gives Trap's own filters, its `type` a list of any
                /**
                 * @var mixed $keep_pinned
                 * @var mixed $until
                 */
                [$uuids, $type, $project, $keep_pinned, $until] = self::deleteBody($__request);
            }
            $until = $this->until($until);
        } catch (\InvalidArgumentException $e) {
            return Error::refused($e);
        }

        // FILTER_VALIDATE_BOOL reads a blank string as false
        $keepPinned = $keep_pinned === null || (\is_string($keep_pinned) && \trim($keep_pinned) === '')
            ? null
            : \filter_var($keep_pinned, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
        if ($keepPinned === null) {
            return new Error('keep_pinned: a boolean', 400);
        }

        try {
            $query = $this->deleteQuery($__request);
            $query === null || !\is_array($uuids)
                or throw new \InvalidArgumentException('uuids: the listed events, without filters of the query');
            if (\is_array($uuids)) {
                $events = $this->listed($uuids);
            } else {
                $type === '' and $type = null;
                $project === '' and $project = null;
                if ($query === null && $type === null && $project === null && !$keepPinned && $until === null) {
                    $removed = \count($this->eventsStorage);
                    $this->eventsStorage->clear();

                    return self::cleared($removed, 0);
                }

                $events = \array_filter(
                    $query?->select($this->eventsStorage) ?? \iterator_to_array($this->eventsStorage),
                    static fn(Event $event): bool => ($type === null || $event->type === $type)
                        && ($project === null || $event->projectKey() === $project),
                );
            }
        } catch (\InvalidArgumentException|PatternFailed $e) {
            return Error::refused($e);
        }

        $removed = $kept = 0;
        foreach ($events as $event) {
            if ($until?->holdsEvent($event) === false) {
                continue;
            }
            if ($keepPinned && $this->eventsStorage->isPinned($event->uuid)) {
                ++$kept;
                continue;
            }

            // Listed events are deleted each on its own, as one by its route; the others as by a clear
            $this->eventsStorage->delete($event->uuid, bulk: !\is_array($uuids));
            ++$removed;
        }
        // Only the pinned events are left
        !\is_array($uuids) && $query === null && $type === null && $project === null && $until === null
            and $this->eventsStorage->forgetPushedOut();

        return self::cleared($removed, $kept);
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
            return Error::refused($e);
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
            return Error::refused($e);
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
     * The fields of the JSON body of a delete of events, the ones buggregator/server takes.
     *
     * @return array{array<array-key, mixed>|\stdClass, string|null, string|null, mixed, mixed} The UUIDs, a
     *         `\stdClass` when not given; the type; the project; `keep_pinned`; `until`, a `\stdClass` when not given.
     *
     * @throws \InvalidArgumentException For another field, as a filter of Trap goes in the query; for a field of
     *         another type.
     */
    private static function deleteBody(ServerRequestInterface $request): array
    {
        $json = \trim((string) $request->getBody());
        /** @var mixed $body The router refuses a body of anything but an object */
        $body = $json === '' ? [] : \json_decode($json, true);
        \is_array($body) or throw new \InvalidArgumentException('The body must be a JSON object.');
        foreach (\array_keys($body) as $key) {
            \in_array($key, ['uuids', 'type', 'project', 'keep_pinned', 'until'], true) or throw new \InvalidArgumentException(
                "{$key}: not a field of the body, which takes uuids, type, project, keep_pinned and until; Trap's own filters go in the query",
            );
        }

        /** @var mixed $uuids */
        $uuids = \array_key_exists('uuids', $body) ? $body['uuids'] : new \stdClass();
        /** @var mixed $type */
        $type = $body['type'] ?? null;
        /** @var mixed $project */
        $project = $body['project'] ?? null;
        \is_array($uuids) || $uuids instanceof \stdClass or throw new \InvalidArgumentException('uuids: a non-empty list of event UUIDs');
        $type === null || \is_string($type) or throw new \InvalidArgumentException('type: an event type');
        $project === null || \is_string($project) or throw new \InvalidArgumentException('project: a project key');

        // A null given is refused, not read as absent
        return [
            $uuids,
            $type,
            $project,
            \array_key_exists('keep_pinned', $body) ? $body['keep_pinned'] : false,
            \array_key_exists('until', $body) ? $body['until'] : new \stdClass(),
        ];
    }

    /**
     * @param int<0, max> $removed
     * @param int<0, max> $kept
     */
    private static function cleared(int $removed, int $kept): Success
    {
        return new Success(data: ['removed' => $removed, 'kept_pinned' => $kept]);
    }

    /**
     * Reads `until` of a delete: Unix seconds as the UI sends them, a number, or what `since` takes as a string.
     *
     * @throws \InvalidArgumentException With the message for the client.
     */
    private function until(mixed $until): ?Since
    {
        if ($until instanceof \stdClass) {
            return null;
        }

        \is_int($until) || \is_float($until) and $until = \sprintf('%.6F', $until);
        \is_string($until) or throw new \InvalidArgumentException('until: Unix seconds, a positive number, or a cursor');

        return $this->streams->until($until);
    }

    /**
     * Trap's own filters of a delete of events, in its query; null for none.
     *
     * @throws \InvalidArgumentException For a parameter it does not know, as a page; a value it can't read.
     */
    private function deleteQuery(?ServerRequestInterface $request): ?EventQuery
    {
        $query = $request?->getUri()->getQuery() ?? '';
        foreach (\explode('&', $query) as $pair) {
            // Names a list drops, as `0=<uuid>` of `http_build_query()` with a list
            $name = \urldecode(\explode('=', $pair)[0]);
            $pair === '' || ($name !== '' && !\is_numeric($name))
                or throw new \InvalidArgumentException(\sprintf('"%s": not a filter of the events', $name));
        }

        $params = EventQuery::params($query);
        // A list reads a value it can't as absent; a delete would widen to every event. A page or an order is a
        // parameter it does not know: a delete takes all the matching events
        $match = $this->views()->take($params);
        LongPoll::check($params, self::DELETE_PARAMS, TestingApi::FILTERS);
        foreach (['q', 'window', 'from', 'to', 'since'] as $key) {
            \count($params[$key] ?? []) > 1 and throw new \InvalidArgumentException("{$key}: given more than once");
        }
        foreach (['from', 'to'] as $key) {
            isset($params[$key]) && EventQuery::time($params[$key][0]) === null
                and throw new \InvalidArgumentException("{$key}: Unix seconds, RFC 3339 or a date");
        }
        $window = ($params['window'] ?? [])[0] ?? null;
        $window === null || $window === 'all' || EventQuery::since($window) !== null
            or throw new \InvalidArgumentException('window: all, or a period as 15m, 1h or 7d');
        // A list takes `from` and `to` over the window, as buggregator/server does
        $window === null || $window === 'all' || !isset($params['from']) && !isset($params['to'])
            or throw new \InvalidArgumentException('window: a period or from and to, not both');
        $since = isset($params['since']) ? $this->streams->since($params['since'][0]) : null;

        // No filter, as `window=all` alone: all the events, as without a query
        unset($params['window']);
        if ($params === [] && $match === null && ($window === null || $window === 'all')) {
            return null;
        }

        // A value the check takes is no blank one: the reading drops nothing of it, a `q` has words
        return EventQuery::fromQueryString($query, $since, $match);
    }

    /**
     * @param array<array-key, mixed> $uuids
     *
     * @return array<array-key, Event> The stored events of the UUIDs, each once.
     *
     * @throws \InvalidArgumentException For no non-empty list of strings.
     */
    private function listed(array $uuids): array
    {
        $uuids === [] || !\array_is_list($uuids) || \array_filter($uuids, static fn(mixed $uuid): bool => !\is_string($uuid)) !== []
            and throw new \InvalidArgumentException('uuids: a non-empty list of event UUIDs');

        $events = [];
        /** @var list<string> $uuids */
        foreach ($uuids as $uuid) {
            $event = $this->event($uuid);
            // An event updated in place answers to two UUIDs: deleted once
            $event === null or $events[$event->uuid] = $event;
        }

        return $events;
    }

    private function pin(string $uuid, bool $pinned): Success|Error
    {
        $event = $this->event($uuid);

        return $event !== null && $this->eventsStorage->pin($event->uuid, $pinned)
            ? new Success(data: ['uuid' => $event->uuid, 'is_pinned' => $pinned])
            : Error::notFound('Event not found');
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
