<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Telemetry;

use Buggregator\Trap\Server\Config\Telemetry as Config;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Processable;
use Buggregator\Trap\Server\Telemetry\Cron\Crons;

/**
 * Traces, logs and metrics of Sentry SDKs and OTLP exporters, Sentry user feedback and cron monitors: the data of
 * the Sentry pages of the web UI and of the trace, feedback and cron tools of the MCP server. Unlike events, they
 * make no feed cards.
 *
 * A container singleton, filled by the event mappers of the Sentry and Tracing modules, so only while
 * an event consumer runs: the web UI or the MCP server, its only readers.
 *
 * Every change of a trace gets the next sequence number: a span or a transaction arriving, or a change of its
 * error counts, see {@see countsChanged()}. A log line pushed out by the limit or cleared changes the counts of its
 * trace, not the trace. A trace keeps the number of its last change, and {@see traces()} lists
 * the traces in the order of these numbers.
 *
 * Memory is bounded by {@see Config}. Above `maxSpans` the least recently updated traces are dropped, and
 * a single trace above it keeps its most recent 90%. Above `maxLogs` or `maxMetrics` the oldest 10% go,
 * and so above {@see self::MAX_FEEDBACK} for feedback. {@see Crons} bounds the cron monitors.
 *
 * The main loop runs {@see process()} while an event consumer runs: about once a second it marks the cron runs
 * that did not come or hung.
 *
 * @internal
 */
final class TelemetryStore implements Processable
{
    public const MAX_FEEDBACK = 1000;

    /** Seconds between two checks of the cron monitors */
    public const CRON_CHECK_INTERVAL = 1.0;

    public readonly Crons $crons;

    /**
     * A random ID of the store, and so of the Trap process: sequence numbers of another process mean nothing here.
     * @var non-empty-string
     */
    public readonly string $id;

    /**
     * From the least to the most recently updated trace.
     *
     * @var array<array-key, Trace>
     */
    private array $traces = [];

    /** @var int<0, max> Transactions and spans of all the traces */
    private int $size = 0;

    /** @var int<0, max> */
    private int $seq = 0;

    /** @var list<Log> From the oldest */
    private array $logs = [];

    /** @var \WeakMap<Log|Metric|Span|Transaction, float> Unix seconds each stored item was received at */
    private \WeakMap $received;

    /**
     * @var array<string, array<string, array{int<0, max>, int<0, max>}>> Trace ID in lower case => project => its
     *      error lines and all its lines, of {@see self::$logs}
     */
    private array $logCounts = [];

    /** @var list<Metric> From the oldest */
    private array $metrics = [];

    /** @var list<Feedback> From the oldest */
    private array $feedback = [];

    /** @var list<TelemetryListener> */
    private array $listeners = [];

    /** @var int<1, max> */
    private readonly int $maxSpans;

    /** @var int<1, max> */
    private readonly int $maxLogs;

    /** @var int<1, max> */
    private readonly int $maxMetrics;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private ?float $cronCheckedAt = null;

    /**
     * @param \Closure(): float|null $clock Current Unix time in seconds.
     * @param Logger|null $logger Told what failed: a check of the cron monitors, a listener.
     */
    public function __construct(
        Config $config = new Config(),
        ?\Closure $clock = null,
        private readonly ?Logger $logger = null,
    ) {
        $defaults = new Config();
        $this->maxSpans = \max(1, $config->maxSpans >= 1 ? $config->maxSpans : $defaults->maxSpans);
        $this->maxLogs = \max(1, $config->maxLogs >= 1 ? $config->maxLogs : $defaults->maxLogs);
        $this->maxMetrics = \max(1, $config->maxMetrics >= 1 ? $config->maxMetrics : $defaults->maxMetrics);
        $this->clock = $clock ?? static fn(): float => \microtime(true);
        $this->id = \bin2hex(\random_bytes(4));
        /** @var \WeakMap<Log|Metric|Span|Transaction, float> $received */
        $received = new \WeakMap();
        $this->received = $received;
        $this->crons = new Crons(function (string $project): void {
            $this->tell($project, ['cron']);
        }, $logger);
    }

    #[\Override]
    public function process(): void
    {
        $now = ($this->clock)();
        // Both ways: a clock set back must not stop the checks
        if ($this->cronCheckedAt !== null && \abs($now - $this->cronCheckedAt) < self::CRON_CHECK_INTERVAL) {
            return;
        }

        $this->cronCheckedAt = $now;
        try {
            $this->crons->check($now);
        } catch (\Throwable $e) {
            // The main loop runs it: a failure must not stop Trap
            $this->logger?->exception($e, 'Sentry Crons: the check failed', important: true);
        }
    }

    public function listen(TelemetryListener $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * A transaction or a span with a stored ID in its trace replaces the stored one.
     * Listeners are told the kinds the batch held, unless it was empty.
     */
    public function add(Batch $batch): void
    {
        $now = ($this->clock)();
        foreach ($batch->transactions as $transaction) {
            $trace = $this->touch($transaction->traceId, $now, spans: true);
            isset($trace->transactions[$transaction->id]) or ++$this->size;
            $trace->transactions[$transaction->id] = $transaction;
            $this->received[$transaction] = $now;
        }

        foreach ($batch->spans as $span) {
            $trace = $this->touch($span->traceId, $now, spans: true);
            isset($trace->spans[$span->spanId]) or ++$this->size;
            unset($trace->spans[$span->spanId]);
            $trace->spans[$span->spanId] = $span;
            $this->received[$span] = $now;
        }

        $this->evictTraces();

        if ($batch->logs !== []) {
            $logs = [...$this->logs, ...$batch->logs];
            $this->logs = self::trim($logs, $this->maxLogs);
            $dropped = \array_slice($logs, 0, \count($logs) - \count($this->logs));
            foreach ($batch->logs as $log) {
                $this->received[$log] = $now;
                $this->countLog($log, 1);
            }
            // A line pushed out by the limit changes the counts of its trace, not the trace: it is no news of it
            foreach ($dropped as $log) {
                $this->countLog($log, -1);
            }
            $this->logsChanged($batch->logs);
        }

        if ($batch->metrics !== []) {
            $this->metrics = self::trim([...$this->metrics, ...$batch->metrics], $this->maxMetrics);
            foreach ($batch->metrics as $metric) {
                $this->received[$metric] = $now;
            }
        }

        if ($batch->feedback !== []) {
            $this->feedback = self::trim([...$this->feedback, ...$batch->feedback], self::MAX_FEEDBACK);
        }

        foreach ($batch->checkIns as $checkIn) {
            $this->crons->record($checkIn);
        }

        $kinds = $batch->kinds();
        if ($kinds !== []) {
            $this->tell($batch->project, $kinds);
        }
    }

    /**
     * The sequence number of the last change of a trace; 0 before the first one.
     *
     * @return int<0, max>
     */
    public function cursor(): int
    {
        return $this->seq;
    }

    /**
     * @return array<array-key, Trace> From the least to the most recently updated one, so in the order
     *         of {@see Trace::$seq}.
     */
    public function traces(): array
    {
        return $this->traces;
    }

    /**
     * A trace by its ID in any case: trace IDs are hexadecimal, and a trace is stored under its ID in lower case.
     */
    public function trace(string $traceId): ?Trace
    {
        return $this->traces[\strtolower($traceId)] ?? null;
    }

    /**
     * The log lines with the trace ID, by their project.
     *
     * @return array<string, array{int<0, max>, int<0, max>}> Project => the lines of the `error` and `fatal` levels
     *         of {@see LogLevel}, and all of them.
     */
    public function traceLogs(string $traceId): array
    {
        return $this->logCounts[\strtolower($traceId)] ?? [];
    }

    /**
     * A count of the errors of a stored trace changed: an exception or an error log line of it came or went.
     * The trace takes the next sequence number, as with a new span, so that a reader by cursor sees it again.
     *
     * @return bool False when no trace of the ID is stored.
     */
    public function countsChanged(string $traceId): bool
    {
        $trace = $this->trace($traceId);
        if ($trace === null) {
            return false;
        }

        $this->touch($trace->id, ($this->clock)(), spans: false);

        return true;
    }

    /**
     * @return list<Log> From the oldest.
     */
    public function logs(): array
    {
        return $this->logs;
    }

    /**
     * When Trap received the log: Unix seconds by its clock, unlike {@see Log::$time} of the sender.
     *
     * @return float|null Null for a log this store never held.
     */
    public function received(Log $log): ?float
    {
        return $this->received[$log] ?? null;
    }

    /**
     * @return list<Metric> From the oldest.
     */
    public function metrics(): array
    {
        return $this->metrics;
    }

    /**
     * @return list<Feedback> From the oldest.
     */
    public function feedback(): array
    {
        return $this->feedback;
    }

    /**
     * @param string|null $project Only the data of this project; everything when null.
     * @param list<string> $keepFeedbackOn Sentry event IDs of errors whose feedback stays, as of pinned errors.
     * @param float|null $until Only the data Trap received at this Unix time or before, by its clock; any when null.
     */
    public function clear(?string $project = null, array $keepFeedbackOn = [], ?float $until = null): void
    {
        $this->crons->clear($project, $until);
        $this->feedback = \array_values(\array_filter(
            $this->feedback,
            static function (Feedback $feedback) use ($project, $keepFeedbackOn, $until): bool {
                if (($project !== null && $feedback->project !== $project) || ($until !== null && $feedback->time > $until)) {
                    return true;
                }
                foreach ($keepFeedbackOn as $eventId) {
                    if ($feedback->isAbout($eventId)) {
                        return true;
                    }
                }
                return false;
            },
        ));

        if ($project === null && $until === null) {
            $this->traces = $this->logs = $this->metrics = $this->logCounts = [];
            $this->size = 0;
            return;
        }

        $received = $this->received;
        // Stays: of another project, or received after the bound
        $other = static fn(Log|Metric|Span|Transaction $item): bool => ($project !== null && $item->project !== $project)
            || ($until !== null && ($received[$item] ?? \INF) > $until);
        $removed = \array_values(\array_filter($this->logs, static fn(Log $log): bool => !$other($log)));
        $this->logs = \array_values(\array_filter($this->logs, $other));
        $this->metrics = \array_values(\array_filter($this->metrics, $other));
        // As past the limit: the counts change, the traces don't
        foreach ($removed as $log) {
            $this->countLog($log, -1);
        }

        $this->size = 0;
        foreach ($this->traces as $id => $trace) {
            $trace->transactions = \array_filter($trace->transactions, $other);
            $trace->spans = \array_filter($trace->spans, $other);
            $size = $trace->size();
            if ($size === 0) {
                unset($this->traces[$id]);
            }
            $this->size += $size;
        }
    }

    /**
     * @template T
     * @param list<T> $items
     * @param int<1, max> $max
     * @return list<T> The newest 90% of `$max` when there are more than `$max` items.
     */
    private static function trim(array $items, int $max): array
    {
        return \count($items) > $max ? \array_slice($items, -($max - \intdiv($max, 10))) : $items;
    }

    /**
     * Tells each listener, whatever another one throws.
     *
     * @param non-empty-string $project
     * @param non-empty-list<'trace'|'log'|'metric'|'feedback'|'cron'> $kinds
     */
    private function tell(string $project, array $kinds): void
    {
        foreach ($this->listeners as $listener) {
            try {
                $listener->stored($project, $kinds);
            } catch (\Throwable $e) {
                $this->logger?->exception($e, 'Telemetry: a listener failed', important: true);
            }
        }
    }

    /**
     * Moves the trace to the end of the update order, creating it when needed. A trace is stored under its ID in
     * lower case, whatever case its parts were sent in.
     *
     * @param non-empty-string $traceId
     * @param bool $spans Whether its spans or transactions changed, rather than only its counts.
     */
    private function touch(string $traceId, float $now, bool $spans): Trace
    {
        $traceId = \strtolower($traceId);
        $trace = $this->traces[$traceId] ?? new Trace($traceId);
        unset($this->traces[$traceId]);
        $trace->seq = ++$this->seq;
        $spans and $trace->spanSeq = $trace->seq;
        $trace->updatedAt = $now;

        return $this->traces[$traceId] = $trace;
    }

    /**
     * @param 1|-1 $delta
     */
    private function countLog(Log $log, int $delta): void
    {
        if ($log->traceId === null) {
            return;
        }

        $traceId = \strtolower($log->traceId);
        [$errors, $all] = $this->logCounts[$traceId][$log->project] ?? [0, 0];
        $errors = \max(0, $errors + (LogLevel::isError(LogLevel::of($log->level)) ? $delta : 0));
        $all = \max(0, $all + $delta);
        if ($all === 0) {
            unset($this->logCounts[$traceId][$log->project]);
            if (($this->logCounts[$traceId] ?? []) === []) {
                unset($this->logCounts[$traceId]);
            }
            return;
        }

        $this->logCounts[$traceId][$log->project] = [$errors, $all];
    }

    /**
     * Changes the traces whose error lines came.
     *
     * @param list<Log> $logs
     */
    private function logsChanged(array $logs): void
    {
        $changed = [];
        foreach ($logs as $log) {
            $log->traceId !== null && LogLevel::isError(LogLevel::of($log->level))
                and $changed[\strtolower($log->traceId)] = true;
        }

        foreach ($changed as $traceId => $_) {
            $this->countsChanged((string) $traceId);
        }
    }

    private function evictTraces(): void
    {
        if ($this->size <= $this->maxSpans) {
            return;
        }

        $count = \count($this->traces);
        foreach ($this->traces as $id => $trace) {
            if ($this->size <= $this->maxSpans || $count === 1) {
                break;
            }

            $this->size = \max(0, $this->size - $trace->size());
            --$count;
            unset($this->traces[$id]);
        }

        $trace = \end($this->traces);
        if ($trace === false || $this->size <= $this->maxSpans) {
            return;
        }

        // A single trace above the limit keeps its most recent spans, then transactions.
        $keep = $this->maxSpans - \intdiv($this->maxSpans, 10);
        $trace->transactions = \array_slice($trace->transactions, -$keep, null, true);
        $trace->spans = \array_slice($trace->spans, -\max(0, $keep - \count($trace->transactions)), null, true);
        $keep === \count($trace->transactions) and $trace->spans = [];
        $this->size = $trace->size();
    }
}
