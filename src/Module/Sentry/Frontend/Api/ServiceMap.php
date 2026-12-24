<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;

/**
 * Services and the calls between them over a period, as buggregator/server draws its service map.
 *
 * A call is a span with a peer address. Its target is the other service whose entry transaction, or span,
 * names the call as its parent; else the peer address, always the address for a database, cache or queue.
 * A service is whoever served a request (an entry transaction with a service name) or made a call; any other
 * target is an external node, measured by the calls into it.
 *
 * @internal
 *
 * @psalm-type MapCall = array{source: string, target: string, opType: string, isError: bool, duration: int|null, ms: float|null, start: float|null, traceId: string}
 * @psalm-type MapTrace = array{id: string, start: float|null, duration: int, ms: float, error: bool}
 * @psalm-type MapNode = array{id: string, label: string, kind: 'service'|'external', stats: Stats}
 * @psalm-type MapEdge = array{source: string, target: string, opType: string, stats: Stats, traces: list<MapTrace>}
 */
final class ServiceMap
{
    /** Traces of an edge listed inline; the rest come from the edge endpoint. */
    private const EDGE_TRACES = 20;

    /**
     * @param list<MapCall> $calls
     * @param list<Transaction> $entries
     */
    private function __construct(
        private readonly array $calls,
        private readonly array $entries,
        private readonly ?float $from,
        private readonly ?float $to,
    ) {}

    /**
     * @param non-empty-string|null $project
     * @param string|null $window `15m`, `24h`, a number of minutes, or `all`; the last hour when empty.
     *        Ignored when `from` or `to` is given.
     */
    public static function read(
        TelemetryStore $store,
        ?string $project,
        ?string $window,
        ?string $from,
        ?string $to,
        float $now,
    ): self {
        [$fromTime, $toTime] = self::period($window, $from, $to, $now);

        // A `to` of the web UI takes in its whole second
        return self::of(
            $store,
            $project === null ? [] : [$project],
            $fromTime === null ? null : self::micros($fromTime),
            $toTime === null ? null : self::micros($toTime + 1.0),
            $fromTime,
            $toTime,
        );
    }

    /**
     * Compares in whole microseconds, as {@see \Buggregator\Trap\Module\Mcp\Tool\TimeRange}: a time listed and
     * passed back takes its item in.
     *
     * @param list<string> $projects Any project when empty.
     * @param int|float|null $since Unix microseconds of the first moment taken in; unbounded when null.
     * @param int|float|null $before Unix microseconds of the first moment left out; unbounded when null.
     * @param float|null $from Unix seconds the map is drawn from; the earliest call when null.
     * @param float|null $to Unix seconds the map is drawn up to; now or the latest call when null.
     */
    public static function of(
        TelemetryStore $store,
        array $projects,
        int|float|null $since,
        int|float|null $before,
        ?float $from,
        ?float $to,
    ): self {
        $inPeriod = static fn(?float $time): bool => ($since === null || ($time !== null && self::micros($time) >= $since))
            && ($before === null || ($time !== null && self::micros($time) < $before));
        $inProject = static fn(string $project): bool => $projects === [] || \in_array($project, $projects, true);

        $calls = [];
        $entries = [];
        foreach ($store->traces() as $trace) {
            foreach ($trace->transactions as $transaction) {
                $inProject($transaction->project) && $inPeriod($transaction->start) and $entries[] = $transaction;
            }

            // Built for the first call of the trace, once.
            $index = null;
            foreach ($trace->spans as $span) {
                if ($span->peer->address === null || !$inProject($span->project) || !$inPeriod($span->start)) {
                    continue;
                }

                $index ??= new TraceIndex($trace);
                $calls[] = [
                    'source' => $span->service ?? 'unknown',
                    'target' => $index->callee($span, $span->service ?? '', transactionSpans: true)?->service
                        ?? $span->peer->address,
                    'opType' => $span->peer->type,
                    'isError' => $span->isError(),
                    'duration' => $span->durationMs(),
                    'ms' => self::milliseconds($span->start, $span->end),
                    'start' => $span->start,
                    'traceId' => $trace->id,
                ];
            }
        }

        return new self($calls, $entries, $from, $to);
    }

    /**
     * Nothing given: the last 60 minutes. A plain number of `window` is minutes, up to a week.
     *
     * @return array{float|null, float|null} Unix seconds; null for no bound.
     */
    public static function period(?string $window, ?string $from, ?string $to, float $now): array
    {
        $fromTime = Scope::parseTime($from);
        $toTime = Scope::parseTime($to);
        if ($fromTime !== null || $toTime !== null) {
            return [$fromTime, $toTime];
        }

        $window = \trim((string) $window);
        return match (true) {
            $window === '' => [$now - 3600.0, null],
            $window === 'all' || $window === '0' => [null, null],
            \ctype_digit($window) && (int) $window <= 10080 => [$now - (float) ((int) $window * 60), null],
            default => [$now - (float) (Scope::parseWindow($window) ?? 3600), null],
        };
    }

    /**
     * The map of the web UI: ISO 8601 times, the time buckets of every node and edge.
     */
    public function json(float $now): array
    {
        $map = $this->build($now);
        $buckets = $map['buckets'];
        $minutes = $map['minutes'];

        return [
            'from' => Json::time($map['from']),
            'to' => Json::time($map['to']),
            'bucket_seconds' => $buckets->step,
            'window_minutes' => (int) \round($minutes),
            'nodes' => \array_map(
                static fn(array $node): array => ['id' => $node['id'], 'label' => $node['label'], 'kind' => $node['kind']]
                    + $node['stats']->json($buckets, $minutes),
                $map['nodes'],
            ),
            'edges' => \array_map(
                static fn(array $edge): array => $edge['stats']->json($buckets, $minutes) + [
                    'source' => $edge['source'],
                    'target' => $edge['target'],
                    'op_type' => $edge['opType'],
                    'trace_count' => \count($edge['traces']),
                    'traces' => self::tracesJson(\array_slice($edge['traces'], 0, self::EDGE_TRACES)),
                ],
                $map['edges'],
            ),
        ];
    }

    /**
     * The map of the MCP tool `service_map_get`: times as Unix seconds, no time buckets, a few traces of each edge.
     *
     * @param int<0, max> $traces The most traces of an edge, the failed ones first.
     */
    public function agent(float $now, int $traces): array
    {
        $map = $this->build($now);
        $minutes = $map['minutes'];

        return [
            'from_timestamp' => Time::output($map['from']),
            'to_timestamp' => Time::output($map['to']),
            'nodes' => \array_map(
                static fn(array $node): array => ['id' => $node['id'], 'label' => $node['label'], 'kind' => $node['kind']]
                    + $node['stats']->summary($minutes, precise: true),
                $map['nodes'],
            ),
            'edges' => \array_map(
                static fn(array $edge): array => [
                    'source' => $edge['source'],
                    'target' => $edge['target'],
                    'op_type' => $edge['opType'],
                ] + $edge['stats']->summary($minutes, precise: true) + [
                    'trace_count' => \count($edge['traces']),
                    'traces' => \array_map(static fn(array $trace): array => [
                        'trace_id' => $trace['id'],
                        'timestamp' => Time::output($trace['start']),
                        'duration_ms' => $trace['ms'],
                        'is_error' => $trace['error'],
                    ], \array_slice($edge['traces'], 0, $traces)),
                ],
                $map['edges'],
            ),
        ];
    }

    /**
     * The traces through one edge, errors first, then the newest.
     *
     * @param string|null $opType Any when null or empty: tells two edges of one pair apart.
     * @return list<array{trace_id: string, start_ts: string|null, duration_ms: int, is_error: bool}>
     */
    public function edge(string $source, string $target, ?string $opType): array
    {
        return self::tracesJson(self::edgeTraces(\array_values(\array_filter(
            $this->calls,
            static fn(array $call): bool => $call['source'] === $source && $call['target'] === $target
                && ($opType === null || $opType === '' || $call['opType'] === $opType),
        ))));
    }

    /**
     * Calls of a trace grouped: the earliest start, the longest duration, an error when any call failed. Errors
     * first, then the newest.
     *
     * @param list<MapCall> $calls
     * @return list<MapTrace>
     */
    private static function edgeTraces(array $calls): array
    {
        /** @var array<string, MapTrace> $traces */
        $traces = [];
        foreach ($calls as $call) {
            $trace = $traces[$call['traceId']] ?? ['id' => $call['traceId'], 'start' => $call['start'], 'duration' => 0, 'ms' => 0.0, 'error' => false];
            $call['start'] !== null && ($trace['start'] === null || $call['start'] < $trace['start'])
                and $trace['start'] = $call['start'];
            $trace['duration'] = \max($trace['duration'], $call['duration'] ?? 0);
            $trace['ms'] = \max($trace['ms'], $call['ms'] ?? 0.0);
            $trace['error'] = $trace['error'] || $call['isError'];
            $traces[$call['traceId']] = $trace;
        }

        $traces = \array_values($traces);
        \usort($traces, static fn(array $a, array $b): int => [!$a['error'], -($a['start'] ?? 0.0), $a['id']]
            <=> [!$b['error'], -($b['start'] ?? 0.0), $b['id']]);

        return $traces;
    }

    /**
     * @param list<MapTrace> $traces
     * @return list<array{trace_id: string, start_ts: string|null, duration_ms: int, is_error: bool}>
     */
    private static function tracesJson(array $traces): array
    {
        return \array_map(static fn(array $trace): array => [
            'trace_id' => $trace['id'],
            'start_ts' => Json::time($trace['start']),
            'duration_ms' => $trace['duration'],
            'is_error' => $trace['error'],
        ], $traces);
    }

    /**
     * Whole microseconds as {@see Time::micros()}; a time past the year 9999, as nanoseconds sent for seconds, as a
     * float, which no integer holds.
     */
    private static function micros(float $time): int|float
    {
        return \abs($time) <= (float) Time::MAX_TIMESTAMP ? Time::micros($time) : $time * 1e6;
    }

    /**
     * @return float|null To a microsecond, 0 for an end before the start; null when either is unknown.
     */
    private static function milliseconds(?float $start, ?float $end): ?float
    {
        return match (true) {
            $start === null, $end === null => null,
            $end <= $start => 0.0,
            // At most a year, as {@see Span::durationBetween()}: an absurd end would make INF, which JSON lacks
            default => \min(\round(($end - $start) * 1000.0, 3), (float) Span::MAX_DURATION_MS),
        };
    }

    /**
     * A transaction failed when its status is set and not `ok`.
     */
    private static function failed(string $status): bool
    {
        return $status !== '' && $status !== 'ok' && $status !== 'unset';
    }

    private static function label(string $address, string $type): string
    {
        return match ($type) {
            'db' => "DB: $address",
            'cache' => "Cache: $address",
            'queue' => "Queue: $address",
            default => $address,
        };
    }

    /**
     * @return array{from: float, to: float, minutes: float, buckets: Buckets, nodes: list<MapNode>, edges: list<MapEdge>}
     */
    private function build(float $now): array
    {
        [$from, $to] = $this->bounds($now);
        $buckets = new Buckets($from, $to);

        /** @var array<string, Stats> $services */
        $services = [];
        foreach ($this->entries as $entry) {
            if ($entry->service !== null && $entry->service !== '') {
                ($services[$entry->service] ??= new Stats())->add(
                    $buckets,
                    $entry->start,
                    $entry->durationMs(),
                    self::failed($entry->status),
                    self::milliseconds($entry->start, $entry->end),
                );
            }
        }

        /** @var array<string, array{source: string, target: string, opType: string, stats: Stats, calls: list<MapCall>}> $edges */
        $edges = [];
        foreach ($this->calls as $call) {
            $services[$call['source']] ??= new Stats();
            $key = "{$call['source']}\0{$call['target']}\0{$call['opType']}";
            $edges[$key] ??= ['source' => $call['source'], 'target' => $call['target'], 'opType' => $call['opType'], 'stats' => new Stats(), 'calls' => []];
            $edges[$key]['stats']->add($buckets, $call['start'], $call['duration'], $call['isError'], $call['ms']);
            $edges[$key]['calls'][] = $call;
        }

        $edges = \array_values($edges);
        \usort($edges, static fn(array $a, array $b): int => [$b['stats']->count, $a['source'], $a['target']]
            <=> [$a['stats']->count, $b['source'], $b['target']]);

        /** @var array<string, Stats> $externals */
        $externals = [];
        /** @var array<string, string> $externalTypes */
        $externalTypes = [];
        $mapEdges = [];
        foreach ($edges as $edge) {
            $target = $edge['target'];
            if (!isset($services[$target])) {
                if (!isset($externals[$target])) {
                    $externals[$target] = new Stats();
                    $externalTypes[$target] = $edge['opType'];
                }
                foreach ($edge['calls'] as $call) {
                    $externals[$target]->add($buckets, $call['start'], $call['duration'], $call['isError'], $call['ms']);
                }
            }

            $mapEdges[] = [
                'source' => $edge['source'],
                'target' => $target,
                'opType' => $edge['opType'],
                'stats' => $edge['stats'],
                'traces' => self::edgeTraces($edge['calls']),
            ];
        }

        $nodes = [];
        \ksort($services, \SORT_STRING);
        foreach ($services as $name => $stats) {
            $name = (string) $name;
            $nodes[] = ['id' => $name, 'label' => $name, 'kind' => 'service', 'stats' => $stats];
        }
        \ksort($externals, \SORT_STRING);
        foreach ($externals as $name => $stats) {
            $name = (string) $name;
            $nodes[] = ['id' => $name, 'label' => self::label($name, $externalTypes[$name]), 'kind' => 'external', 'stats' => $stats];
        }

        return [
            'from' => $from,
            'to' => $to,
            'minutes' => ($to - $from) / 60.0,
            'buckets' => $buckets,
            'nodes' => $nodes,
            'edges' => $mapEdges,
        ];
    }

    /**
     * Unbounded sides become the data seen and now; an empty or reversed period is the last hour or a minute.
     *
     * @return array{float, float}
     */
    private function bounds(float $now): array
    {
        $seen = [];
        foreach ($this->calls as $call) {
            $call['start'] === null or $seen[] = $call['start'];
        }
        foreach ($this->entries as $entry) {
            $entry->start === null or $seen[] = $entry->start;
        }

        // `max()` of one value that is not an array throws
        $to = $this->to ?? ($seen === [] ? $now : \max($now, ...$seen));
        $from = $this->from;
        if ($from === null) {
            $from = $seen === [] ? $to : \min($to, ...$seen);
            $from < $to or $from = $to - 3600.0;
        }
        $from < $to or $to = $from + 60.0;

        return [$from, $to];
    }
}
