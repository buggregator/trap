<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\Cursor;
use Buggregator\Trap\Module\Mcp\Tool\Scan;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Server\Telemetry\Insight\Finding;
use Buggregator\Trap\Server\Telemetry\Insight\RepeatedQuery;
use Buggregator\Trap\Server\Telemetry\Insight\TraceInsights;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\View\TraceCounts;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Buggregator\Trap\Server\Telemetry\View\TraceFilter;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary;
use Buggregator\Trap\Support\TimeSlice;

/**
 * The traces of the {@see TelemetryStore} changed after a cursor that match a {@see TraceFilter}, a row each with
 * the fields of the trace list of the web UI: the traces of Sentry SDKs and of OTLP exporters alike. A trace
 * changes with its spans and transactions, and with its counts, see {@see TraceEvents}.
 *
 * @internal
 *
 * @psalm-type TraceRow = array{
 *     trace_id: non-empty-string,
 *     transaction_id: string|null,
 *     transaction_name: string|null,
 *     op: string|null,
 *     status: string,
 *     root_status: string,
 *     timestamp: float|null,
 *     updated_timestamp: float,
 *     duration_ms: float|null,
 *     services: list<non-empty-string>,
 *     sources: list<'sentry'|'otel'>,
 *     projects: list<non-empty-string>,
 *     span_count: int<0, max>,
 *     error_count: int<0, max>,
 *     failed_spans: int<0, max>,
 *     exceptions: int<0, max>,
 *     error_logs: int<0, max>,
 *     n_plus_one_count: int<0, max>,
 * }
 * @psalm-type TracePage = array{traces: list<TraceRow>, cursor: int<0, max>, has_more: bool, unchecked: bool}
 */
final class ListTraces implements RenamedTool
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 100;

    /** The arguments `list_traces` took before the MCP contract. */
    private const OLD_ARGUMENTS = [
        'since', 'limit', 'project', 'source', 'errors_only', 'from', 'to', 'service', 'name', 'min_duration_ms',
        'search', 'regex',
    ];

    public function __construct(
        private readonly TelemetryStore $store,
        private readonly TraceInsights $insights,
        private readonly TraceEvents $events,
        private readonly Scan $scan,
    ) {}

    /**
     * @return array<non-empty-string, mixed> The schema of a row.
     */
    public static function rowSchema(): array
    {
        $count = ['type' => 'integer', 'minimum' => 0];
        $names = ['type' => 'array', 'items' => ['type' => 'string']];
        $nullable = ['type' => ['string', 'null']];

        return [
            'type' => 'object',
            'properties' => [
                'trace_id' => ['type' => 'string', 'description' => 'The ID to pass to `trace_get`.'],
                'transaction_id' => $nullable + ['description' => 'The root transaction; null while none has arrived.'],
                'transaction_name' => $nullable + [
                    'description' => 'The name of the root: the root transaction, else the earliest span without a '
                        . 'parent, else the earliest span whose parent has not arrived.',
                ],
                'op' => $nullable + ['description' => 'The operation of the root, as `http.server`.'],
                'status' => [
                    'type' => 'string',
                    'description' => 'Of the whole trace: `error` when `error_count` is above 0, else `root_status`, '
                        . '`ok` when it is empty.',
                ],
                'root_status' => ['type' => 'string', 'description' => 'The status of the root as sent; empty when none.'],
                'timestamp' => [
                    'type' => ['number', 'null'],
                    'description' => 'When the root started: Unix seconds, the microseconds as the fraction.',
                ],
                'updated_timestamp' => [
                    'type' => 'number',
                    'description' => 'The time of the latest change of the trace: a span, a transaction, or a change '
                        . 'of its counts. Passed back as `from` or `to`, it takes this trace in.',
                ],
                'duration_ms' => [
                    'type' => ['number', 'null'],
                    'minimum' => 0,
                    'description' => 'From the earliest start to the latest end of any span, work after the root '
                        . 'ends included.',
                ],
                'services' => $names + ['description' => 'In the order they started.'],
                'sources' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => TraceFilter::SOURCES],
                    'description' => '`sentry`, `otel`: Sentry first.',
                ],
                'projects' => $names,
                'span_count' => $count + ['description' => 'The spans and transactions.'],
                'error_count' => $count + ['description' => '`failed_spans` + `exceptions` + `error_logs`.'],
                'failed_spans' => $count + ['description' => 'The spans and transactions of a failure status.'],
                'exceptions' => $count + ['description' => 'The Sentry errors of the trace.'],
                'error_logs' => $count + [
                    'description' => 'The log lines of the trace of the level `error` or `fatal`, of every source.',
                ],
                'n_plus_one_count' => $count + [
                    'description' => 'The groups of repeated queries `trace_get` lists in `n_plus_one`.',
                ],
            ],
            'required' => [
                'trace_id', 'transaction_id', 'transaction_name', 'op', 'status', 'root_status', 'timestamp',
                'updated_timestamp', 'duration_ms', 'services', 'sources', 'projects', 'span_count', 'error_count',
                'failed_spans', 'exceptions', 'error_logs', 'n_plus_one_count',
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param int $deadline Nanoseconds of a monotonic clock.
     * @param int $now Nanoseconds of the same clock.
     *
     * @return float Seconds till the deadline; 0 past it.
     */
    public static function timeLeft(int $deadline, int $now): float
    {
        return \floatval(\max(0, $deadline - $now)) / 1e9;
    }

    #[\Override]
    public function name(): string
    {
        return 'traces_list';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute(
            'list_traces',
            result: $this->oldResult(...),
            takes: self::OLD_ARGUMENTS,
            extra: ['errors_only' => [
                'type' => 'boolean',
                'default' => false,
                'description' => 'Only the traces with a failed span or transaction.',
            ]],
        );
    }

    #[\Override]
    public function title(): string
    {
        return 'List traces';
    }

    #[\Override]
    public function description(): string
    {
        return 'Lists the traces Trap has received, one row per trace: Sentry transactions and spans, and '
            . 'OpenTelemetry spans over OTLP. A row has the `trace_id` for `trace_get`, the root transaction '
            . '(`transaction_id`, `transaction_name`, `op`, `root_status`, its start as `timestamp`), the `status` '
            . 'of the whole trace (`error` when `error_count` is above 0), `duration_ms` of the whole trace, '
            . '`services`, `sources`, `projects`, `span_count`, the errors (`failed_spans`, `exceptions`: Sentry '
            . 'errors of the trace, `error_logs`: its log lines of the level `error` or `fatal`) and '
            . '`n_plus_one_count`, the groups of repeated queries. Times are Unix seconds, the microseconds as the '
            . 'fraction. A trace comes in parts, so it changes as its spans arrive and as its counts change, as '
            . 'when a Sentry error of it comes after its spans; a changed trace is listed again, and '
            . '`updated_timestamp` is the time of its latest change. Returns the traces changed after the `since` '
            . 'cursor, oldest change first, and a new opaque `cursor`: to see only the traces of the code you run '
            . 'next, call it with `limit: 0` for the cursor of now, run the code, then call it with `since` set to '
            . 'that cursor, or wait for them with `traces_wait`. When `has_more` is true, call again with the '
            . 'returned cursor to get the rest. Narrow the list by `trace_id`, `project`, `source`, `has_errors`, '
            . '`n_plus_one`, `service`, `name`, `min_duration_ms`, the spans it holds (`spans`), `min_spans`, '
            . 'whether its root has arrived (`has_root`), the time of the last change (`from`, `to`, such as `5m` '
            . 'for the last five minutes) and words of its spans (`search`). Read a trace with `trace_get`. '
            . \sprintf(
                'A call stops checking traces after %s seconds, as a long search may take longer: then `has_more` '
                . 'is true, and the returned cursor goes on from the first unchecked trace.',
                \round($this->scan->budget, 3),
            );
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => [
                    'type' => 'string',
                    'description' => 'The opaque `cursor` of a previous call: only the traces changed after it. '
                        . 'All the traces when omitted or empty, and for a cursor of an earlier run of Trap; a cursor '
                        . 'of another stream, as of `events_list`, fails the call.',
                ],
                ...TraceFilterArguments::schema(),
                'order' => [
                    'type' => 'string',
                    'enum' => ['oldest', 'newest'],
                    'default' => 'oldest',
                    'description' => '`oldest`: the oldest change first, to page with `cursor`. `newest`: the '
                        . 'latest `limit` traces, newest first; `has_more` tells that older ones were left out, '
                        . 'and `cursor` still gives only the traces changed after this call.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'The most traces to return. `0` returns no traces, only the `cursor` of the '
                        . 'latest change, to read or wait for the traces after it; it takes no other argument.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        return [
            'type' => 'object',
            'properties' => [
                'traces' => [
                    'type' => 'array',
                    'description' => 'Oldest change first; newest first with `order: newest`.',
                    'items' => self::rowSchema(),
                ],
                'cursor' => ['type' => 'string', 'description' => 'The `since` of the next call.'],
                'has_more' => [
                    'type' => 'boolean',
                    'description' => 'Matching traces were left out: past `limit`, or unchecked as the time ran out.',
                ],
            ],
            'required' => ['traces', 'cursor', 'has_more'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * @return array{traces: list<TraceRow>, cursor: non-empty-string, has_more: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        // Only the old route `list_traces` takes `errors_only`, and its schema declares the default `false`, which
        // the schema of this tool can't drop: left in, it would fail `limit: 0`
        ($arguments['errors_only'] ?? null) === false and $arguments = \array_diff_key($arguments, ['errors_only' => true]);
        $limit = Arguments::integer($arguments, 'limit', 0, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;
        if ($limit === 0) {
            $other = \array_diff(\array_map(\strval(...), \array_keys($arguments)), ['limit']);
            $other === [] or throw new \InvalidArgumentException(\sprintf(
                '`limit: 0` returns only the cursor of the latest change and takes no other argument; got `%s`.',
                \implode('`, `', $other),
            ));

            return ['traces' => [], 'cursor' => $this->cursor($this->store->cursor()), 'has_more' => false];
        }

        $since = Cursor::since($arguments, Cursor::TRACES, $this->store->id, $this->store->cursor());
        $filter = TraceFilterArguments::fromArguments($arguments, \microtime(true));
        $newest = Arguments::choice($arguments, 'order', ['oldest', 'newest']) === 'newest';
        $page = $this->collect($since, $filter, $limit, $newest);

        return ['traces' => $page['traces'], 'cursor' => $this->cursor($page['cursor']), 'has_more' => $page['has_more']];
    }

    /**
     * The matching traces changed after a cursor, as {@see self::call()} lists them.
     *
     * @param int<0, max>|null $since The cursor to read after; null from the first trace.
     * @param int<1, max> $limit
     * @param float|null $budget Seconds to check traces for, when fewer than the {@see Scan} budget.
     * @param (\Closure(): bool)|null $stop Whether to stop checking traces before the time runs out.
     * @param (\Closure(Trace): bool)|null $takes Which traces after `$since` are read, as `since` of the HTTP API.
     *
     * @return TracePage `unchecked`: the time ran out, or `$stop` said so, before all the traces were checked.
     */
    public function collect(
        ?int $since,
        TraceFilter $filter,
        int $limit,
        bool $newest = false,
        ?float $budget = null,
        ?\Closure $stop = null,
        ?\Closure $takes = null,
    ): array {
        $cursor = $start = $this->store->cursor();
        $traces = $this->store->traces();
        $newest and $traces = \array_reverse($traces);
        $budget = \max(0.0, \min($this->scan->budget, $budget ?? $this->scan->budget));
        $deadline = \hrtime(true) + (int) ($budget * 1e9);
        $slice = new TimeSlice(Scan::SLICE, checkEvery: 1);
        $rows = [];
        $hasMore = false;
        $last = 0;
        $unchecked = null;
        $first = true;
        foreach ($traces as $trace) {
            if ($since !== null && $trace->seq <= $since) {
                if ($newest) {
                    break;
                }
                continue;
            }

            // Changed while the walk was suspended: the trace comes with the next cursor
            if ($trace->seq > $start || $takes !== null && !$takes($trace)) {
                continue;
            }

            if (!$first && (\hrtime(true) >= $deadline || ($stop !== null && $stop()))) {
                $unchecked = $trace;
                break;
            }

            $first = false;
            $row = $this->row($trace, $filter);
            $slice->tick();
            if ($row === null) {
                continue;
            }

            if (\count($rows) === $limit) {
                $hasMore = true;
                // The rest comes with the next call, which takes the last listed trace as its cursor;
                // the older traces left out by `newest` never come, so the cursor stays at the latest change
                $newest or $cursor = $last;
                break;
            }

            $last = $trace->seq;
            $rows[] = $row;
        }

        if ($unchecked !== null) {
            $hasMore = true;
            // The traces before the unchecked one are all checked
            $newest or $cursor = \max(0, $unchecked->seq - 1);
        }

        return ['traces' => $rows, 'cursor' => $cursor, 'has_more' => $hasMore, 'unchecked' => $unchecked !== null];
    }

    /**
     * Waits for `$count` matching traces changed after `$since`, checking again each time the store changes; outside
     * a fiber it checks them once. The first check gets the whole scan budget, so that a short timeout still gets
     * the backlog of an older cursor checked; a later one gets the time left. A check that ran out of time is followed
     * by another one at once.
     *
     * @param int<0, max>|null $since See {@see self::collect()}.
     * @param int<1, max> $count
     * @param float $timeout Seconds.
     * @param \Closure(): bool $gone Whether the client is gone: the wait ends.
     * @param (\Closure(Trace): bool)|null $takes See {@see self::collect()}.
     * @param (\Closure(): int)|null $clock Nanoseconds of a monotonic clock; `hrtime()` by default.
     *
     * @return TracePage The page of the last check; on the timeout less the traces gone from the store since then, as
     *         a clear of the web UI, which moves no cursor and so wakes no wait.
     */
    public function wait(
        ?int $since,
        TraceFilter $filter,
        int $count,
        float $timeout,
        \Closure $gone,
        ?\Closure $takes = null,
        ?\Closure $clock = null,
    ): array {
        $clock ??= static fn(): int => \hrtime(true);
        $deadline = $clock() + \intval($timeout * 1e9);
        $over = static fn(): bool => $clock() >= $deadline || $gone();
        $page = null;
        while (true) {
            $seen = $this->store->cursor();
            $page = $this->collect(
                $since,
                $filter,
                $count,
                budget: $page === null ? null : self::timeLeft($deadline, $clock()),
                stop: $gone,
                takes: $takes,
            );
            if (\count($page['traces']) >= $count || \Fiber::getCurrent() === null || $over()) {
                return $page;
            }

            // A change during a check moves the cursor past `$seen` and gets a check too
            do {
                \Fiber::suspend();
            } while (!$page['unchecked'] && $this->store->cursor() === $seen && !$over());

            if ($over()) {
                $page['traces'] = \array_values(\array_filter(
                    $page['traces'],
                    fn(array $trace): bool => $this->store->trace($trace['trace_id']) !== null,
                ));

                return $page;
            }
        }
    }

    /**
     * @param int<0, max> $seq
     *
     * @return non-empty-string
     */
    public function cursor(int $seq): string
    {
        return Cursor::encode(Cursor::TRACES, $this->store->id, $seq);
    }

    /**
     * The rows of a result as `list_traces` gave them before the MCP contract.
     *
     * @param array<array-key, mixed> $result Of `traces_list`.
     *
     * @return array<array-key, mixed>
     */
    public function oldResult(array $result): array
    {
        /** @var list<TraceRow> $rows */
        $rows = $result['traces'] ?? [];
        $result['traces'] = \array_map(function (array $row): array {
            $trace = $this->store->trace($row['trace_id']);
            // The row sums up the part of the projects of its parts, as the projects asked for
            $summary = $trace === null ? null : TraceSummary::of($trace, $row['projects']);

            return [
                'id' => $row['trace_id'],
                'name' => $row['transaction_name'],
                'service' => $summary?->service(),
                'services' => $row['services'],
                'sources' => $row['sources'],
                'projects' => $row['projects'],
                'spans' => $row['span_count'],
                'duration_ms' => $row['duration_ms'] ?? 0.0,
                'error' => $row['failed_spans'] > 0,
                'findings' => $trace === null ? 0 : \count($this->insights->of($trace, $row['projects'])),
                'updated' => Time::format($row['updated_timestamp']),
            ];
        }, $rows);

        return $result;
    }

    /**
     * @param int<0, max> $nPlusOne
     *
     * @return TraceRow
     */
    private static function describe(TraceSummary $trace, TraceCounts $counts, int $nPlusOne): array
    {
        $root = $trace->root;

        return [
            'trace_id' => $trace->trace->id,
            'transaction_id' => $trace->rootTransaction()?->id,
            'transaction_name' => $trace->name(),
            'op' => $root?->op,
            'status' => $trace->status($counts),
            'root_status' => $root?->status ?? '',
            'timestamp' => Time::output($root?->start),
            'updated_timestamp' => $trace->trace->updatedAt,
            'duration_ms' => $trace->durationMs(),
            'services' => $trace->services,
            'sources' => $trace->sources,
            'projects' => $trace->projects,
            'span_count' => $trace->spanCount(),
            'error_count' => $trace->errorCount($counts),
            'failed_spans' => $trace->failedSpans,
            'exceptions' => $counts->exceptions,
            'error_logs' => $counts->errorLogs,
            'n_plus_one_count' => $nPlusOne,
        ];
    }

    /**
     * @return TraceRow|null Null for a trace the filter leaves out.
     */
    private function row(Trace $trace, TraceFilter $filter): ?array
    {
        if (!$filter->takesId($trace->id)) {
            return null;
        }

        $summary = TraceSummary::of($trace, $filter->projects);
        if ($summary === null) {
            return null;
        }

        $nPlusOne = null;
        $findings = function () use ($trace, $filter, &$nPlusOne): int {
            return $nPlusOne ??= \count(\array_filter(
                $this->insights->of($trace, $filter->projects),
                static fn(Finding $finding): bool => $finding->rule === RepeatedQuery::NAME,
            ));
        };
        $traceCounts = $this->events->counts($trace->id, $filter->projects);
        if (!$filter->matches($summary, $traceCounts, $findings)) {
            return null;
        }

        return self::describe($summary, $traceCounts, $findings());
    }
}
