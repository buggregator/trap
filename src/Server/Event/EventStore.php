<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

use Buggregator\Trap\Server\Config\Events as Config;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Frame;

/**
 * The events caught by this Trap process, one buffer for the web UI and the other event consumers:
 * an event deleted by one of them is gone for all.
 *
 * A container singleton, filled by the {@see EventCollector}.
 *
 * @internal
 * @implements \IteratorAggregate<non-empty-string, Event>
 */
final class EventStore implements \IteratorAggregate, \Countable
{
    /**
     * UUIDs of replacing events kept to lead to the events they updated, see {@see add()}; the oldest go first,
     * but never the last of a stored event: its payload has it.
     */
    public const MAX_ALIASES = 4096;

    /**
     * A random ID of the store, and so of the Trap process: cursors of another process mean nothing here.
     * @var non-empty-string
     */
    public readonly string $id;

    /**
     * Sorted by event timestamp in descending order when requested via the {@see getIterator()} method.
     * @var array<non-empty-string, Record>
     */
    private array $records = [];

    /**
     * UUIDs of the pinned events: the {@see Config::$maxEvents} limit pushes them out last.
     * @var array<non-empty-string, true>
     */
    private array $pinned = [];

    /** @var array<string, non-empty-string> Events by their projects, types and replace keys, see {@see self::keyOf()} */
    private array $byKey = [];

    /** @var array<non-empty-string, string> Keys of the events in {@see self::$byKey}, by the events */
    private array $keyOf = [];

    /** @var array<non-empty-string, non-empty-string> Stored events by the UUIDs of the events that replaced them */
    private array $aliases = [];

    /** @var array<non-empty-string, array<non-empty-string, true>> The UUIDs in {@see self::$aliases} by stored events */
    private array $aliasesOf = [];

    /** @var array<non-empty-string, non-empty-string> The UUID of the last event that replaced a stored event */
    private array $lastAlias = [];

    /** @var list<\Closure(Record): void> Told of each record the {@see Config::$maxEvents} limit pushes out */
    private array $pushOutWatchers = [];

    /** @var list<\Closure(): void> Told when the pushed-out records are to be forgotten */
    private array $forgetWatchers = [];

    private bool $sorted = false;
    private bool $keepFrames = false;

    /** @var int<0, max> */
    private int $seq = 0;

    /** @var list<StoreListener> */
    private array $listeners = [];

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): float|null $clock Current Unix time in seconds.
     */
    public function __construct(
        private readonly Config $config = new Config(),
        private readonly Logger $logger = new Logger(),
        ?\Closure $clock = null,
    ) {
        $this->id = \bin2hex(\random_bytes(4));
        $this->clock = $clock ?? static fn(): float => \microtime(true);
    }

    public function listen(StoreListener $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Makes the records keep the frames of their events, for a consumer that reads them.
     * Otherwise the frames are dropped once mapped.
     */
    public function keepFrames(): void
    {
        $this->keepFrames = true;
    }

    /**
     * Adds the event, or updates a stored one in place:
     *
     * - the stored event of its UUID: the frames are added to the stored ones, as a Ray request adds payloads to its
     *   event; the event keeps the replace key and the stickiness it came with first. Frames that are all
     *   {@see Snapshot}s carry the whole event: they take the place of the stored ones, and the event keeps its own
     *   replace key and stickiness, as a profile still being built has a key that its last update drops;
     * - else the stored event of the same project, type and {@see Event::$replaceKey}: the event takes its UUID, and
     *   its frames take the place of the stored ones. Its own UUID leads to the event of the same project and type
     *   from then on, as the links in its payload and the next requests of a Ray client have it, up to
     *   {@see self::MAX_ALIASES} such UUIDs. The pin stays with the UUID.
     *
     * @param Frame ...$frames Frames the event is made of; kept only after {@see keepFrames()}.
     */
    public function add(Event $event, Frame ...$frames): Record
    {
        $uuid = $this->aliasOf($event) ?? $event->uuid;
        $stored = $this->records[$uuid] ?? null;
        $frames = \array_values($frames);
        $whole = $frames !== [] && \array_filter($frames, static fn(Frame $f): bool => !$f instanceof Snapshot) === [];
        if ($stored !== null) {
            $whole or $event = $event->withReplace($stored->event->replaceKey, $stored->event->sticky);
            $whole or $frames = [...$stored->frames, ...$frames];
        } elseif ($event->replaceKey !== null && isset($this->records[$this->byKey[self::keyOf($event)] ?? ''])) {
            $uuid = $this->byKey[self::keyOf($event)];
            $stored = $this->records[$uuid];
            // Sticky stays sticky, as the UI keeps it on top
            $event = $event->withReplace($event->replaceKey, $event->sticky || $stored->event->sticky);
            $this->alias($event->uuid, $uuid);
        }

        /** @var non-empty-string $uuid */
        $uuid === $event->uuid or $event = $event->withUuid($uuid);
        $record = new Record($event, ++$this->seq, $this->keepFrames ? $frames : [], ($this->clock)());
        $this->records[$uuid] = $record;
        $this->sorted = false;

        if ($stored !== null) {
            // An event of another type or project under the same UUID moves the key to its own
            $key = $event->replaceKey === null ? null : self::keyOf($event);
            if ($key !== ($this->keyOf[$uuid] ?? null)) {
                unset($this->byKey[$this->keyOf[$uuid] ?? ''], $this->keyOf[$uuid]);
                if ($key !== null) {
                    $this->byKey[$key] = $uuid;
                    $this->keyOf[$uuid] = $key;
                }
            }
            $this->notify(static fn(StoreListener $listener) => $listener->updated($record, $stored));
            return $record;
        }

        if (\count($this->records) > $this->config->maxEvents) {
            $oldest = $this->oldest($event);
            $pushedOut = $this->records[$oldest];
            if ($oldest === $event->uuid) {
                // Older than the one to push out: the listeners never see it
                unset($this->records[$oldest]);
            } else {
                $this->delete($oldest, bulk: true);
            }

            foreach ($this->pushOutWatchers as $watcher) {
                try {
                    $watcher($pushedOut);
                } catch (\Throwable $e) {
                    // The event is stored by now: the listeners still have to hear of it
                    $this->logger->exception($e, 'Event store push out watcher failed');
                }
            }

            if ($oldest === $event->uuid) {
                return $record;
            }
        }

        if ($event->replaceKey !== null) {
            $this->byKey[self::keyOf($event)] = $uuid;
            $this->keyOf[$uuid] = self::keyOf($event);
        }
        // An event of another type that came with the UUID of an alias: the UUID is its own from now on
        $to = $this->aliases[$uuid] ?? null;
        if ($to !== null) {
            unset($this->aliases[$uuid], $this->aliasesOf[$to][$uuid]);
            if (($this->lastAlias[$to] ?? null) === $uuid) {
                unset($this->lastAlias[$to]);
            }
        }
        $this->notify(static fn(StoreListener $listener) => $listener->added($record));

        return $record;
    }

    public function clear(): void
    {
        $this->records = [];
        $this->pinned = [];
        $this->byKey = [];
        $this->keyOf = [];
        $this->aliases = [];
        $this->aliasesOf = [];
        $this->lastAlias = [];

        $this->notify(static fn(StoreListener $listener) => $listener->cleared());
        $this->forgetPushedOut();
    }

    /**
     * @return bool False when there is no such event.
     */
    public function pin(string $uuid, bool $pinned = true): bool
    {
        $uuid = $this->resolve($uuid);
        if ($uuid === '' || !isset($this->records[$uuid])) {
            return false;
        }

        if ($pinned) {
            $this->pinned[$uuid] = true;
        } else {
            unset($this->pinned[$uuid]);
        }

        return true;
    }

    public function isPinned(string $uuid): bool
    {
        return isset($this->pinned[$this->resolve($uuid)]);
    }

    public function hasPinned(): bool
    {
        return $this->pinned !== [];
    }

    /**
     * @param bool $bulk The event is pushed out by a limit or removed by a clear, not deleted on its own; see
     *        {@see StoreListener::deleted()}.
     */
    public function delete(string $uuid, bool $bulk = false): void
    {
        $uuid = $this->resolve($uuid);
        $record = $this->records[$uuid] ?? null;
        if ($record === null) {
            return;
        }

        unset($this->records[$uuid], $this->pinned[$uuid]);
        $key = $this->keyOf[$uuid] ?? null;
        if ($key !== null) {
            unset($this->byKey[$key], $this->keyOf[$uuid]);
        }
        foreach ($this->aliasesOf[$uuid] ?? [] as $alias => $_) {
            unset($this->aliases[$alias]);
        }
        unset($this->aliasesOf[$uuid], $this->lastAlias[$uuid]);

        $this->notify(static fn(StoreListener $listener) => $listener->deleted($record, $bulk));
    }

    /**
     * @param string $uuid The UUID of the event, or of an event that replaced it, see {@see add()}.
     */
    public function get(string $uuid): ?Event
    {
        return $this->record($uuid)?->event;
    }

    /**
     * @param string $uuid See {@see get()}.
     */
    public function record(string $uuid): ?Record
    {
        $uuid = $this->resolve($uuid);

        return $uuid === '' ? null : $this->records[$uuid] ?? null;
    }

    /**
     * Tells the watcher of each record the events limit pushes out, as it was stored, an event pushed out as it comes
     * included: a reader of what was stored in a period needs what it no longer finds. A delete or a clear is no push
     * out.
     *
     * @param \Closure(Record): void $watcher
     * @param \Closure(): void|null $forget Told when the pushed-out records are to be forgotten: on a clear of all the
     *        events, or of all those not pinned, see {@see forgetPushedOut()}.
     */
    public function watchPushOut(\Closure $watcher, ?\Closure $forget = null): void
    {
        $this->pushOutWatchers[] = $watcher;
        $forget === null or $this->forgetWatchers[] = $forget;
    }

    /**
     * Tells the watchers of the push outs to forget the pushed-out records: a clear that deleted every event not pinned
     * deletes them too, as no pushed-out record is pinned. {@see clear()} tells them by itself.
     */
    public function forgetPushedOut(): void
    {
        foreach ($this->forgetWatchers as $forget) {
            try {
                $forget();
            } catch (\Throwable $e) {
                $this->logger->exception($e, 'Event store push out watcher failed to forget');
            }
        }
    }

    /**
     * The sequence number of the last change, to pass to {@see changedSince()} later; 0 before the first one.
     *
     * @return int<0, max>
     */
    public function cursor(): int
    {
        return $this->seq;
    }

    /**
     * The events added or updated after the cursor and not deleted since then. Deletions leave no trace.
     *
     * @param int<0, max> $cursor A value of {@see cursor()}; 0 for all the events.
     *
     * @return list<Record> In the order of the changes.
     */
    public function changedSince(int $cursor): array
    {
        $records = \array_values(\array_filter(
            $this->records,
            static fn(Record $record): bool => $record->seq > $cursor,
        ));
        \usort($records, static fn(Record $a, Record $b): int => $a->seq <=> $b->seq);

        return $records;
    }

    /**
     * The stored events in the order of their changes, the oldest change first, as a reader by cursor takes them.
     *
     * @return list<Record>
     */
    public function inChangeOrder(): array
    {
        // A sorted list: `usort()` drops the keys
        $records = $this->records;
        \usort($records, static fn(Record $a, Record $b): int => $a->seq <=> $b->seq);

        return $records;
    }

    /**
     * Events from the newest to the oldest one.
     *
     * @return \Traversable<non-empty-string, Event>
     */
    #[\Override]
    public function getIterator(): \Traversable
    {
        // Defers sorting of events until it is necessary.
        $this->sort();
        foreach ($this->records as $uuid => $record) {
            yield $uuid => $record->event;
        }
    }

    /**
     * @return int<0, max>
     */
    #[\Override]
    public function count(): int
    {
        return \count($this->records);
    }

    private static function keyOf(Event $event): string
    {
        return $event->projectKey() . "\0" . $event->type . "\0" . (string) $event->replaceKey;
    }

    /**
     * @return string The UUID of a stored event: the UUID itself, or the event it leads to, see {@see add()}.
     */
    private function resolve(string $uuid): string
    {
        return isset($this->records[$uuid]) ? $uuid : $this->aliases[$uuid] ?? $uuid;
    }

    /**
     * Makes the UUID lead to the stored event, and drops the oldest UUID past {@see self::MAX_ALIASES} that is not
     * the last of its event.
     *
     * @param non-empty-string $alias
     * @param non-empty-string $to
     */
    private function alias(string $alias, string $to): void
    {
        $previous = $this->aliases[$alias] ?? null;
        if ($previous !== null) {
            // Taken out first, so that it goes to the end of the order
            unset($this->aliases[$alias], $this->aliasesOf[$previous][$alias]);
            if (($this->lastAlias[$previous] ?? null) === $alias) {
                unset($this->lastAlias[$previous]);
            }
        }
        $this->aliases[$alias] = $to;
        $this->aliasesOf[$to][$alias] = true;
        $this->lastAlias[$to] = $alias;

        if (\count($this->aliases) <= self::MAX_ALIASES) {
            return;
        }
        foreach ($this->aliases as $old => $target) {
            // Not shifted: a digits-only UUID is an integer key, which a shift would renumber
            if (($this->lastAlias[$target] ?? null) !== (string) $old) {
                unset($this->aliases[$old], $this->aliasesOf[$target][$old]);
                return;
            }
        }
    }

    /**
     * @return non-empty-string|null The stored event the UUID of the event leads to, of the same project and type.
     */
    private function aliasOf(Event $event): ?string
    {
        // A stored event of the UUID itself wins, as in {@see self::resolve()}
        $to = isset($this->records[$event->uuid]) ? null : $this->aliases[$event->uuid] ?? null;
        $stored = $to === null ? null : $this->records[$to] ?? null;

        return $stored !== null && $stored->event->type === $event->type
            && $stored->event->projectKey() === $event->projectKey() ? $to : null;
    }

    /**
     * A failing listener is logged: the store and the other listeners go on.
     *
     * @param \Closure(StoreListener): void $call
     */
    private function notify(\Closure $call): void
    {
        foreach ($this->listeners as $listener) {
            try {
                $call($listener);
            } catch (\Throwable $e) {
                $this->logger->exception($e, \sprintf('Event store listener %s failed', $listener::class));
            }
        }
    }

    /**
     * The event to push out for the new one: the oldest of the others not pinned, the oldest of them
     * when all are pinned; the new one when it is older.
     *
     * @return non-empty-string
     */
    private function oldest(Event $new): string
    {
        $uuid = null;
        $time = \INF;
        $pinned = true;
        foreach ($this->records as $key => $record) {
            // A digits-only UUID is an integer key
            $key = (string) $key;
            if ($key === $new->uuid) {
                continue;
            }

            $isPinned = isset($this->pinned[$key]);
            if ($pinned && !$isPinned || $isPinned === $pinned && $record->event->timestamp < $time) {
                $uuid = $key;
                $time = $record->event->timestamp;
                $pinned = $isPinned;
            }
        }

        return $uuid === null || $new->timestamp < $time ? $new->uuid : $uuid;
    }

    /**
     * Sort events by timestamp in descending order.
     */
    private function sort(): void
    {
        if (!$this->sorted) {
            \uasort(
                $this->records,
                static fn(Record $a, Record $b): int => $b->event->timestamp <=> $a->event->timestamp,
            );
            $this->sorted = true;
        }
    }
}
