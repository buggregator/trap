<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Server\Telemetry\Trace;

/**
 * The counts of a trace, the same in its list row and on its page:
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
     * @param int<0, max> $exceptions Exceptions with the trace ID, of the same project.
     * @param int<0, max> $errorLogs Error and fatal log lines with the trace ID, of the same project.
     */
    public static function of(Trace $trace, ?string $project, int $exceptions, int $errorLogs): self
    {
        $spans = $failed = 0;
        $spanIds = [];
        foreach ($trace->spans($project) as $span) {
            ++$spans;
            $span->isError() and ++$failed;
            $spanIds[$span->spanId] = true;
        }

        // A transaction whose span is also a stored span is counted once, as the span.
        foreach ($trace->transactions($project) as $transaction) {
            if ($transaction->spanId !== null && isset($spanIds[$transaction->spanId])) {
                continue;
            }

            ++$spans;
            $transaction->isError() and ++$failed;
        }

        return new self($spans, $failed, $exceptions, $errorLogs);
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
