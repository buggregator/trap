<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Support\Match\PatternFailed;

/**
 * The one log stream of every source, which `/api/logs` reads: Monolog records of the feed, and the Sentry and
 * OpenTelemetry logs of the {@see TelemetryStore}.
 *
 * @internal
 */
final class LogStream
{
    public function __construct(
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
        private readonly LogJournal $journal,
    ) {}

    /**
     * What changes with every change of the lines: one added or updated in place moves the journal, one gone, as a
     * deleted record or a log pushed out of its store, changes a count.
     */
    public function state(): string
    {
        return \sprintf('%d/%d/%d', $this->journal->cursor(), \count($this->events), \count($this->telemetry->logs()));
    }

    /**
     * The lines added or changed after a cursor in the order of the {@see LogJournal}, the first added first, as a
     * reader by cursor takes them.
     *
     * @param Since|null $after Only the lines after a cursor; all of them when null.
     * @return list<array{int<1, max>, Event|Log, LogLine}> The number of each line in the journal, its entry and the line.
     *
     * @throws PatternFailed When the regular expression of the filter fails on a line.
     */
    public function oldest(LogFilter $filter, ?Since $after = null): array
    {
        $lines = [];
        foreach ($this->journal->entries() as $seq => $entry) {
            if ($entry instanceof Log) {
                if (!$filter->wants($entry->source->value)) {
                    continue;
                }
                $line = LogLine::fromLog($entry);
            } else {
                $line = LogLine::fromEvent($entry);
                if ($line === null) {
                    continue;
                }
            }

            if ($after?->takesLog($entry) !== false && $filter->matches($line)) {
                $lines[] = [$seq, $entry, $line];
            }
        }

        return $lines;
    }

    /**
     * @param LogFilter::FACET_*|null $skip The facet whose own filter is left out.
     * @param Since|null $after Only the lines after a cursor.
     * @return list<LogLine> The newest first; among equal times, the last received first.
     */
    public function lines(LogFilter $filter, ?string $skip = null, ?Since $after = null): array
    {
        $lines = [];
        if ($filter->wants(LogLine::MONOLOG, $skip)) {
            // The store iterates from the newest event
            foreach ($this->events as $event) {
                if ($event->type !== LogLine::MONOLOG || !$filter->scope->contains($event->projectKey(), $event->timestamp)) {
                    continue;
                }

                if ($after?->takesLog($event) === false) {
                    continue;
                }

                $line = LogLine::fromEvent($event);
                $line !== null && $filter->matches($line, $skip) and $lines[] = $line;
            }
            $lines = \array_reverse($lines);
        }

        foreach ($this->telemetry->logs() as $log) {
            if (!$filter->wants($log->source->value, $skip) || !$filter->scope->contains($log->project, $log->time)) {
                continue;
            }

            if ($after?->takesLog($log) === false) {
                continue;
            }

            $line = LogLine::fromLog($log);
            $filter->matches($line, $skip) and $lines[] = $line;
        }

        // usort is stable: lines of equal times keep the order of arrival within a source, reversed
        $lines = \array_reverse($lines);
        \usort($lines, static fn(LogLine $a, LogLine $b): int => ($b->time ?? 0) <=> ($a->time ?? 0));

        return $lines;
    }
}
