<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Event;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Exception\ApiException;
use Buggregator\Trap\Client\Api\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Api\Exception\WaitTimeout;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Check;
use Buggregator\Trap\Client\Api\Internal\Data;
use Buggregator\Trap\Client\Api\Internal\Limits;
use Buggregator\Trap\Client\Api\Internal\QueryState;
use Buggregator\Trap\Client\Api\Internal\Reader;
use Buggregator\Trap\Client\Api\Internal\Stream;
use Buggregator\Trap\Client\Api\Mark;
use Buggregator\Trap\Client\Api\Page;
use Buggregator\Trap\Client\Api\WaitResult;

/**
 * An immutable query of events: each filter method returns a new query, a terminal method calls the server.
 *
 * Every filter goes to the server. A filter the server would refuse fails here, at the line that made it; a
 * terminal method refuses a query that holds state it can't send, rather than dropping it.
 *
 * ```php
 * $mark = $api->mark();
 * // ... run the code under test
 * [$mail] = $api->events()->since($mark)->type('smtp')->where(['to' => 'ann@example.com'])->waitFor();
 * ```
 *
 */
final class EventQuery
{
    use QueryState;

    private ?int $maxLength = null;

    /**
     * @internal Built by {@see Api::events()}.
     */
    public function __construct(
        private readonly Caller $client,
    ) {}

    /**
     * Only the events added or changed after the mark, or after the `cursor` of an earlier page.
     *
     * @throws \InvalidArgumentException For an empty cursor.
     */
    public function since(Mark|string $since): self
    {
        return $this->withSince($since instanceof Mark ? $since->events : $since);
    }

    /**
     * Only the events of these types, as `var-dump`, `smtp`, `monolog`, `sentry`, `http-dump`, `profiler`.
     *
     * @throws \LogicException For a query that has types already.
     */
    public function type(string ...$types): self
    {
        $types = Check::strings(\array_values($types), 'type');
        \in_array('*', $types, true) and throw new \InvalidArgumentException('`type` takes no `*`: leave type() out for any type.');

        return $this->withFilter('type', \count($types) === 1 ? $types[0] : $types);
    }

    /**
     * Only the events of these projects; `default` for the events sent without one.
     *
     * @throws \LogicException For a query that has projects already.
     */
    public function project(string ...$projects): self
    {
        $projects = Check::strings(\array_values($projects), 'project');

        return $this->withFilter('project', \count($projects) === 1 ? $projects[0] : $projects);
    }

    /**
     * Only the events whose fields match all of these. A string matches the whole value in any case, `*` standing
     * for any characters; a number the value written as that number, as `200` or `0.5`; a list when any of its values
     * does.
     *
     * Another `where()` adds its fields: an event must match those of both.
     *
     * @param array<non-empty-string, string|int|float|non-empty-list<string|int|float>> $fields
     *
     * @throws \LogicException For a field the query has a condition of already.
     */
    public function where(array $fields): self
    {
        $fields = Check::where($fields);
        /** @var array<non-empty-string, mixed> $held */
        $held = $this->filter['where'] ?? [];
        foreach (\array_keys($fields) as $field) {
            \array_key_exists($field, $held) and throw new \LogicException(
                "The query has a `where` condition of `{$field}` already: build a new query for another one.",
            );
        }

        $query = clone $this;
        $query->filter['where'] = $held + $fields;

        return $query;
    }

    /**
     * Only the events whose summary or text holds all these words, in any order and case; `"quoted text"` is one
     * phrase.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function search(string $words): self
    {
        return $this->withSearch($words);
    }

    /**
     * Only the events whose summary or text matches the PCRE pattern, given without delimiters, in any case.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function match(string $pattern): self
    {
        return $this->withMatch($pattern);
    }

    /**
     * Only the events caught at this time or later: a timestamp above 0, a `DateTimeInterface`, ISO 8601 as `2026-12-07`
     * or `2026-12-07T10:00:00` (UTC unless it has `Z` or an offset), or a duration back from the start of the terminal
     * method, as `5m`. A date alone is the start of its day here and the end of it in {@see to()}; a time is that instant.
     *
     * @throws \LogicException For a query that has a `from` already.
     */
    public function from(float|int|\DateTimeInterface|string $time): self
    {
        return $this->withFrom($time);
    }

    /**
     * Only the events caught at this time or earlier; the forms of {@see from()}.
     *
     * @throws \LogicException For a query that has a `to` already.
     */
    public function to(float|int|\DateTimeInterface|string $time): self
    {
        return $this->withTo($time);
    }

    /**
     * The latest events, newest first, for {@see self::page()} and {@see first()}; the default is oldest first.
     */
    public function newest(): self
    {
        return $this->withNewest();
    }

    /**
     * Adds the text of each event, cut at the given length: {@see Event::$text}.
     *
     * @param int $maxLength 100 to 50 000.
     */
    public function withText(int $maxLength = 2_000): self
    {
        $maxLength = Check::range($maxLength, 100, 50_000, 'maxLength');

        return $this->with(static fn(self $query): int => $query->maxLength = $maxLength);
    }

    /**
     * The most events of a {@see self::page()}, or the page size of {@see all()}.
     *
     * @param int $limit 1 to 200; the server's default is 50.
     */
    public function limit(int $limit): self
    {
        return $this->withLimit($limit, 200);
    }

    /**
     * One request of `GET /api/events`.
     *
     * @return Page<Event>
     *
     * @throws ApiException
     */
    public function page(): Page
    {
        return $this->reader()->page($this->listArguments(\microtime(true)));
    }

    /**
     * Every matching event, in the order they changed, each once at its latest version.
     *
     * @return list<Event>
     *
     * @throws \LogicException For a query with {@see newest()}.
     * @throws ApiException
     */
    public function all(): array
    {
        $this->refuseState('events()->all()', newest: true);

        return $this->reader()->all($this->listArguments(\microtime(true)));
    }

    /**
     * The first matching event: the oldest, or the latest with {@see newest()}.
     *
     * @throws \LogicException For a query with {@see limit()}.
     * @throws ScanIncomplete In newest order, the server's time limit cut every page until the client's timeout.
     * @throws ApiException
     */
    public function first(): ?Event
    {
        $this->refuseState('events()->first()', limit: true);

        return $this->reader()->first($this->listArguments(\microtime(true)), $this->newest);
    }

    /**
     * The cursor of now of the event stream. The filter of the query is not sent: a mark is stream-wide.
     *
     * @return non-empty-string
     *
     * @throws ApiException
     */
    public function mark(): string
    {
        return $this->reader()->mark();
    }

    /**
     * One request of `GET /api/events/wait`: returns once `$count` matching events came, or when the wait runs out. Without
     * {@see since()}, the cursor of now is taken first.
     *
     * @param int $count 1 to 50.
     * @param float|null $timeout Seconds, 0 to 50; the client's timeout by default, cut to 50.
     *
     * @return WaitResult<Event>
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws ApiException
     */
    public function wait(int $count = 1, ?float $timeout = null): WaitResult
    {
        $this->refuseState('events()->wait()', newest: true, limit: true);
        self::checkWait($count, 50, $timeout);
        $arguments = $this->filterArguments(\microtime(true));
        $arguments['since'] = $this->since ?? $this->reader()->mark();

        return $this->reader()->wait($arguments, $count, $timeout ?? \min($this->client->timeout, Limits::WAIT));
    }

    /**
     * Waits until `$count` distinct matching events came, in as many requests of the wait as it takes. Without
     * {@see since()}, the cursor of now is taken first.
     *
     * An event updated in place comes again, and each version goes through `$until`: passing, it replaces the older
     * version among the matched events; failing, the event leaves the matched ones for the rejected ones. The result
     * is what arrived, not a re-check of the store.
     *
     * @param int $count 1 or more.
     * @param float|null $timeout Seconds, the client's timeout by default; 0 reads what has already arrived. The
     *        deadline is soft: past it, the events already stored are read on, 50 a call, for at most the client's
     *        timeout; the overrun is at most the call in flight, the client's timeout and one more server check.
     * @param (callable(Event): bool)|null $until Turns down the events it returns false for.
     *
     * @return non-empty-list<Event>
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws WaitTimeout<Event>
     * @throws ApiException
     */
    public function waitFor(int $count = 1, ?float $timeout = null, ?callable $until = null): array
    {
        $this->refuseState('events()->waitFor()', newest: true, limit: true);
        self::checkWaitFor($count, $timeout);
        $filter = $this->filterArguments(\microtime(true));

        /** @var non-empty-list<Event> */
        return $this->reader()->waitFor(
            $filter,
            $this->since ?? $this->reader()->mark(),
            $count,
            $timeout ?? $this->client->timeout,
            self::describeFilter($filter),
            $until === null ? null : \Closure::fromCallable($until),
        );
    }

    /**
     * Deletes the matching events but the pinned ones: `DELETE /api/events`.
     *
     * A query without {@see since()} and without a filter is refused unless `$all`, so a forgotten filter does not
     * wipe the store; `$all` with a filter is refused too.
     *
     * @param bool $all Delete every event, but the pinned ones unless `$includePinned`.
     * @param bool $includePinned Delete the matching pinned events too.
     *
     * @throws \LogicException For a query with {@see newest()}, {@see limit()} or {@see withText()}.
     * @throws ApiException
     */
    public function clear(bool $all = false, bool $includePinned = false): ClearResult
    {
        $this->refuseState('events()->clear()', newest: true, limit: true);
        $this->maxLength === null or throw new \LogicException("events()->clear() can't send withText().");
        $narrowed = $this->since !== null || $this->filter !== [] || $this->from !== null || $this->to !== null;
        $narrowed || $all or throw new \LogicException(
            'clear() of a query without since() and without a filter deletes every event: pass `all: true` for that.',
        );
        $narrowed && $all and throw new \LogicException(
            'clear(all: true) deletes every event: it takes no since() and no filter.',
        );

        $arguments = $this->filterArguments(\microtime(true));
        $this->since === null or $arguments['since'] = $this->since;
        $query = (Stream::events($this->client)->parameters)($arguments, false);
        // The query of a delete takes no page nor order
        unset($query['limit'], $query['order']);
        $answer = $this->client->json('DELETE', '/api/events', $query, ['keep_pinned' => !$includePinned], Limits::SCAN);
        $where = 'the answer of `DELETE /api/events`';

        return new ClearResult(Data::int($answer, 'removed', $where), Data::int($answer, 'kept_pinned', $where, 0));
    }

    /**
     * @return Reader<Event>
     */
    private function reader(): Reader
    {
        return new Reader($this->client, Stream::events($this->client, $this->maxLength));
    }
}
