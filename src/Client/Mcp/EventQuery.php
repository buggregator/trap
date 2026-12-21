<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Check;
use Buggregator\Trap\Client\Mcp\Internal\Data;
use Buggregator\Trap\Client\Mcp\Internal\Limits;
use Buggregator\Trap\Client\Mcp\Internal\Reader;
use Buggregator\Trap\Client\Mcp\Internal\Stream;
use Buggregator\Trap\Client\Mcp\Internal\Time;

/**
 * An immutable query of events: each filter method returns a new query, a terminal method calls the server.
 *
 * Every filter goes to the server. A filter the server would refuse fails here, at the line that made it; a
 * terminal method refuses a query that holds state it can't send, rather than dropping it.
 *
 * ```php
 * $mark = $mcp->mark();
 * // ... run the code under test
 * [$mail] = $mcp->events()->since($mark)->type('smtp')->where(['to' => 'ann@example.com'])->waitFor();
 * ```
 *
 * @see spec/mcp/tools/event_filter.md
 */
final class EventQuery
{
    /** @var non-empty-string|null */
    private ?string $since = null;

    /** @var array<non-empty-string, mixed> The filter arguments but the times. */
    private array $filter = [];

    private float|string|null $from = null;
    private float|string|null $to = null;
    private bool $newest = false;
    private ?int $limit = null;
    private ?int $maxLength = null;

    /**
     * @internal Built by {@see Mcp::events()}.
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
        $since instanceof Mark and $since = $since->events;
        $since === '' and throw new \InvalidArgumentException(
            '`since` must not be empty: take a mark before the code runs, with $mcp->mark().',
        );

        return $this->with(static fn(self $query): Mark|string => $query->since = $since);
    }

    /**
     * Only the events of these types, as `var-dump`, `smtp`, `monolog`, `sentry`, `http-dump`, `profiler`.
     *
     * @throws \LogicException For a query that has types already.
     */
    public function type(string ...$types): self
    {
        $types = Check::strings(\array_values($types), 'type');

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
     * for any characters; a number an equal number; a list when any of its values does.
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
        return $this->withFilter('search', Check::words($words));
    }

    /**
     * Only the events whose summary or text matches the PCRE pattern, given without delimiters, in any case.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function match(string $pattern): self
    {
        $query = $this->withFilter('search', Check::string($pattern, 'match'));
        $query->filter['regex'] = true;

        return $query;
    }

    /**
     * Only the events caught at this time or later: a timestamp, a date, ISO 8601 (UTC without an offset), or a
     * duration back from the start of the terminal method, as `5m`.
     *
     * @throws \LogicException For a query that has a `from` already.
     */
    public function from(float|int|\DateTimeInterface|string $time): self
    {
        $time = Time::check($time, 'from');
        $this->from === null or throw $this->alreadySet('from');

        return $this->with(static fn(self $query): float|string => $query->from = $time);
    }

    /**
     * Only the events caught at this time or earlier; the forms of {@see from()}.
     *
     * @throws \LogicException For a query that has a `to` already.
     */
    public function to(float|int|\DateTimeInterface|string $time): self
    {
        $time = Time::check($time, 'to');
        $this->to === null or throw $this->alreadySet('to');

        return $this->with(static fn(self $query): float|string => $query->to = $time);
    }

    /**
     * The latest events, newest first, for {@see page()} and {@see first()}; the default is oldest first.
     */
    public function newest(): self
    {
        return $this->with(static fn(self $query): true => $query->newest = true);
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
     * The most events of a {@see page()}, or the page size of {@see all()}.
     *
     * @param int $limit 1 to 200; the server's default is 50.
     */
    public function limit(int $limit): self
    {
        $limit = Check::range($limit, 1, 200, 'limit');

        return $this->with(static fn(self $query): int => $query->limit = $limit);
    }

    /**
     * One call of `events_list`. A page may be empty with `hasMore` when the server stopped at its time limit.
     *
     * @return Page<Event>
     *
     * @throws McpException
     */
    public function page(): Page
    {
        return $this->reader()->page($this->listArguments(\microtime(true)) + $this->textArguments());
    }

    /**
     * Every matching event, in the order they changed, each once at its latest version.
     *
     * @return list<Event>
     *
     * @throws \LogicException For a query with {@see newest()}.
     * @throws McpException
     */
    public function all(): array
    {
        $this->refuse('all()', newest: true);

        return $this->reader()->all($this->listArguments(\microtime(true)) + $this->textArguments());
    }

    /**
     * The first matching event: the oldest, or the latest with {@see newest()}.
     *
     * @throws \LogicException For a query with {@see limit()}.
     * @throws ScanIncomplete In newest order, the server's time limit cut every page until the client's timeout.
     * @throws McpException
     */
    public function first(): ?Event
    {
        $this->refuse('first()', limit: true);

        return $this->reader()->first($this->listArguments(\microtime(true)) + $this->textArguments(), $this->newest);
    }

    /**
     * The cursor of now of the event stream. The filter of the query is not sent: a mark is stream-wide.
     *
     * @return non-empty-string
     *
     * @throws McpException
     */
    public function mark(): string
    {
        return $this->reader()->mark();
    }

    /**
     * One call of `events_wait`: returns once `$count` matching events came, or when the wait runs out. Without
     * {@see since()}, the cursor of now is taken first.
     *
     * @param int $count 1 to 50.
     * @param float|null $timeout Seconds, 0 to 50; the client's timeout by default, cut to 50.
     *
     * @return WaitResult<Event>
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws McpException
     */
    public function wait(int $count = 1, ?float $timeout = null): WaitResult
    {
        $this->refuse('wait()', newest: true, limit: true);
        Check::range($count, 1, 50, 'count');
        $timeout === null || $timeout >= 0.0 && $timeout <= Limits::WAIT or throw new \InvalidArgumentException(
            'The timeout of one wait() is 0 to 50 seconds: waitFor() waits longer.',
        );
        $arguments = $this->filterArguments(\microtime(true)) + $this->textArguments();
        $arguments['since'] = $this->since ?? $this->reader()->mark();

        return $this->reader()->wait($arguments, $count, $timeout ?? \min($this->client->timeout, Limits::WAIT));
    }

    /**
     * Waits until `$count` distinct matching events came, in as many `events_wait` calls as it takes. Without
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
     * @throws McpException
     */
    public function waitFor(int $count = 1, ?float $timeout = null, ?callable $until = null): array
    {
        $this->refuse('waitFor()', newest: true, limit: true);
        $count >= 1 or throw new \InvalidArgumentException("`count` takes 1 or more, got {$count}.");
        $timeout === null || $timeout >= 0.0 && \is_finite($timeout) or throw new \InvalidArgumentException(
            'The timeout of waitFor() is 0 seconds or more.',
        );
        $filter = $this->filterArguments(\microtime(true));
        $since = $this->since ?? $this->reader()->mark();

        /** @var non-empty-list<Event> */
        return $this->reader()->waitFor(
            $filter + $this->textArguments(),
            $since,
            $count,
            $timeout ?? $this->client->timeout,
            $until === null ? null : \Closure::fromCallable($until),
            $this->describe($filter),
        );
    }

    /**
     * Deletes the matching events but the pinned ones, in as many calls as the server's time limit takes.
     *
     * A query without {@see since()} and without a filter is refused unless `$all`, so a forgotten filter does not
     * wipe the store; `$all` with a filter is refused too.
     *
     * @param bool $all Delete every event, but the pinned ones unless `$includePinned`.
     * @param bool $includePinned Delete the matching pinned events too.
     *
     * @throws \LogicException For a query with {@see newest()}, {@see limit()} or {@see withText()}.
     * @throws McpException
     */
    public function clear(bool $all = false, bool $includePinned = false): ClearResult
    {
        $this->refuse('clear()', newest: true, limit: true, text: true);
        $narrowed = $this->since !== null || $this->filter !== [] || $this->from !== null || $this->to !== null;
        $narrowed || $all or throw new \LogicException(
            'clear() of a query without since() and without a filter deletes every event: pass `all: true` for that.',
        );
        $narrowed && $all and throw new \LogicException(
            'clear(all: true) deletes every event: it takes no since() and no filter.',
        );

        $arguments = $this->filterArguments(\microtime(true));
        $this->since === null or $arguments['since'] = $this->since;
        $includePinned and $arguments['include_pinned'] = true;
        $removed = 0;
        $keptPinned = 0;
        do {
            $answer = $this->client->structured('events_clear', $arguments, Limits::SCAN);
            $where = 'the result of `events_clear`';
            $removed += Data::int($answer, 'removed', $where);
            $keptPinned += Data::int($answer, 'kept_pinned', $where, 0);
            $incomplete = Data::bool($answer, 'incomplete', $where, false);
            $incomplete and $arguments['since'] = Data::string($answer, 'cursor', $where);
        } while ($incomplete);

        return new ClearResult($removed, $keptPinned);
    }

    /**
     * @param array<non-empty-string, mixed> $filter
     */
    private function describe(array $filter): string
    {
        return $filter === []
            ? 'any filter'
            : \json_encode($filter, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * A condition given again would replace the first one and widen the query, as a second `type()` before a
     * `clear()`.
     */
    private function alreadySet(string $name): \LogicException
    {
        return new \LogicException("The query has `{$name}` already: build a new query for another one.");
    }

    /**
     * @param \Closure(self): mixed $change
     */
    private function with(\Closure $change): self
    {
        $query = clone $this;
        $change($query);

        return $query;
    }

    /**
     * @param non-empty-string $name
     *
     * @throws \LogicException For a filter the query holds already.
     */
    private function withFilter(string $name, mixed $value): self
    {
        \array_key_exists($name, $this->filter) and throw $this->alreadySet($name === 'search' && isset($this->filter['regex']) ? 'match' : $name);
        $query = clone $this;
        /** @psalm-suppress MixedAssignment */
        $query->filter[$name] = $value;

        return $query;
    }

    /**
     * @throws \LogicException
     */
    private function refuse(string $terminal, bool $newest = false, bool $limit = false, bool $text = false): void
    {
        $newest && $this->newest and throw new \LogicException("events()->{$terminal} can't send newest().");
        $limit && $this->limit !== null and throw new \LogicException("events()->{$terminal} can't send limit().");
        $text && $this->maxLength !== null and throw new \LogicException("events()->{$terminal} can't send withText().");
    }

    /**
     * The filter, with a duration of `from` or `to` fixed as the timestamp it counts back to from `$now`.
     *
     * @return array<non-empty-string, mixed>
     */
    private function filterArguments(float $now): array
    {
        $arguments = $this->filter;
        $this->from === null or $arguments['from'] = Time::fix($this->from, $now);
        $this->to === null or $arguments['to'] = Time::fix($this->to, $now);

        return $arguments;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    private function listArguments(float $now): array
    {
        $arguments = $this->filterArguments($now);
        $this->since === null or $arguments['since'] = $this->since;
        $this->newest and $arguments['order'] = 'newest';
        $this->limit === null or $arguments['limit'] = $this->limit;

        return $arguments;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    private function textArguments(): array
    {
        return $this->maxLength === null ? [] : ['include' => 'text', 'max_length' => $this->maxLength];
    }

    /**
     * @return Reader<Event>
     */
    private function reader(): Reader
    {
        return new Reader($this->client, Stream::events($this->client));
    }
}
