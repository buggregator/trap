<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * Gets the changes of the {@see EventStore}, right after the store makes them.
 *
 * @internal
 */
interface StoreListener
{
    public function added(Record $record): void;

    /**
     * An event updated the stored one in place: a Ray request adding payloads to its event, or an event with
     * the same replace key, see {@see EventStore::add()}. The UUID is the stored one's.
     *
     * @param Record $previous The stored record before the update: what it held is gone unless the new one holds it.
     */
    public function updated(Record $record, Record $previous): void;

    /**
     * Also called for the oldest event pushed out by a new one.
     *
     * @param bool $bulk The event is pushed out by a limit or removed by a clear, not deleted on its own.
     */
    public function deleted(Record $record, bool $bulk = false): void;

    /**
     * All the events are deleted at once; {@see deleted()} is not called for them.
     */
    public function cleared(): void;
}
