<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Telemetry\View;

use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;
use Buggregator\Trap\Support\Match\Wildcard;
use Buggregator\Trap\Support\TimeRange;

/**
 * Which traces a reader takes: `traces_list` and `traces_wait` of the MCP server, the trace lists of the HTTP API.
 * The cheap conditions are checked first, the spans and the search last.
 *
 * @internal
 */
final class TraceFilter
{
    public const SOURCES = ['sentry', 'otel'];

    /**
     * @param list<non-empty-string> $projects The parts of a trace sent to these projects are listed;
     *        every part when empty.
     * @param list<non-empty-string> $traceIds In lower case; any trace when empty.
     * @param non-empty-string|null $source Only the traces with a part from this source: `sentry` or `otel`.
     * @param bool $hasErrors Only the traces with an error: a failed span or transaction, an exception, an error
     *        log line.
     * @param bool $nPlusOne Only the traces with a group of repeated queries.
     * @param TimeRange $time Of the last change of a trace.
     * @param list<Wildcard> $services Any service when empty.
     * @param float|null $minDuration Milliseconds of the whole trace.
     * @param list<SpanCondition> $spans Each met by a node of the trace.
     * @param int|null $minSpans Of the nodes of the trace.
     * @param bool|null $hasRoot Whether the root transaction has arrived; either when null.
     * @param TextMatch|null $search Of the {@see TraceText} of a trace.
     * @param bool $failedOnly Only the traces with a failed span or transaction: `errors_only` of `list_traces`.
     */
    public function __construct(
        public readonly array $projects = [],
        private readonly array $traceIds = [],
        private readonly ?string $source = null,
        private readonly bool $hasErrors = false,
        private readonly bool $nPlusOne = false,
        private readonly TimeRange $time = new TimeRange(),
        private readonly array $services = [],
        private readonly ?Wildcard $name = null,
        private readonly ?float $minDuration = null,
        private readonly array $spans = [],
        private readonly ?int $minSpans = null,
        private readonly ?bool $hasRoot = null,
        private readonly ?TextMatch $search = null,
        private readonly bool $failedOnly = false,
    ) {}

    /**
     * Whether the trace ID is taken, before a summary of the trace is made.
     *
     * @param string $traceId In lower case, as the telemetry store keeps it.
     */
    public function takesId(string $traceId): bool
    {
        return $this->traceIds === [] || \in_array($traceId, $this->traceIds, true);
    }

    /**
     * @param \Closure(): int $nPlusOne The groups of repeated queries of the trace, asked only when needed.
     *
     * @throws PatternFailed When the regular expression of the search fails on the trace.
     */
    public function matches(TraceSummary $trace, TraceCounts $counts, \Closure $nPlusOne): bool
    {
        return $this->takesId($trace->trace->id)
            && (!$this->hasErrors || $trace->failedSpans + $counts->exceptions + $counts->errorLogs > 0)
            && (!$this->failedOnly || $trace->failedSpans > 0)
            && ($this->source === null || \in_array($this->source, $trace->sources, true))
            && $this->time->contains($trace->trace->updatedAt)
            && ($this->hasRoot === null || ($trace->rootTransaction() !== null) === $this->hasRoot)
            && ($this->minSpans === null || $trace->spanCount() >= $this->minSpans)
            && ($this->services === [] || $this->matchesService($trace->services))
            && ($this->name === null || $this->name->matches($trace->name() ?? ''))
            && ($this->minDuration === null || ($trace->durationMs() ?? -1.0) >= $this->minDuration)
            && (!$this->nPlusOne || $nPlusOne() > 0)
            && $this->matchesSpans($trace)
            && ($this->search === null || $this->search->matches(TraceText::of($trace)));
    }

    /**
     * Each condition is met by a node of the trace, the root transaction included.
     */
    private function matchesSpans(TraceSummary $trace): bool
    {
        $spans = $this->spans === []
            ? []
            : \array_map(static fn($node): array => SpanObject::of($node, null), $trace->nodes);
        foreach ($this->spans as $condition) {
            foreach ($spans as $span) {
                if ($condition->matches($span)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * A trace without services matches as one of an empty name, so `*` takes every trace.
     *
     * @param list<non-empty-string> $services
     */
    private function matchesService(array $services): bool
    {
        foreach ($this->services as $pattern) {
            foreach ($services === [] ? [''] : $services as $service) {
                if ($pattern->matches($service)) {
                    return true;
                }
            }
        }

        return false;
    }
}
