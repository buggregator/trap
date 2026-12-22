<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Check;
use Buggregator\Trap\Client\Mcp\Internal\Data;
use Buggregator\Trap\Client\Mcp\Internal\Limits;
use Buggregator\Trap\Client\Mcp\Internal\QueryState;
use Buggregator\Trap\Client\Mcp\Internal\Reader;
use Buggregator\Trap\Client\Mcp\Internal\Stream;

/**
 * An immutable query of the log lines of every source: Monolog records, Sentry logs and OpenTelemetry logs. Each
 * filter method returns a new query, a terminal method calls the server.
 *
 * ```php
 * $mark = $mcp->mark();
 * // ... run the code under test
 * $errors = $mcp->logs()->since($mark)->traceId($traceId)->level('error', 'fatal')->waitFor();
 * ```
 *
 * @see spec/mcp/tools/logs_list.md
 */
final class LogQuery
{
    use QueryState;

    private const SOURCES = ['monolog', 'sentry', 'otel'];
    private const LEVELS = ['trace', 'debug', 'info', 'warn', 'error', 'fatal'];

    /**
     * @internal Built by {@see Mcp::logs()}.
     */
    public function __construct(
        private readonly Caller $client,
    ) {}

    /**
     * Only the lines added or changed after the mark, or after the `cursor` of an earlier page.
     *
     * @throws \InvalidArgumentException For an empty cursor.
     */
    public function since(Mark|string $since): self
    {
        return $this->withSince($since instanceof Mark ? $since->logs : $since);
    }

    /**
     * Only the lines of these sources: `monolog`, `sentry`, `otel`.
     *
     * @throws \LogicException For a query that has sources already.
     */
    public function source(string ...$sources): self
    {
        $sources = Check::oneOf(\array_values($sources), self::SOURCES, 'source');

        return $this->withFilter('source', \count($sources) === 1 ? $sources[0] : $sources);
    }

    /**
     * Only the lines of these levels: `trace`, `debug`, `info`, `warn`, `error`, `fatal`. A Monolog `NOTICE` is
     * `info`, `WARNING` is `warn`, `CRITICAL`, `ALERT` and `EMERGENCY` are `fatal`.
     *
     * @throws \LogicException For a query that has levels already.
     */
    public function level(string ...$levels): self
    {
        $levels = Check::oneOf(\array_values($levels), self::LEVELS, 'level');

        return $this->withFilter('level', \count($levels) === 1 ? $levels[0] : $levels);
    }

    /**
     * Only the Monolog records of this channel, as sent.
     *
     * @throws \LogicException For a query that has a channel already.
     */
    public function channel(string $channel): self
    {
        return $this->withFilter('channel', self::trimmed($channel, 'channel'));
    }

    /**
     * Only the Sentry and OpenTelemetry logs of this service, as sent.
     *
     * @throws \LogicException For a query that has a service already.
     */
    public function service(string $service): self
    {
        return $this->withFilter('service', self::trimmed($service, 'service'));
    }

    /**
     * Only the lines of this trace, the logs of one request; the ID matches in any case. A Monolog record has it
     * from `extra.trace_id` or `context.trace_id`.
     *
     * @throws \LogicException For a query that has a trace ID already.
     */
    public function traceId(string $traceId): self
    {
        return $this->withFilter('trace_id', Check::string($traceId, 'traceId'));
    }

    /**
     * Only the lines of this span; Monolog records have none.
     *
     * @throws \LogicException For a query that has a span ID already.
     */
    public function spanId(string $spanId): self
    {
        return $this->withFilter('span_id', Check::string($spanId, 'spanId'));
    }

    /**
     * Only the lines of these projects; `default` for the lines sent without one.
     *
     * @throws \LogicException For a query that has projects already.
     */
    public function project(string ...$projects): self
    {
        $projects = Check::strings(\array_values($projects), 'project');

        return $this->withFilter('project', \count($projects) === 1 ? $projects[0] : $projects);
    }

    /**
     * Only the lines whose message or attribute values hold all these words, in any order and case; `"quoted
     * text"` is one phrase.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function search(string $words): self
    {
        return $this->withSearch($words);
    }

    /**
     * Only the lines whose message or attribute values match the PCRE pattern, given without delimiters, in any
     * case.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function match(string $pattern): self
    {
        return $this->withMatch($pattern);
    }

    /**
     * Only the lines made at this time or later: a timestamp, a date, ISO 8601 (UTC without an offset), or a
     * duration back from the start of the terminal method, as `5m`. A line without a time is left out.
     *
     * @throws \LogicException For a query that has a `from` already.
     */
    public function from(float|int|\DateTimeInterface|string $time): self
    {
        return $this->withFrom($time);
    }

    /**
     * Only the lines made at this time or earlier; the forms of {@see from()}.
     *
     * @throws \LogicException For a query that has a `to` already.
     */
    public function to(float|int|\DateTimeInterface|string $time): self
    {
        return $this->withTo($time);
    }

    /**
     * The latest lines by their time, newest first, for {@see page()}; the default is the order they came.
     *
     * The server sorts by the time a line was made but checks the lines in the order they came, so a page its time
     * limit cut may leave out a line newer than those it returns: {@see first()} refuses this order.
     */
    public function newest(): self
    {
        return $this->withNewest();
    }

    /**
     * The most lines of a {@see page()}, or the page size of {@see all()}.
     *
     * @param int $limit 1 to 200; the server's default is 50.
     */
    public function limit(int $limit): self
    {
        return $this->withLimit($limit, 200);
    }

    /**
     * One call of `logs_list`. A page may be empty with `hasMore` when the server stopped at its time limit.
     *
     * @throws McpException
     */
    public function page(): LogPage
    {
        [$page, $answer] = $this->reader()->pageAndAnswer($this->listArguments(\microtime(true)));

        return new LogPage($page->items, $page->cursor, $page->hasMore, self::total($answer, 'logs_list'));
    }

    /**
     * Every matching line, in the order they came, each once at its latest version.
     *
     * @return list<LogLine>
     *
     * @throws \LogicException For a query with {@see newest()}.
     * @throws McpException
     */
    public function all(): array
    {
        $this->refuseState('logs()->all()', newest: true);

        return $this->reader()->all($this->listArguments(\microtime(true)));
    }

    /**
     * The first matching line, in the order they came.
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws McpException
     */
    public function first(): ?LogLine
    {
        $this->refuseState('logs()->first()', newest: true, limit: true);

        return $this->reader()->first($this->listArguments(\microtime(true)), false);
    }

    /**
     * The cursor of now of the log stream. The filter of the query is not sent: a mark is stream-wide.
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
     * One call of `logs_wait`: returns once `$count` matching lines came, or when the wait runs out. Without
     * {@see since()}, the cursor of now is taken first.
     *
     * @param int $count 1 to 200.
     * @param float|null $timeout Seconds, 0 to 50; the client's timeout by default, cut to 50.
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws McpException
     */
    public function wait(int $count = 1, ?float $timeout = null): LogWaitResult
    {
        $this->refuseState('logs()->wait()', newest: true, limit: true);
        self::checkWait($count, 200, $timeout);
        $arguments = $this->filterArguments(\microtime(true));
        $arguments['since'] = $this->since ?? $this->reader()->mark();
        [$result, $answer] = $this->reader()->waitAndAnswer(
            $arguments,
            $count,
            $timeout ?? \min($this->client->timeout, Limits::WAIT),
        );

        return new LogWaitResult(
            $result->items,
            $result->cursor,
            $result->hasMore,
            $result->timedOut,
            self::total($answer, 'logs_wait'),
        );
    }

    /**
     * Waits until `$count` distinct matching lines came, in as many `logs_wait` calls as it takes. Without
     * {@see since()}, the cursor of now is taken first.
     *
     * A Monolog record updated in place comes again, and each version goes through `$until`: passing, it replaces
     * the older version among the matched lines; failing, the line leaves the matched ones for the rejected ones.
     * The result is what arrived, not a re-check of the store.
     *
     * @param int $count 1 or more.
     * @param float|null $timeout Seconds, the client's timeout by default; 0 reads what has already arrived. The
     *        deadline is soft: past it, the lines already stored are read on, 200 a call, for at most the client's
     *        timeout; the overrun is at most the call in flight, the client's timeout and one more server check.
     * @param (callable(LogLine): bool)|null $until Turns down the lines it returns false for.
     *
     * @return non-empty-list<LogLine>
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws WaitTimeout<LogLine>
     * @throws McpException
     */
    public function waitFor(int $count = 1, ?float $timeout = null, ?callable $until = null): array
    {
        $this->refuseState('logs()->waitFor()', newest: true, limit: true);
        self::checkWaitFor($count, $timeout);
        $filter = $this->filterArguments(\microtime(true));
        $stream = Stream::logs($this->client);

        /** @var non-empty-list<LogLine> */
        return $this->reader()->waitFor(
            $filter,
            $this->since ?? $this->reader()->mark(),
            $count,
            $timeout ?? $this->client->timeout,
            self::describeFilter($filter),
            static fn(LogLine $line): LogLine => $line,
            $stream->line,
            $until === null ? null : \Closure::fromCallable($until),
        );
    }

    /**
     * The server drops the spaces at either end of a channel or a service, so one of spaces only takes nothing.
     *
     * @return non-empty-string
     *
     * @throws \InvalidArgumentException
     */
    private static function trimmed(string $value, string $name): string
    {
        $value = Check::string($value, $name);
        \trim($value) === '' and throw new \InvalidArgumentException("`{$name}` must not be only spaces.");

        return $value;
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @throws McpException
     */
    private static function total(array $answer, string $tool): int
    {
        return Data::int($answer, 'total', "the result of `{$tool}`");
    }

    /**
     * @return Reader<LogLine>
     */
    private function reader(): Reader
    {
        return new Reader($this->client, Stream::logs($this->client));
    }
}
