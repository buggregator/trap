<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;

/**
 * A stored trace at a glance, or the part of it sent to some projects: a distributed trace may cross several.
 *
 * Its nodes are those of the trace page of the web UI: every span, and every transaction whose span is not stored
 * as a span too, so that a transaction and the span of its ID count once, as the span.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Mcp
 */
final class TraceSummary
{
    /**
     * @param list<Transaction> $transactions In the order of arrival.
     * @param list<Span> $spans Every span, in the order of arrival.
     * @param list<Span|Transaction> $nodes The spans, then the transactions whose span is not one of them.
     * @param Transaction|Span|null $root See `The root of a trace` of `traces_list`; null when every span has a
     *        stored parent, as in a parent cycle.
     * @param list<non-empty-string> $services In the order they started.
     * @param list<'sentry'|'otel'> $sources Sentry first.
     * @param list<non-empty-string> $projects
     * @param float|null $start Unix seconds of the earliest start; null when no part has a start.
     * @param float|null $end Unix seconds of the latest end.
     * @param int<0, max> $failedSpans
     */
    private function __construct(
        public readonly Trace $trace,
        public readonly array $transactions,
        public readonly array $spans,
        public readonly array $nodes,
        public readonly Transaction|Span|null $root,
        public readonly array $services,
        public readonly array $sources,
        public readonly array $projects,
        public readonly ?float $start,
        public readonly ?float $end,
        public readonly int $failedSpans,
    ) {}

    /**
     * @param list<non-empty-string> $projects The parts of these projects; all of them when empty.
     * @return self|null Null when the trace has no part in the projects.
     */
    public static function of(Trace $trace, array $projects = []): ?self
    {
        $in = static fn(Span|Transaction $part): bool => $projects === [] || \in_array($part->project, $projects, true);
        $transactions = \array_values(\array_filter($trace->transactions, $in));
        $spans = \array_values(\array_filter($trace->spans, $in));
        if ($transactions === [] && $spans === []) {
            return null;
        }

        $spanIds = [];
        foreach ($spans as $span) {
            $spanIds[$span->spanId] = true;
        }

        $nodes = $spans;
        foreach ($transactions as $transaction) {
            $transaction->spanId !== null && isset($spanIds[$transaction->spanId]) or $nodes[] = $transaction;
        }

        $services = $sources = $projectList = [];
        $start = $end = null;
        $failed = 0;
        foreach ([...$transactions, ...$spans] as $part) {
            if ($part->service !== null && $part->service !== '') {
                $services[$part->service] = \min($services[$part->service] ?? \INF, $part->start ?? \INF);
            }
            $sources[$part->source->value] = true;
            $projectList[$part->project] = true;
            $part->start === null or $start = \min($start ?? \INF, $part->start);
            $part->end === null or $end = \max($end ?? -\INF, $part->end);
        }

        foreach ($nodes as $node) {
            $node->isError() and ++$failed;
        }

        \uksort(
            $services,
            static fn(string|int $a, string|int $b): int => [$services[$a], (string) $a] <=> [$services[$b], (string) $b],
        );
        /** @var list<non-empty-string> $services */
        $services = \array_map('strval', \array_keys($services));
        $sources = \array_values(\array_filter(
            [Source::Sentry->value, Source::Otel->value],
            static fn(string $source): bool => isset($sources[$source]),
        ));
        /** @var list<non-empty-string> $projectList */
        $projectList = \array_map('strval', \array_keys($projectList));

        return new self(
            trace: $trace,
            transactions: $transactions,
            spans: $spans,
            nodes: $nodes,
            root: self::findRootTransaction($transactions) ?? self::rootSpan($spans),
            services: $services,
            sources: $sources,
            projects: $projectList,
            start: $start,
            end: $end,
            failedSpans: $failed,
        );
    }

    /**
     * @return float|null From `$start` to `$end`, to a microsecond, 0 for an end before the start; null when either
     *         is unknown.
     */
    public static function milliseconds(?float $start, ?float $end): ?float
    {
        return match (true) {
            $start === null, $end === null => null,
            $end <= $start => 0.0,
            default => \round(($end - $start) * 1000.0, 3),
        };
    }

    /**
     * @return int<0, max> The spans and the transactions, each node once.
     */
    public function spanCount(): int
    {
        return \count($this->nodes);
    }

    /**
     * @return int<0, max> The failed spans and transactions, the exceptions and the error log lines.
     */
    public function errorCount(TraceCounts $counts): int
    {
        return $this->failedSpans + $counts->exceptions + $counts->errorLogs;
    }

    /**
     * Of the whole trace: `error` when it has an error, else the status of the root, `ok` when it sent none.
     */
    public function status(TraceCounts $counts): string
    {
        $rootStatus = $this->root?->status ?? '';

        return match (true) {
            $this->errorCount($counts) > 0 => 'error',
            $rootStatus === '' => 'ok',
            default => $rootStatus,
        };
    }

    public function rootTransaction(): ?Transaction
    {
        return $this->root instanceof Transaction ? $this->root : null;
    }

    /**
     * The name of the root: of a transaction, or the description of a span, as an OpenTelemetry span's name.
     */
    public function name(): ?string
    {
        return match (true) {
            $this->root instanceof Transaction => $this->root->name,
            $this->root instanceof Span => $this->root->description,
            default => null,
        };
    }

    /**
     * The service of the root; of another part when the root has none.
     */
    public function service(): ?string
    {
        $service = $this->root?->service;

        return $service === null || $service === '' ? $this->services[0] ?? null : $service;
    }

    /**
     * From the earliest start to the latest end, to a microsecond; null when either is unknown.
     */
    public function durationMs(): ?float
    {
        return self::milliseconds($this->start, $this->end);
    }

    /**
     * A transaction without a parent before one with a parent, then the earlier start, a known one before an
     * unknown one, then the lower ID.
     *
     * @param list<Transaction> $transactions
     */
    private static function findRootTransaction(array $transactions): ?Transaction
    {
        $root = null;
        foreach ($transactions as $transaction) {
            $rank = [$transaction->parentSpanId !== null, $transaction->start ?? \INF, $transaction->id];
            if ($root === null || $rank < $root[0]) {
                $root = [$rank, $transaction];
            }
        }

        return $root[1] ?? null;
    }

    /**
     * @param list<Span> $spans
     */
    private static function rootSpan(array $spans): ?Span
    {
        $ids = [];
        foreach ($spans as $span) {
            $ids[$span->spanId] = true;
        }

        $root = null;
        foreach ($spans as $span) {
            $parentId = $span->parentSpanId;
            if ($parentId !== null && ($parentId === $span->spanId || isset($ids[$parentId]))) {
                continue;
            }

            // A span without a parent wins over one whose parent has not arrived, then the earliest one.
            $rank = [$parentId === null ? 0 : 1, $span->start ?? \INF];
            if ($root === null || $rank < $root[0]) {
                $root = [$rank, $span];
            }
        }

        return $root[1] ?? null;
    }
}
