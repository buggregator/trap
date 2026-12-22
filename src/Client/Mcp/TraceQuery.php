<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Check;
use Buggregator\Trap\Client\Mcp\Internal\Limits;
use Buggregator\Trap\Client\Mcp\Internal\QueryState;
use Buggregator\Trap\Client\Mcp\Internal\Reader;
use Buggregator\Trap\Client\Mcp\Internal\Stream;

/**
 * An immutable query of traces: each filter method returns a new query, a terminal method calls the server.
 *
 * Every filter goes to the server, which checks it on each part of a trace as it arrives: a wait for a filter that
 * says the trace is whole, as {@see hasRoot()} or {@see spans()}, ends when it is. A check no filter expresses goes
 * to `until` of {@see waitFor()}.
 *
 * ```php
 * $mark = $mcp->mark();
 * // ... run the code under test
 * [$tree] = $mcp->traces()->since($mark)->name('POST /checkout')->hasRoot()
 *     ->waitFor(until: fn(TraceTree $t): bool => \count($t->findAll(op: 'db*')) >= 3);
 * ```
 *
 * @see spec/mcp/tools/traces_list.md
 */
final class TraceQuery
{
    use QueryState;

    private const SOURCES = ['sentry', 'otel'];

    /** The most spans of the trees a wait reads: the server's default of 300 would cut the trees a test looks into. */
    private const MAX_SPANS = 2_000;

    /**
     * @internal Built by {@see Mcp::traces()}.
     */
    public function __construct(
        private readonly Caller $client,
    ) {}

    /**
     * Only the traces changed after the mark, or after the `cursor` of an earlier page.
     *
     * @throws \InvalidArgumentException For an empty cursor.
     */
    public function since(Mark|string $since): self
    {
        return $this->withSince($since instanceof Mark ? $since->traces : $since);
    }

    /**
     * Only these traces; a trace ID matches in any case.
     *
     * @throws \LogicException For a query that has trace IDs already.
     */
    public function traceId(string ...$ids): self
    {
        $ids = Check::strings(\array_values($ids), 'traceId');

        return $this->withFilter('trace_id', \count($ids) === 1 ? $ids[0] : $ids);
    }

    /**
     * Only the part of each trace sent to these projects: a row sums up only that part. With one project, a row's
     * {@see Trace::tree()} and the trees of {@see waitFor()} hold only that part too.
     *
     * @throws \LogicException For a query that has projects already.
     */
    public function project(string ...$projects): self
    {
        // A repeated project is one project: the trees of the rows hold only its part then
        $projects = \array_values(\array_unique(Check::strings(\array_values($projects), 'project')));

        return $this->withFilter('project', \count($projects) === 1 ? $projects[0] : $projects);
    }

    /**
     * Only the traces with a part from this source.
     *
     * @param 'sentry'|'otel' $source
     *
     * @throws \LogicException For a query that has a source already.
     */
    public function source(string $source): self
    {
        return $this->withFilter('source', Check::oneOf([$source], self::SOURCES, 'source')[0]);
    }

    /**
     * Only the traces with an error: a failed span, a Sentry error of the trace, or an error log line of it.
     */
    public function hasErrors(): self
    {
        return $this->withFilter('has_errors', true);
    }

    /**
     * Only the traces with a group of repeated queries, the N+1 pattern.
     */
    public function nPlusOne(): self
    {
        return $this->withFilter('n_plus_one', true);
    }

    /**
     * Only the traces with a part of these services; a name matches in any case, `*` standing for any characters.
     *
     * @throws \LogicException For a query that has services already.
     */
    public function service(string ...$services): self
    {
        $services = Check::strings(\array_values($services), 'service');

        return $this->withFilter('service', \count($services) === 1 ? $services[0] : $services);
    }

    /**
     * Only the traces whose root is named so, as `GET /api/*`: the whole name in any case, `*` for any characters.
     *
     * @throws \LogicException For a query that has a name already.
     */
    public function name(string $pattern): self
    {
        return $this->withFilter('name', Check::string($pattern, 'name'));
    }

    /**
     * Only the traces that last this long or longer, from the earliest start to the latest end of any span; a trace
     * of unknown duration does not match.
     *
     * @throws \LogicException For a query that has a duration already.
     */
    public function minDurationMs(float $ms): self
    {
        $ms >= 0.0 && \is_finite($ms) or throw new \InvalidArgumentException(
            "`minDurationMs` takes 0 or more milliseconds, got {$ms}.",
        );

        return $this->withFilter('min_duration_ms', $ms);
    }

    /**
     * Only the traces where each condition is met by a span; two conditions may be met by the same span. Another
     * `spans()` adds its conditions.
     *
     * @param SpanCondition|array<array-key, mixed> ...$conditions A condition, or its array of the contract's keys,
     *        as `['op' => 'db*', 'attributes' => ['db.system' => 'mysql']]`.
     *
     * @throws \InvalidArgumentException Without a condition, or for a condition {@see SpanCondition} refuses.
     */
    public function spans(SpanCondition|array ...$conditions): self
    {
        $conditions === [] and throw new \InvalidArgumentException('`spans` takes one condition at least.');
        /** @var list<array<non-empty-string, mixed>> $held */
        $held = $this->filter['spans'] ?? [];
        foreach ($conditions as $condition) {
            $held[] = ($condition instanceof SpanCondition ? $condition : SpanCondition::fromArray($condition))->toArray();
        }

        $query = clone $this;
        $query->filter['spans'] = $held;

        return $query;
    }

    /**
     * Only the traces of at least this many spans and transactions.
     *
     * @param int $count 1 or more.
     *
     * @throws \LogicException For a query that has a span count already.
     */
    public function minSpans(int $count): self
    {
        return $this->withFilter('min_spans', Check::range($count, 1, \PHP_INT_MAX, 'minSpans'));
    }

    /**
     * Only the traces whose root transaction has arrived, a sign the service is done with the request; with
     * `false`, those still without it.
     *
     * @throws \LogicException For a query that has this condition already.
     */
    public function hasRoot(bool $hasRoot = true): self
    {
        return $this->withFilter('has_root', $hasRoot);
    }

    /**
     * Only the traces whose spans hold all these words, in any order and case: their names, status messages,
     * attributes and events; `"quoted text"` is one phrase.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function search(string $words): self
    {
        return $this->withSearch($words);
    }

    /**
     * Only the traces whose spans match the PCRE pattern, given without delimiters, in any case.
     *
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    public function match(string $pattern): self
    {
        return $this->withMatch($pattern);
    }

    /**
     * Only the traces last changed at this time or later: a timestamp, a date, ISO 8601 (UTC without an offset), or
     * a duration back from the start of the terminal method, as `5m`.
     *
     * @throws \LogicException For a query that has a `from` already.
     */
    public function from(float|int|\DateTimeInterface|string $time): self
    {
        return $this->withFrom($time);
    }

    /**
     * Only the traces last changed at this time or earlier; the forms of {@see from()}.
     *
     * @throws \LogicException For a query that has a `to` already.
     */
    public function to(float|int|\DateTimeInterface|string $time): self
    {
        return $this->withTo($time);
    }

    /**
     * The latest changed traces, newest first, for {@see page()} and {@see first()}; the default is oldest first.
     */
    public function newest(): self
    {
        return $this->withNewest();
    }

    /**
     * The most traces of a {@see page()}, or the page size of {@see all()}.
     *
     * @param int $limit 1 to 100; the server's default is 20.
     */
    public function limit(int $limit): self
    {
        return $this->withLimit($limit, 100);
    }

    /**
     * One call of `traces_list`. A page may be empty with `hasMore` when the server stopped at its time limit.
     *
     * @return Page<Trace>
     *
     * @throws McpException
     */
    public function page(): Page
    {
        return $this->reader()->page($this->listArguments(\microtime(true)));
    }

    /**
     * Every matching trace, in the order they changed, each once at its latest change.
     *
     * @return list<Trace>
     *
     * @throws \LogicException For a query with {@see newest()}.
     * @throws McpException
     */
    public function all(): array
    {
        $this->refuseState('traces()->all()', newest: true);

        return $this->reader()->all($this->listArguments(\microtime(true)));
    }

    /**
     * The first matching trace: the oldest change, or the latest with {@see newest()}.
     *
     * @throws \LogicException For a query with {@see limit()}.
     * @throws ScanIncomplete In newest order, the server's time limit cut a page: a match may be left unchecked.
     * @throws McpException
     */
    public function first(): ?Trace
    {
        $this->refuseState('traces()->first()', limit: true);

        return $this->reader()->first($this->listArguments(\microtime(true)), $this->newest);
    }

    /**
     * The cursor of now of the trace stream. The filter of the query is not sent: a mark is stream-wide.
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
     * One call of `traces_wait`: returns once `$count` matching traces changed, or when the wait runs out. Without
     * {@see since()}, the cursor of now is taken first.
     *
     * @param int $count 1 to 50.
     * @param float|null $timeout Seconds, 0 to 50; the client's timeout by default, cut to 50.
     *
     * @return WaitResult<Trace>
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws McpException
     */
    public function wait(int $count = 1, ?float $timeout = null): WaitResult
    {
        $this->refuseState('traces()->wait()', newest: true, limit: true);
        self::checkWait($count, 50, $timeout);
        $arguments = $this->filterArguments(\microtime(true));
        $arguments['since'] = $this->since ?? $this->reader()->mark();

        return $this->reader()->wait($arguments, $count, $timeout ?? \min($this->client->timeout, Limits::WAIT));
    }

    /**
     * Waits until `$count` distinct matching traces came, in as many `traces_wait` calls as it takes, and reads the
     * tree of each with `trace_get`. Without {@see since()}, the cursor of now is taken first.
     *
     * A trace comes again whenever it changes, as when more spans arrive, and each version goes through `$until`:
     * passing, it replaces the older version among the matched trees; failing, the trace leaves the matched ones
     * for the rejected ones. A trace gone before its tree was read leaves both. The result is what arrived, not a
     * re-check of the store.
     *
     * A tree holds at most 2 000 spans; one cut there has {@see TraceTree::$spansOmitted}. With one
     * {@see project()}, a tree holds that part of the trace; with several, the whole trace.
     *
     * @param int $count 1 or more.
     * @param float|null $timeout Seconds, the client's timeout by default; 0 reads what has already arrived. The
     *        deadline is soft: past it, the traces already stored are read on, 50 a call, for at most the client's
     *        timeout; the overrun is at most the call in flight, the client's timeout, one more server check, and
     *        the `trace_get` calls of the traces those calls returned.
     * @param (callable(TraceTree): bool)|null $until Turns down the trees it returns false for.
     *
     * @return non-empty-list<TraceTree>
     *
     * @throws \LogicException For a query with {@see newest()} or {@see limit()}.
     * @throws WaitTimeout<TraceTree>
     * @throws McpException
     */
    public function waitFor(int $count = 1, ?float $timeout = null, ?callable $until = null): array
    {
        $this->refuseState('traces()->waitFor()', newest: true, limit: true);
        self::checkWaitFor($count, $timeout);
        $filter = $this->filterArguments(\microtime(true));
        $since = $this->since ?? $this->reader()->mark();
        $client = $this->client;
        $project = $this->singleProject();

        /** @var non-empty-list<TraceTree> */
        return $this->reader()->waitFor(
            $filter,
            $since,
            $count,
            $timeout ?? $client->timeout,
            self::describeFilter($filter),
            static function (Trace $trace) use ($client, $project): ?TraceTree {
                try {
                    return TraceTree::get($client, $trace->traceId, $project, self::MAX_SPANS);
                } catch (NotFound) {
                    return null;
                }
            },
            static fn(TraceTree $tree): string => \sprintf(
                '%s %s: %d spans, %s',
                $tree->traceId,
                $tree->transaction?->transactionName ?? self::rootName($tree),
                $tree->summary->spanCount,
                $tree->summary->status,
            ),
            $until === null ? null : \Closure::fromCallable($until),
        );
    }

    /**
     * The name of a trace while its root transaction has not arrived, by the rule of a trace row: the description of
     * a span without a parent before one whose parent has not arrived, then of the earliest.
     */
    private static function rootName(TraceTree $tree): string
    {
        $ids = [];
        foreach ($tree->spans as $span) {
            $ids[$span->spanId] = true;
        }

        $root = null;
        foreach ($tree->spans as $span) {
            $parentId = $span->parentSpanId;
            if ($parentId !== null && ($parentId === $span->spanId || isset($ids[$parentId]))) {
                continue;
            }

            $rank = [$parentId === null ? 0 : 1, $span->startOffsetMs ?? \INF];
            if ($root === null || $rank < $root[0]) {
                $root = [$rank, $span];
            }
        }

        $description = $root[1]->description ?? null;

        return $description === null || $description === '' ? '(no root)' : $description;
    }

    /**
     * The project of a query of exactly one: its rows and trees cover that part of a trace.
     *
     * @return non-empty-string|null
     */
    private function singleProject(): ?string
    {
        /** @var mixed $project */
        $project = $this->filter['project'] ?? null;

        return \is_string($project) && $project !== '' ? $project : null;
    }

    /**
     * @return Reader<Trace>
     */
    private function reader(): Reader
    {
        return new Reader($this->client, Stream::traces($this->client, $this->singleProject()));
    }
}
