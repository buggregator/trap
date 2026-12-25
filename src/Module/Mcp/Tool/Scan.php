<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Support\TimeSlice;

/**
 * Walks the records a tool filters without freezing the server: rendering the text of a large event for a search
 * takes milliseconds, so in a fiber the walk lets the other fibers run every {@see self::$slice} seconds, and it
 * stops once a call has taken {@see self::$budget} seconds.
 *
 * While the walk is suspended the store may change: a record deleted or changed since the snapshot is left out,
 * or with `$latest` a changed one is given as it is now. A changed one has a later sequence number, so a cursor
 * taken before the walk still gets it.
 *
 * @internal
 */
final class Scan
{
    /** Seconds a call may scan. */
    public const BUDGET = 5.0;

    /** Seconds of work between the suspensions. */
    public const SLICE = 0.02;

    public function __construct(
        public readonly float $budget = self::BUDGET,
        private readonly float $slice = self::SLICE,
    ) {}

    /**
     * @param list<Record> $records A snapshot of the store.
     * @param float|null $budget Seconds to scan for, when fewer than {@see self::$budget}.
     * @param (\Closure(): bool)|null $stop Whether to stop before the next record, as when the client of a wait
     *        has disconnected.
     * @param bool $latest Whether to give a record changed since the snapshot as it is now, rather than leave it
     *        out: for a caller with no cursor to get the change later.
     *
     * @return \Generator<int, Record, mixed, Record|null> The records still stored: unchanged, or with `$latest` as they are now. Returns the first
     *         record left unchecked when the budget ran out or `$stop` said so, null when all were checked.
     *         Out of budget, the first record is still checked, so a call continuing an interrupted walk makes
     *         progress.
     */
    public function walk(
        EventStore $store,
        array $records,
        ?float $budget = null,
        ?\Closure $stop = null,
        bool $latest = false,
    ): \Generator {
        $budget = \max(0.0, \min($this->budget, $budget ?? $this->budget));
        $deadline = \hrtime(true) + (int) ($budget * 1e9);
        $slice = new TimeSlice($this->slice, checkEvery: 1);
        foreach ($records as $i => $record) {
            if (($i > 0 && \hrtime(true) >= $deadline) || ($stop !== null && $stop())) {
                return $record;
            }

            $now = $store->record($record->event->uuid);
            if ($now === null) {
                continue;
            }
            if ($now->seq !== $record->seq) {
                // An alias resolves to another event, which the snapshot holds under its own UUID
                if (!$latest || $now->event->uuid !== $record->event->uuid) {
                    continue;
                }
                $record = $now;
            }

            yield $record;
            $slice->tick();
        }

        return null;
    }
}
