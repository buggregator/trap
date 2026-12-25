<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Telemetry;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\StoreListener;

/**
 * The order the log lines of both stores were added in, for the cursors of `logs_list`, `logs_wait` and the HTTP
 * API: the Monolog records of the {@see EventStore} and the Sentry and OpenTelemetry logs of the {@see TelemetryStore}
 * share one sequence. A record updated in place by its replace key takes the next number, as a new line does;
 * a deleted one leaves the journal, and so does a log pushed out of the telemetry store.
 *
 * A container singleton, created with the log tools or the cursors of the HTTP API: the lines stored before take
 * numbers in the order of the event store, then of the telemetry store.
 *
 * @internal
 */
final class LogJournal implements StoreListener, TelemetryListener
{
    /** The event type of the Monolog records */
    private const MONOLOG = 'monolog';

    /**
     * A random ID of the journal, and so of the Trap process: cursors of another process mean nothing here.
     * @var non-empty-string
     */
    public readonly string $id;

    /** @var int<0, max> */
    private int $seq = 0;

    /**
     * In the order of the numbers: the UUID of a Monolog event, or a log of the telemetry store.
     * @var array<int<1, max>, non-empty-string|Log>
     */
    private array $entries = [];

    /** @var array<string, int<1, max>> The numbers of the Monolog events by their UUIDs */
    private array $records = [];

    /** @var \WeakMap<Log, int<1, max>> */
    private \WeakMap $logs;

    /** @var int<0, max> The logs in {@see self::$entries} */
    private int $logCount = 0;

    public function __construct(
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
    ) {
        $this->id = \bin2hex(\random_bytes(4));
        /** @var \WeakMap<Log, int<1, max>> $logs */
        $logs = new \WeakMap();
        $this->logs = $logs;
        foreach ($events->changedSince(0) as $record) {
            $this->added($record);
        }
        $this->syncLogs();

        $events->listen($this);
        $telemetry->listen($this);
    }

    #[\Override]
    public function added(Record $record): void
    {
        $record->event->type === self::MONOLOG and $this->addRecord($record->event->uuid);
    }

    #[\Override]
    public function updated(Record $record, Record $previous): void
    {
        $this->removeRecord($previous->event->uuid);
        $this->added($record);
    }

    #[\Override]
    public function deleted(Record $record, bool $bulk = false): void
    {
        $this->removeRecord($record->event->uuid);
    }

    #[\Override]
    public function cleared(): void
    {
        foreach ($this->records as $seq) {
            unset($this->entries[$seq]);
        }
        $this->records = [];
    }

    #[\Override]
    public function stored(string $project, array $kinds): void
    {
        \in_array('log', $kinds, true) and $this->syncLogs();
    }

    /**
     * The number of the latest line added or changed; 0 before the first one.
     *
     * @return int<0, max>
     */
    public function cursor(): int
    {
        $this->syncLogs();

        return $this->seq;
    }

    /**
     * @return array<int<1, max>, Event|Log> The lines by their numbers, the first added first.
     */
    public function entries(): array
    {
        $this->syncLogs();
        $entries = [];
        foreach ($this->entries as $seq => $entry) {
            if ($entry instanceof Log) {
                $entries[$seq] = $entry;
                continue;
            }

            $event = $this->events->get($entry);
            $event === null or $entries[$seq] = $event;
        }

        return $entries;
    }

    /**
     * Whether the line of the number is still in the stream, unchanged.
     */
    public function has(int $seq): bool
    {
        $this->syncLogs();

        return isset($this->entries[$seq]);
    }

    /**
     * The number of the line, the last one of a Monolog record updated in place.
     *
     * @param Event|Log $line A Monolog event or a log of the telemetry store.
     *
     * @return int<1, max>|null Null for a line not in the stream.
     */
    public function seqOf(Event|Log $line): ?int
    {
        if ($line instanceof Event) {
            return $this->records[$line->uuid] ?? null;
        }

        $this->syncLogs();
        $seq = $this->logs[$line] ?? null;

        return $seq !== null && isset($this->entries[$seq]) ? $seq : null;
    }

    /**
     * Whether the Monolog event of the UUID is still in the stream, changed or not.
     */
    public function hasRecord(string $uuid): bool
    {
        return isset($this->records[$uuid]);
    }

    /**
     * @param non-empty-string $uuid
     */
    private function addRecord(string $uuid): void
    {
        $seq = ++$this->seq;
        $this->entries[$seq] = $uuid;
        $this->records[$uuid] = $seq;
    }

    private function removeRecord(string $uuid): void
    {
        $seq = $this->records[$uuid] ?? null;
        if ($seq !== null) {
            unset($this->entries[$seq], $this->records[$uuid]);
        }
    }

    /**
     * Numbers the logs the telemetry store got since the last call, and drops the ones it no longer holds.
     */
    private function syncLogs(): void
    {
        $logs = $this->telemetry->logs();
        $new = [];
        // New logs come at the end of the list
        for ($i = \count($logs) - 1; $i >= 0 && !isset($this->logs[$logs[$i]]); --$i) {
            $new[] = $logs[$i];
        }

        foreach (\array_reverse($new) as $log) {
            $seq = ++$this->seq;
            $this->logs[$log] = $seq;
            $this->entries[$seq] = $log;
            ++$this->logCount;
        }

        if ($this->logCount === \count($logs)) {
            return;
        }

        // Logs pushed out or cleared: keep only those the store still holds
        $kept = [];
        foreach ($logs as $log) {
            $seq = $this->logs[$log] ?? null;
            $seq === null or $kept[$seq] = true;
        }
        foreach ($this->entries as $seq => $entry) {
            $entry instanceof Log && !isset($kept[$seq]) and $this->dropLog($seq);
        }
    }

    /**
     * @param int<1, max> $seq
     */
    private function dropLog(int $seq): void
    {
        unset($this->entries[$seq]);
        $this->logCount = \max(0, $this->logCount - 1);
    }
}
