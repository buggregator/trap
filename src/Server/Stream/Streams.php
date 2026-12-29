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

/**
 * The cursors of the HTTP API: one {@see Cursor} for the events, the traces and the log lines of this Trap process.
 *
 * A container singleton.
 *
 * @internal
 */
final class Streams
{
    /**
     * The ID of this process in its cursors, made of the IDs of its stores: a cursor of another process, or of
     * other stores in tests, is read by time.
     *
     * @var non-empty-string
     */
    public readonly string $process;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): float|null $clock Current Unix time in seconds.
     */
    public function __construct(
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
        private readonly LogJournal $journal,
        ?\Closure $clock = null,
    ) {
        $this->process = \hash('crc32b', "{$events->id}.{$telemetry->id}.{$journal->id}");
        $this->clock = $clock ?? static fn(): float => \microtime(true);
    }

    /**
     * The cursor of now: everything stored so far is before it.
     */
    public function cursor(): Cursor
    {
        return new Cursor(
            ($this->clock)(),
            $this->process,
            $this->events->cursor(),
            $this->telemetry->cursor(),
            $this->journal->cursor(),
        );
    }

    /**
     * The cursor right after an event, for a reader that took the events up to it: the next read by it goes on
     * from the event. Its traces and log lines are those of now, as of {@see self::cursor()}.
     */
    public function cursorAfter(Record $record): Cursor
    {
        return new Cursor(
            $record->storedAt,
            $this->process,
            $record->seq,
            $this->telemetry->cursor(),
            $this->journal->cursor(),
        );
    }

    /**
     * The cursor right after a trace, for a reader that took the traces up to it in the order of their last changes:
     * the next read by it goes on from there. Its time is that of the next trace to read, so that a read by time
     * misses none; its events and log lines are those of now, as of {@see self::cursor()}.
     *
     * @param int<0, max> $seq The {@see Trace::$seq} of the last trace taken.
     */
    public function cursorAfterTrace(int $seq): Cursor
    {
        $time = null;
        foreach ($this->telemetry->traces() as $trace) {
            if ($trace->seq > $seq) {
                $time = $trace->updatedAt;
                break;
            }
        }

        return new Cursor(
            $time ?? ($this->clock)(),
            $this->process,
            $this->events->cursor(),
            $seq,
            $this->journal->cursor(),
        );
    }

    /**
     * The cursor right after a log line, for a reader that took the lines up to it in the order of the
     * {@see LogJournal}: the next read by it goes on from the line. Its time is when the line was stored; its events
     * and traces are those of now, as of {@see self::cursor()}.
     *
     * @param int<0, max> $seq The number of the line in the journal.
     * @param Event|Log $line A Monolog event or a log of the {@see TelemetryStore}.
     */
    public function cursorAfterLog(int $seq, Event|Log $line): Cursor
    {
        $record = $line instanceof Event ? $this->events->record($line->uuid) : null;
        $stored = match (true) {
            $record !== null => $record->storedAt,
            $line instanceof Log => $this->telemetry->received($line),
            default => null,
        };

        return new Cursor(
            // A line gone meanwhile has no time of its own any more
            $stored ?? ($this->clock)(),
            $this->process,
            $this->events->cursor(),
            $this->telemetry->cursor(),
            $seq,
        );
    }

    /**
     * Reads the `since` parameter.
     *
     * @throws \InvalidArgumentException With the message for the client: a value that is no cursor or time, empty,
     *         or a time later than now, which nothing stored could be after.
     */
    public function since(string $value): Since
    {
        $since = $this->read('since', $value);
        if (!$since->exact && $since->cursor->time > ($this->clock)()) {
            throw new \InvalidArgumentException(\sprintf(
                'since: "%s" is later than the clock of Trap; take a cursor from /api/events/cursor',
                $value,
            ));
        }

        return $since;
    }

    /**
     * Reads the `until` parameter: what is not after it is up to it. Unlike `since`, it may be later than now.
     *
     * @throws \InvalidArgumentException With the message for the client: a value that is no cursor or time, or empty.
     */
    public function until(string $value): Since
    {
        return $this->read('until', $value);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function read(string $name, string $value): Since
    {
        \trim($value) === '' and throw new \InvalidArgumentException("{$name}: empty, leave it out instead");

        try {
            $cursor = Cursor::parse($value);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("{$name}: " . $e->getMessage(), previous: $e);
        }

        $exact = $cursor->process === $this->process
            && $cursor->events <= $this->events->cursor()
            && $cursor->traces <= $this->telemetry->cursor()
            && $cursor->logs <= $this->journal->cursor();

        return new Since($cursor, $exact, $this->events, $this->telemetry, $this->journal);
    }
}
