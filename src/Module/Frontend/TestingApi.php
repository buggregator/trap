<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Answer;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\UiEvent;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\FailureDetector;
use Buggregator\Trap\Server\Event\ProvidesFailures;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\StoreListener;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Stream\Streams;
use Internal\Container\Container;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The testing API of Buggregator Server: wait for the events a test expects, assert that the application stayed
 * clean. Each endpoint refuses a parameter it does not know and an empty one: read as absent, either would widen what
 * the test sees, and it could pass on the wrong events.
 *
 * @internal
 */
final class TestingApi implements StoreListener
{
    public const DEFAULT_TIMEOUT = 15.0;
    public const MAX_TIMEOUT = 60.0;
    public const MAX_COUNT = 100;
    public const MAX_VIOLATIONS = 100;

    /** The failures of pushed-out events kept for `no-errors`; the oldest go first above it */
    public const MAX_PUSHED_OUT = 1000;

    /** The kinds of failure Buggregator Server checks; Trap has no HTTP proxy for `proxy_5xx` */
    private const FAILURES = ['sentry', 'monolog_error', 'proxy_5xx'];

    private const FILTERS = [
        Facets::HOST, Facets::ENV, Facets::USER, Facets::CHANNEL, Facets::LEVEL, Facets::RELEASE, Facets::TRACE, 'tag',
    ];

    /** @var array<non-empty-string, FailureDetector> By the kinds of failure of `include` */
    private readonly array $detectors;

    /**
     * The failures of the events the limit pushed out, as Buggregator Server keeps every event: the first pushed out
     * first, up to {@see self::MAX_PUSHED_OUT}.
     *
     * @var list<array{Record, non-empty-string, non-empty-string}> The record without its payload, the kind of failure,
     *      its line.
     */
    private array $pushedOut = [];

    /**
     * The records of the failures dropped from {@see self::$pushedOut} with the lowest and the highest number, by the
     * kinds of failure.
     *
     * @var array<non-empty-string, array{Record, Record}>
     */
    private array $dropped = [];

    /**
     * Created with the UI server, before the first event: so it sees every push out.
     */
    public function __construct(
        private readonly EventStore $events,
        private readonly Streams $streams,
        Container $container,
        Modules $modules,
    ) {
        $detectors = [];
        foreach ($modules->implementing(ProvidesFailures::class) as $module) {
            foreach ($module->failureDetectors() as $kind => $class) {
                $detectors[$kind] ??= $container->get($class);
            }
        }
        $this->detectors = $detectors;
        $events->watchPushOut($this->keepFailures(...), $this->forgetAll(...));
        $events->listen($this);
    }

    /**
     * An event that comes again under the UUID of a pushed-out one is stored: its failure counts there.
     */
    #[\Override]
    public function added(Record $record): void
    {
        $this->forget($record->event->uuid);
    }

    #[\Override]
    public function updated(Record $record, Record $previous): void
    {
        $this->forget($record->event->uuid);
    }

    #[\Override]
    public function deleted(Record $record, bool $bulk = false): void {}

    #[\Override]
    public function cleared(): void {}

    /**
     * Waits for the events of `type` (`*` for any) with the filters of the feed and `q`, after `since`: the newest
     * `count` of them, the first stored first. Without `count` the answer is the one event, with it `{"data": [...]}`.
     * `timeout` is `15s` by default, `60s` at most; on it the answer is `408`.
     */
    #[StaticRoute(Method::Get, 'api/events/wait')]
    #[AssertSuccess(Method::Get, 'api/events/wait?type=smtp'),
        AssertFail(Method::Post, 'api/events/wait'),]
    public function eventsWait(?ServerRequestInterface $__request = null): UiEvent|Answer|Error
    {
        $query = $__request?->getUri()->getQuery() ?? '';
        $params = EventQuery::params($query);
        try {
            self::check($params, ['type', 'project', 'since', 'q', 'timeout', 'count'], self::FILTERS);
            $type = ($params['type'] ?? [])[0] ?? throw new \InvalidArgumentException(
                'type: required, an event type or * for any',
            );
            $since = isset($params['since']) ? $this->streams->since($params['since'][0]) : null;
            $timeout = self::timeout(($params['timeout'] ?? [])[0] ?? null);
            $count = self::count(($params['count'] ?? [])[0] ?? null);
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        $filter = EventQuery::fromQueryString($query, $since);
        $type === '*' and $filter = $filter->anyType();
        $events = $this->wait($filter, $count ?? 1, $timeout, $__request);

        if (\count($events) < ($count ?? 1)) {
            return new Error(\sprintf(
                'timeout: %d of %d matching events after %ss',
                \count($events),
                $count ?? 1,
                \rtrim(\rtrim(\sprintf('%.3F', $timeout), '0'), '.'),
            ), 408);
        }

        $events = \array_map(fn(Event $event): UiEvent => UiEvent::of($event, $this->events), $events);

        return $count === null ? $events[0] : new Answer(['data' => $events]);
    }

    /**
     * Whether the application stayed clean: no failure of the kinds of `include` (`sentry` by default, also
     * `monolog_error`) among the events stored after `since` and up to `until`, of `project`. A failure answers
     * `fail_status`, 200 by default, with the report: `{ok, error_count, violations}`, at most 100 violations.
     */
    #[StaticRoute(Method::Get, 'api/assert/no-errors')]
    #[AssertSuccess(Method::Get, 'api/assert/no-errors'),
        AssertFail(Method::Post, 'api/assert/no-errors'),]
    public function noErrors(?ServerRequestInterface $__request = null): Answer|Error
    {
        $params = EventQuery::params($__request?->getUri()->getQuery() ?? '');
        $one = static fn(string $name): ?string => ($params[$name] ?? [])[0] ?? null;
        try {
            self::check($params, ['since', 'until', 'project', 'include', 'fail_status'], []);
            $since = $one('since') === null ? null : $this->streams->since((string) $one('since'));
            $until = $one('until') === null ? null : $this->streams->until((string) $one('until'));
            if ($since !== null && $until !== null && ($since->exact && $until->exact
                ? $until->cursor->events < $since->cursor->events
                : $until->cursor->time < $since->cursor->time)
            ) {
                throw new \InvalidArgumentException('until: earlier than since');
            }
            $failStatus = self::failStatus($one('fail_status'));
            $detectors = $this->detectors($one('include') ?? 'sentry');
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        // Failures dropped from the memory of the pushed-out ones may be in the period: no answer rather than a wrong `ok`
        foreach (\array_intersect_key($this->dropped, $detectors) as [$first, $last]) {
            if ($since?->takesRecord($last) !== false && $until?->holdsRecord($first) !== false) {
                return new Error(\sprintf(
                    'more than %d failures of events pushed out by the events limit, some of them in the period: '
                    . 'raise maxEvents in trap.xml, or check a shorter period',
                    self::MAX_PUSHED_OUT,
                ), 409);
            }
        }

        /** @var list<array{Record, non-empty-string, non-empty-string}> $failures */
        $failures = [];
        foreach ($this->events->changedSince(0) as $record) {
            foreach ($detectors as $kind => $detector) {
                $message = $detector->failure($record->event);
                $message === null or $failures[] = [$record, $kind, self::cut($message)];
            }
        }
        foreach ($this->pushedOut as $failure) {
            isset($detectors[$failure[1]]) and $failures[] = $failure;
        }
        // The last changed first, wherever it is now
        \usort($failures, static fn(array $a, array $b): int => $b[0]->seq <=> $a[0]->seq);

        $project = $one('project');
        $count = 0;
        $violations = [];
        foreach ($failures as [$record, $kind, $message]) {
            $event = $record->event;
            if ($project !== null && $event->projectKey() !== $project
                || $since?->takesRecord($record) === false
                || $until?->holdsRecord($record) === false
            ) {
                continue;
            }

            ++$count;
            \count($violations) < self::MAX_VIOLATIONS and $violations[] = [
                'source' => $kind,
                'uuid' => $event->uuid,
                'type' => $event->type,
                'project' => $event->projectKey(),
                'timestamp' => $event->timestamp,
                'message' => $message,
            ];
        }

        return new Answer(
            ['ok' => $count === 0, 'error_count' => $count, 'violations' => $violations],
            $count === 0 ? 200 : $failStatus,
        );
    }

    /**
     * @param array<non-empty-string, list<string>> $params
     * @param list<non-empty-string> $names
     * @param list<non-empty-string> $filters Names that also take `not.` before them.
     *
     * @throws \InvalidArgumentException
     */
    private static function check(array $params, array $names, array $filters): void
    {
        foreach ($params as $name => $values) {
            $filter = \str_starts_with($name, 'not.') ? \substr($name, 4) : $name;
            \in_array($name, $names, true) || \in_array($filter, $filters, true)
                or throw new \InvalidArgumentException("{$name}: unknown parameter");

            foreach ($values as $value) {
                \trim($value) === '' and throw new \InvalidArgumentException("{$name}: empty, leave it out instead");
                $filter === 'tag' && \preg_match('/^\s*[^:\s][^:]*:\s*\S/', $value) !== 1
                    and throw new \InvalidArgumentException(\sprintf('%s: "%s" is not name:value', $name, $value));
                // Else no word of it would be searched for
                \preg_match('//u', $value) === 1 or throw new \InvalidArgumentException("{$name}: not UTF-8");
            }
        }
    }

    /**
     * The first 500 characters and `…` after them, as Buggregator Server cuts the message of a violation to 500.
     *
     * @param non-empty-string $message
     *
     * @return non-empty-string
     */
    private static function cut(string $message): string
    {
        return \preg_match('/^.{500}(?=.)/su', $message, $m) === 1 ? $m[0] . '…' : $message;
    }

    /**
     * @return float Seconds: `15s`, `500ms`, `1m` or plain seconds, at most {@see self::MAX_TIMEOUT}.
     *
     * @throws \InvalidArgumentException
     */
    private static function timeout(?string $value): float
    {
        if ($value === null) {
            return self::DEFAULT_TIMEOUT;
        }

        $units = ['ms' => 0.001, 's' => 1.0, 'm' => 60.0, 'h' => 3600.0];
        if (\preg_match('/^(\d+(?:\.\d+)?|\.\d+)(ms|s|m|h)?$/D', \trim($value), $m) !== 1 || (float) $m[1] <= 0.0) {
            throw new \InvalidArgumentException('timeout: a duration like "15s" or "500ms"');
        }

        return \min((float) $m[1] * $units[$m[2] ?? 's'], self::MAX_TIMEOUT);
    }

    /**
     * @return int<1, 100>|null Null when not given: the answer is the one event.
     *
     * @throws \InvalidArgumentException
     */
    private static function count(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $count = \ctype_digit($value) ? (int) $value : 0;
        if ($count < 1 || $count > self::MAX_COUNT) {
            throw new \InvalidArgumentException(\sprintf('count: a number from 1 to %d', self::MAX_COUNT));
        }

        return $count;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function failStatus(?string $value): int
    {
        $status = $value !== null && \ctype_digit($value) ? (int) $value : 0;
        if ($value !== null && ($status < 400 || $status > 599)) {
            throw new \InvalidArgumentException('fail_status: an HTTP status from 400 to 599');
        }

        return $value === null ? 200 : $status;
    }

    /**
     * @return array<non-empty-string, FailureDetector> By the kinds of `include`.
     *
     * @throws \InvalidArgumentException For a kind Trap does not know or can't check.
     */
    private function detectors(string $include): array
    {
        $detectors = [];
        foreach (\explode(',', $include) as $kind) {
            $kind = \trim($kind);
            \in_array($kind, self::FAILURES, true) or throw new \InvalidArgumentException(\sprintf(
                'include: "%s" is not one of %s',
                $kind,
                \implode(', ', self::FAILURES),
            ));

            $detectors[$kind] = $this->detectors[$kind] ?? throw new \InvalidArgumentException(match ($kind) {
                'proxy_5xx' => 'include: proxy_5xx cannot be checked, Trap has no HTTP proxy',
                default => "include: {$kind} cannot be checked, its module is off",
            });
        }

        return $detectors;
    }

    /**
     * Keeps the failures of a record the events limit pushed out; past {@see self::MAX_PUSHED_OUT} drops the first
     * pushed out, remembering which numbers they had.
     */
    private function keepFailures(Record $record): void
    {
        $event = $record->event;
        // Pushed out as it came again, before the listeners heard of it
        $this->forget($event->uuid);
        // Without its payload: what the check answers
        $light = new Record(
            new Event($event->uuid, $event->type, [], $event->timestamp, $event->project),
            $record->seq,
            [],
            $record->storedAt,
        );
        foreach ($this->detectors as $kind => $detector) {
            $message = $detector->failure($event);
            $message === null or $this->pushedOut[] = [$light, $kind, self::cut($message)];
        }

        $excess = \count($this->pushedOut) - self::MAX_PUSHED_OUT;
        foreach ($excess > 0 ? \array_splice($this->pushedOut, 0, $excess) : [] as [$dropped, $kind]) {
            [$first, $last] = $this->dropped[$kind] ?? [$dropped, $dropped];
            $this->dropped[$kind] = [
                $dropped->seq < $first->seq ? $dropped : $first,
                $dropped->seq > $last->seq ? $dropped : $last,
            ];
        }
    }

    /**
     * A clear of all the events, or of all those not pinned, deletes the pushed-out ones too, as Buggregator Server
     * deletes every event. A clear of a type or a project deletes only the stored events.
     */
    private function forgetAll(): void
    {
        $this->pushedOut = [];
        $this->dropped = [];
    }

    private function forget(string $uuid): void
    {
        if ($this->pushedOut === []) {
            return;
        }

        $this->pushedOut = \array_values(\array_filter(
            $this->pushedOut,
            static fn(array $failure): bool => $failure[0]->event->uuid !== $uuid,
        ));
    }

    /**
     * @param int<1, 100> $count
     *
     * @return list<Event> The newest matching events, at most `$count`, the first stored first; fewer on the timeout
     *         or when the client is gone.
     */
    private function wait(EventQuery $filter, int $count, float $timeout, ?ServerRequestInterface $request): array
    {
        /** @var mixed $disconnected */
        $disconnected = $request?->getAttribute(Middleware::DISCONNECTED);
        $deadline = \hrtime(true) + (int) ($timeout * 1e9);
        $seen = null;
        $found = [];
        while (true) {
            // Nothing new without a change of the store: an event added, updated, deleted
            $state = $this->events->cursor() . '/' . \count($this->events);
            if ($state !== $seen) {
                $seen = $state;
                $found = [];
                foreach ($this->events->changedSince(0) as $record) {
                    $filter->matches($record->event) and $found[] = $record->event;
                }
                $found = \array_slice($found, -$count);
                if (\count($found) >= $count) {
                    return $found;
                }
            }

            if (\Fiber::getCurrent() === null
                || \hrtime(true) >= $deadline
                || $disconnected instanceof \Closure && $disconnected() === true
            ) {
                return $found;
            }

            \Fiber::suspend();
        }
    }
}
