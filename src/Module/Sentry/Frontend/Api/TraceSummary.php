<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\View\TraceCounts;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary as Summary;

/**
 * The counts of a trace in the JSON of the web UI, the same in its list row and on its page, of the
 * {@see Summary} of the trace and of its {@see TraceCounts}:
 *
 * - `span_count`: every node of the trace across its services: the spans, and every transaction whose span is not
 *   stored as a span too, the root included;
 * - `error_count`: failed spans and transactions, exceptions with the trace ID, and error and fatal log lines of
 *   every source with it;
 * - `status`: `error` when the trace has an error, else the status of the root transaction, `ok` when it has none.
 *
 * @internal
 */
final class TraceSummary
{
    /**
     * @param int<0, max> $spanCount
     * @param int<0, max> $failedSpans
     * @param int<0, max> $exceptions
     * @param int<0, max> $errorLogs
     */
    private function __construct(
        public readonly int $spanCount,
        public readonly int $failedSpans,
        public readonly int $exceptions,
        public readonly int $errorLogs,
    ) {}

    /**
     * @param non-empty-string|null $project Only the part of the trace sent to this project.
     * @param TraceCounts $counts Of the same trace and project, as {@see TraceEvents} keeps them.
     */
    public static function of(Trace $trace, ?string $project, TraceCounts $counts): self
    {
        // None without a part in the project
        $summary = Summary::of($trace, $project === null ? [] : [$project]);
        [$spans, $failed] = $summary === null ? [0, 0] : [$summary->spanCount(), $summary->failedSpans];

        return new self($spans, $failed, $counts->exceptions, $counts->errorLogs);
    }

    /**
     * @return int<0, max>
     */
    public function errorCount(): int
    {
        return $this->failedSpans + $this->exceptions + $this->errorLogs;
    }

    public function status(string $rootStatus): string
    {
        return match (true) {
            $this->errorCount() > 0 => 'error',
            $rootStatus === '' => 'ok',
            default => $rootStatus,
        };
    }

    /**
     * @return array{span_count: int, error_count: int, failed_spans: int, exceptions: int, error_logs: int, status: string}
     */
    public function json(string $rootStatus): array
    {
        return [
            'span_count' => $this->spanCount,
            'error_count' => $this->errorCount(),
            'failed_spans' => $this->failedSpans,
            'exceptions' => $this->exceptions,
            'error_logs' => $this->errorLogs,
            'status' => $this->status($rootStatus),
        ];
    }
}
