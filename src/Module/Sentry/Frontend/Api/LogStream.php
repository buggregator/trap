<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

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
    ) {}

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
