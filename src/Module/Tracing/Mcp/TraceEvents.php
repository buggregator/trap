<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\View\EventViews;
use Buggregator\Trap\Module\Mcp\View\TraceError;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\StoreListener;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

/**
 * The events of the feed that belong to traces by their trace ID: the Sentry errors and the Monolog records, kept
 * as they come and go. The Sentry and OpenTelemetry logs are read from the {@see TelemetryStore}.
 *
 * A change of the errors of a trace changes the trace in the {@see TelemetryStore}, as a new span does: an error
 * event or an error log record arriving or deleted, a record replaced into or out of the error levels. So a reader
 * by cursor, as `traces_list` with `has_errors`, sees a trace whose error came after its spans. Other log records
 * change no count of the trace and leave it as it is.
 *
 * A container singleton, created with the trace tools.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Mcp
 */
final class TraceEvents implements StoreListener
{
    /**
     * @var array<string, array{non-empty-string, string, TraceError|null, bool}> Event UUID => the trace ID in lower
     *      case, the project, the error, and whether it is an error log record
     */
    private array $events = [];

    /**
     * @var array<string, array<string, array{int<0, max>, int<0, max>, int<0, max>}>> Trace ID in lower case =>
     *      project => its exceptions, error log records and log records, of {@see self::$events}
     */
    private array $counts = [];

    public function __construct(
        private readonly EventViews $views,
        private readonly TelemetryStore $telemetry,
        EventStore $store,
    ) {
        foreach ($store->changedSince(0) as $record) {
            $this->index($record);
        }

        $store->listen($this);
    }

    #[\Override]
    public function added(Record $record): void
    {
        $this->changed(null, $this->index($record));
    }

    #[\Override]
    public function updated(Record $record, Record $previous): void
    {
        $old = $this->remove($previous->event->uuid);
        $this->changed($old, $this->index($record));
    }

    #[\Override]
    public function deleted(Record $record): void
    {
        $this->changed($this->remove($record->event->uuid), null);
    }

    #[\Override]
    public function cleared(): void
    {
        $events = $this->events;
        $this->events = $this->counts = [];
        $touched = [];
        foreach ($events as $entry) {
            if (self::counted($entry) && !isset($touched[$entry[0]])) {
                $touched[$entry[0]] = true;
                $this->telemetry->countsChanged($entry[0]);
            }
        }
    }

    /**
     * The errors and log lines of a trace, of the events kept as they change and of the log counts of the
     * {@see TelemetryStore}: no walk over the stores.
     *
     * @param list<non-empty-string> $projects Only the events and log lines of these projects; all when empty.
     */
    public function counts(string $traceId, array $projects = []): TraceCounts
    {
        $traceId = \strtolower($traceId);
        $in = static fn(string|int $project): bool => $projects === [] || \in_array((string) $project, $projects, true);
        $counts = new TraceCounts();
        foreach ($this->counts[$traceId] ?? [] as $project => [$exceptions, $errorLogs, $logs]) {
            $in($project) and $counts = $counts->add($exceptions, $errorLogs, $logs);
        }

        foreach ($this->telemetry->traceLogs($traceId) as $project => [$errorLogs, $logs]) {
            $in($project) and $counts = $counts->add(0, $errorLogs, $logs);
        }

        return $counts;
    }

    /**
     * @param list<non-empty-string> $projects Only the errors of these projects; all when empty.
     *
     * @return list<TraceError> The newest first, as the trace page of the web UI lists them.
     */
    public function errors(string $traceId, array $projects = []): array
    {
        $traceId = \strtolower($traceId);
        $errors = [];
        foreach ($this->events as [$trace, $project, $error]) {
            $error !== null && $trace === $traceId && ($projects === [] || \in_array($project, $projects, true))
                and $errors[] = $error;
        }

        // Stable: errors of one time keep the order of their changes, the latest last, then first once reversed
        $errors = \array_reverse($errors);
        \usort($errors, static fn(TraceError $a, TraceError $b): int => $b->timestamp <=> $a->timestamp);

        return $errors;
    }

    /**
     * @param array{non-empty-string, string, TraceError|null, bool}|null $entry
     */
    private static function counted(?array $entry): bool
    {
        return $entry !== null && ($entry[2] !== null || $entry[3]);
    }

    /**
     * @return array{non-empty-string, string, TraceError|null, bool}|null
     */
    private function index(Record $record): ?array
    {
        $event = $record->event;
        $error = $this->views->traceError($event);
        $log = $error === null ? $this->views->traceLog($event) : null;
        $trace = $error?->traceId ?? $log[0] ?? null;
        if ($trace === null) {
            return null;
        }

        $entry = $this->events[$event->uuid] = [$trace, $event->projectKey(), $error, $log !== null && $log[1]];
        $this->count($entry, 1);

        return $entry;
    }

    /**
     * @return array{non-empty-string, string, TraceError|null, bool}|null The entry of the event, now forgotten.
     */
    private function remove(string $uuid): ?array
    {
        $entry = $this->events[$uuid] ?? null;
        unset($this->events[$uuid]);
        $entry === null or $this->count($entry, -1);

        return $entry;
    }

    /**
     * @param array{non-empty-string, string, TraceError|null, bool} $entry
     * @param 1|-1 $delta
     */
    private function count(array $entry, int $delta): void
    {
        [$trace, $project, $error, $errorLog] = $entry;
        [$exceptions, $errorLogs, $logs] = $this->counts[$trace][$project] ?? [0, 0, 0];
        $counts = [
            \max(0, $exceptions + ($error === null ? 0 : $delta)),
            \max(0, $errorLogs + ($errorLog ? $delta : 0)),
            \max(0, $logs + ($error === null ? $delta : 0)),
        ];
        if ($counts === [0, 0, 0]) {
            unset($this->counts[$trace][$project]);
            if (($this->counts[$trace] ?? []) === []) {
                unset($this->counts[$trace]);
            }
            return;
        }

        $this->counts[$trace][$project] = $counts;
    }

    /**
     * Changes the traces whose counts the change of an event changed.
     *
     * @param array{non-empty-string, string, TraceError|null, bool}|null $old
     * @param array{non-empty-string, string, TraceError|null, bool}|null $new
     */
    private function changed(?array $old, ?array $new): void
    {
        $before = self::counted($old) ? $old : null;
        $after = self::counted($new) ? $new : null;
        if ($before === null && $after === null) {
            return;
        }

        // The same kind of error of the same trace and project: no count moved
        if ($before !== null && $after !== null && $before[0] === $after[0] && $before[1] === $after[1]
            && ($before[2] === null) === ($after[2] === null)
        ) {
            return;
        }

        $before === null or $this->telemetry->countsChanged($before[0]);
        if ($after !== null && $after[0] !== ($before[0] ?? null)) {
            $this->telemetry->countsChanged($after[0]);
        }
    }
}
