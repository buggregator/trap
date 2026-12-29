<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing;

use Buggregator\Trap\Module\Mcp\Tool\MaxLength;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Tracing\Config\Traces;
use Buggregator\Trap\Module\Tracing\Console\SpanBuffer;
use Buggregator\Trap\Module\Tracing\Console\TraceTree;
use Buggregator\Trap\Module\Tracing\Mcp\TraceSpans;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\View\TraceError;
use Buggregator\Trap\Server\Telemetry\Insight\Finding;
use Buggregator\Trap\Server\Telemetry\Insight\RepeatedQuery;
use Buggregator\Trap\Server\Telemetry\Insight\TraceInsights;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\SpanObject;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One stored trace as the MCP tool `trace_get` gives it, and the HTTP API by its routes of the tool:
 *
 * - {@see self::text()}: a header line, the findings of {@see TraceInsights} when there are any, then the tree of all
 *   its spans as the console prints OTLP spans, see {@see TraceSpans}.
 * - {@see self::spans()}: the trace page of the web UI as an object: the root transaction, the counts, the spans as a
 *   flat list, the repeated queries, the related errors and the number of the log lines.
 *
 * @internal
 *
 * @psalm-import-type SpanJson from SpanObject
 */
final class TraceRead
{
    public const DEFAULT_MAX_SPANS = 300;
    public const MAX_SPANS = 2_000;

    public function __construct(
        private readonly TelemetryStore $store,
        private readonly TraceInsights $insights,
        private readonly TraceEvents $events,
        private readonly EventStore $eventStore,
    ) {}

    /**
     * @param list<non-empty-string> $projects None for the whole trace.
     *
     * @return TraceSummary|null Null when the trace is not stored, or has no part in the projects.
     */
    public function summary(string $traceId, array $projects): ?TraceSummary
    {
        $trace = $this->store->trace($traceId);

        return $trace === null ? null : TraceSummary::of($trace, $projects);
    }

    /**
     * @param list<non-empty-string> $projects
     * @param int<0, max> $maxLength
     */
    public function text(TraceSummary $summary, array $projects, int $maxLength): string
    {
        $counts = $this->events->counts($summary->trace->id, $projects);
        $spans = TraceSpans::of($summary);
        $config = new Traces();
        // Of no span, the default
        $config->maxSpans = \count($spans);
        $buffer = new SpanBuffer($config);
        $buffer->add(...$spans);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        (new TraceTree($buffer))->renderStored($output, $summary->trace->id);

        $text = \sprintf(
            "trace %s, %d %s%s%s%s, status %s, updated at %s\n%s%s",
            $summary->trace->id,
            $summary->spanCount(),
            $summary->spanCount() === 1 ? 'span' : 'spans',
            self::names('service', $summary->services),
            self::names('source', $summary->sources),
            self::names('project', $summary->projects),
            $summary->status($counts),
            Time::format($summary->trace->updatedAt),
            self::findings($summary->trace, $this->insights->of($summary->trace, $projects)),
            self::clean($output->fetch()),
        );

        return MaxLength::cut($text, $maxLength);
    }

    /**
     * @param list<non-empty-string> $projects
     * @param int<1, max> $maxSpans
     *
     * @return array<non-empty-string, mixed>
     */
    public function spans(TraceSummary $summary, array $projects, int $maxSpans): array
    {
        $counts = $this->events->counts($summary->trace->id, $projects);
        $root = $summary->rootTransaction();
        // `??` reads a property of null as null
        $base = $root->start ?? $summary->start;
        $nodes = \array_filter(
            $summary->nodes,
            static fn(Span|Transaction $node): bool => $node !== $root,
        );
        // Stable: the spans of an unknown start keep the order of arrival, last
        \usort(
            $nodes,
            static fn(Span|Transaction $a, Span|Transaction $b): int => [$a->start === null, $a->start]
                <=> [$b->start === null, $b->start],
        );
        $count = \count($nodes);

        $result = [
            'trace_id' => $summary->trace->id,
            'duration_ms' => $summary->durationMs(),
            'transaction' => $root === null ? null : [
                'id' => $root->id,
                'transaction_name' => $root->name,
                'op' => $root->op === '' ? null : $root->op,
                'status' => $root->status,
                'is_error' => $root->isError(),
                'timestamp' => Time::output($root->start),
                'end_timestamp' => Time::output($root->end),
                'duration_ms' => TraceSummary::milliseconds($root->start, $root->end),
                'sources' => $summary->sources,
                'span_id' => SpanObject::spanId($root),
                'parent_span_id' => $root->parentSpanId,
                'source' => $root->source->value,
                'service_name' => $root->service === '' ? null : $root->service,
                'profile_uuid' => $this->profileOf($root->id),
                'attributes' => SpanObject::attributes($root),
            ],
            'summary' => [
                'status' => $summary->status($counts),
                'span_count' => $summary->spanCount(),
                'error_count' => $summary->errorCount($counts),
                'failed_spans' => $summary->failedSpans,
                'exceptions' => $counts->exceptions,
                'error_logs' => $counts->errorLogs,
            ],
            'spans' => \array_map(
                static fn(Span|Transaction $node): array => SpanObject::of($node, $base),
                \array_slice($nodes, 0, $maxSpans),
            ),
        ];
        $count > $maxSpans and $result['spans_omitted'] = ['reason' => 'too_many', 'count' => $count, 'limit' => $maxSpans];

        $repeated = [];
        foreach ($this->insights->of($summary->trace, $projects) as $finding) {
            $finding->rule === RepeatedQuery::NAME and $repeated[] = [
                'transaction_id' => $finding->transactionId,
                'query' => $finding->summary,
                'count' => $finding->count,
                'total_ms' => $finding->totalMs,
                'origin' => $finding->origin,
                'span_ids' => $finding->spanIds,
            ];
        }

        return $result + [
            'n_plus_one' => $repeated,
            'related_errors' => \array_map(static fn(TraceError $error): array => [
                'uuid' => $error->uuid,
                'span_id' => $error->spanId,
                'exception_type' => $error->type,
                'exception_value' => $error->value,
                'frame' => $error->frame,
                'timestamp' => Time::output($error->timestamp),
            ], $this->events->errors($summary->trace->id, $projects)),
            'related_log_count' => $counts->logs,
        ];
    }

    /**
     * Above the tree, so a cut text keeps them: a line per finding, and the repeated query under it.
     *
     * @param list<Finding> $findings
     */
    private static function findings(Trace $trace, array $findings): string
    {
        if ($findings === []) {
            return '';
        }

        $text = "findings, the heaviest first:\n";
        foreach ($findings as $finding) {
            $name = $finding->transactionId === null ? '' : $trace->transactions[$finding->transactionId]->name ?? '';
            $text .= \sprintf(
                "- %s: %d spans, %.2f ms in total%s%s, first id:%s\n  %s\n",
                $finding->rule,
                $finding->count,
                $finding->totalMs,
                $name === '' ? '' : ", in transaction \"$name\"",
                $finding->origin === null ? '' : ", from {$finding->origin}",
                $finding->spanIds[0],
                $finding->summary,
            );
        }

        return $text;
    }

    /**
     * @param list<string> $names
     */
    private static function names(string $what, array $names): string
    {
        return match (\count($names)) {
            0 => '',
            1 => ", $what $names[0]",
            default => ", {$what}s " . \implode('/', $names),
        };
    }

    /**
     * Drops the blank lines around the tree and the trailing spaces of the header.
     */
    private static function clean(string $text): string
    {
        $lines = \array_map(static fn(string $line): string => \rtrim($line, " \t\r"), \explode("\n", $text));

        return \trim(\implode("\n", $lines), "\n") . "\n";
    }

    /**
     * The profiler event of the profile the Sentry SDK sent with the transaction, while the event is stored: the
     * profiler tags such an event with the transaction ID, as the trace page of the web UI finds it.
     *
     * @return non-empty-string|null The UUID of the latest such event.
     */
    private function profileOf(string $transactionId): ?string
    {
        // From the newest event
        foreach ($this->eventStore as $event) {
            if ($event->type === 'profiler'
                && \in_array($transactionId, $event->facets[Facets::TAG_PREFIX . 'sentry.transaction_id'] ?? [], true)
            ) {
                return $event->uuid;
            }
        }

        return null;
    }
}
