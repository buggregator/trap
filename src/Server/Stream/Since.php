<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Stream;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;

/**
 * What came after a {@see Cursor}, read by {@see Streams::since()}. A cursor of this process compares the sequence
 * numbers: exact, whatever the clock. A plain time, or a cursor of another process, compares the times the stores
 * took the items at, by the clock of Trap: an item stored at the time itself is after it. Not the time of an event:
 * it may be the start of the request or the connection that brought it, or, for a Ray event, the time it came first.
 *
 * Either way, an item changed after the cursor is after it: a Ray event that got more payloads, an event replaced by
 * its replace key, a trace that got spans, transactions, or an error: an exception or an error log line of it, as
 * {@see TraceEvents} counts them.
 *
 * @internal
 */
final class Since
{
    /**
     * @param bool $exact Whether the cursor is of this process: its numbers decide.
     */
    public function __construct(
        public readonly Cursor $cursor,
        public readonly bool $exact,
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
        private readonly LogJournal $journal,
    ) {}

    public function takesEvent(Event $event): bool
    {
        $record = $this->events->record($event->uuid);

        return $record !== null && $this->takesRecord($record);
    }

    /**
     * @param Record $record A record of the {@see EventStore}, one it no longer holds too.
     */
    public function takesRecord(Record $record): bool
    {
        return $this->exact ? $record->seq > $this->cursor->events : $record->storedAt >= $this->cursor->time;
    }

    /**
     * Whether the stored event is not after the cursor, read as `until`; false for an event the store does not hold.
     */
    public function holdsEvent(Event $event): bool
    {
        $record = $this->events->record($event->uuid);

        return $record !== null && $this->holdsRecord($record);
    }

    /**
     * Whether the record is not after the cursor, read as `until`: stored at its time or before, or up to its number.
     */
    public function holdsRecord(Record $record): bool
    {
        return $this->exact ? $record->seq <= $this->cursor->events : $record->storedAt <= $this->cursor->time;
    }

    public function takesTrace(Trace $trace): bool
    {
        return $this->exact
            ? $trace->seq > $this->cursor->traces
            : $trace->updatedAt >= $this->cursor->time;
    }

    /**
     * @param Event|Log $line A Monolog event or a log of the {@see TelemetryStore}.
     */
    public function takesLog(Event|Log $line): bool
    {
        if ($this->exact) {
            $seq = $this->journal->seqOf($line);

            return $seq !== null && $seq > $this->cursor->logs;
        }

        if ($line instanceof Event) {
            return $this->takesEvent($line);
        }

        $time = $this->telemetry->received($line);

        return $time !== null && $time >= $this->cursor->time;
    }
}
