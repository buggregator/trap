<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * Deletes events from the buffer the web UI shares: the UI shows them no more after a reload.
 *
 * @internal
 */
final class ClearEvents implements RenamedTool
{
    public function __construct(
        private readonly EventStore $store,
        private readonly EventFilterArguments $filters,
        private readonly Scan $scan,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'events_clear';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute('clear_events');
    }

    #[\Override]
    public function title(): string
    {
        return 'Clear events';
    }

    #[\Override]
    public function description(): string
    {
        return 'Deletes the caught events, all of them or those that match the filter: the same filter as '
            . '`events_list` takes, by type, project, time, text and fields. The Trap web UI drops them on its '
            . 'next load: a page already open keeps showing them. Returns the number of deleted events. The '
            . 'matching pinned events, pinned in the web UI or with `event_pin`, stay, counted in `kept_pinned`, '
            . 'unless `include_pinned` is true. Not needed to see only new events: pass a cursor to `events_list` '
            . 'instead. An argument sent as `null` fails the call: leave it out instead. '
            . \sprintf(
                'A call stops checking events after %s seconds, as a text search over many large events may take '
                . 'longer: then it deletes the matching events found so far and returns `incomplete: true` with '
                . 'a `cursor`; call again with the same filter and `since` set to that cursor to delete the rest.',
                \round($this->scan->budget, 3),
            );
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => [
                    'type' => 'string',
                    'description' => 'The `cursor` of an incomplete call, or of `events_list` or `events_wait`: '
                        . 'only the events changed after it. All the events when omitted. Any other value fails the '
                        . 'call and deletes nothing: an empty or malformed cursor, one of another tool such as '
                        . '`traces_list`, of an earlier run of Trap, or ahead of the events.',
                ],
                ...$this->filters->schema(),
                'include_pinned' => [
                    'type' => 'boolean',
                    'default' => false,
                    'description' => 'Delete the matching pinned events too. A pin marks an '
                        . 'event the user keeps on purpose: set it only when the user asks to delete the pinned events '
                        . 'or all the events with them.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        return [
            'type' => 'object',
            'properties' => [
                'removed' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The number of deleted events.'],
                'kept_pinned' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Present when matching pinned events were kept: their number. '
                        . '`include_pinned: true` deletes them too.',
                ],
                'incomplete' => [
                    'type' => 'boolean',
                    'const' => true,
                    'description' => 'Present when the call ran out of time before checking all the events: '
                        . 'call again with the same filter and `since` set to `cursor` to delete the rest.',
                ],
                'cursor' => [
                    'type' => 'string',
                    'description' => 'With `incomplete`, the `since` of the next call: the events after the '
                        . 'checked ones.',
                ],
            ],
            'required' => ['removed'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return [
            'readOnlyHint' => false,
            'destructiveHint' => true,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ];
    }

    /**
     * @return array{removed: int<0, max>, kept_pinned?: positive-int, incomplete?: true, cursor?: non-empty-string}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        // The other tools read null as an argument left out: here that would widen the deletion
        /** @var mixed $value */
        foreach ($arguments as $name => $value) {
            $value === null and throw new \InvalidArgumentException(
                "`$name` is null: leave the argument out instead.",
            );
        }

        // Unlike a listing, a cursor read as "everything" would delete every event
        $since = \array_key_exists('since', $arguments)
            ? Cursor::exact($arguments['since'], Cursor::EVENTS, $this->store->id, $this->store->cursor())
                ?? throw new \InvalidArgumentException(
                    '`since` must be a `cursor` of this run of Trap, returned by `events_list`, `events_wait` or '
                    . '`events_clear`: take a fresh one from `events_list` or `events_wait`, or leave `since` out '
                    . 'to clear all the events.',
                )
            : 0;
        $filter = $this->filters->parse($arguments);
        $includePinned = Arguments::boolean($arguments, 'include_pinned');
        if ($filter->isEmpty() && $since === 0 && ($includePinned || !$this->store->hasPinned())) {
            $removed = \count($this->store);
            $this->store->clear();

            return ['removed' => $removed];
        }

        // Matched in full before the first deletion: a failing search deletes nothing
        $start = $this->store->cursor();
        $matched = [];
        $walk = $this->scan->walk($this->store, $this->store->changedSince($since));
        foreach ($walk as $record) {
            $filter->matches($record) and $matched[] = $record;
        }

        $removed = 0;
        $kept = 0;
        foreach ($matched as $record) {
            $uuid = $record->event->uuid;
            // Changed while the scan let the server run: the new event was not matched
            if ($this->store->record($uuid)?->seq !== $record->seq) {
                continue;
            }

            if (!$includePinned && $this->store->isPinned($uuid)) {
                ++$kept;
                continue;
            }

            $this->store->delete($uuid, bulk: true);
            ++$removed;
        }

        $result = $kept === 0 ? ['removed' => $removed] : ['removed' => $removed, 'kept_pinned' => $kept];
        $unchecked = $walk->getReturn();
        // Only the pinned events are left, unless some came while the scan let the server run
        $filter->isEmpty() && $since === 0 && $unchecked === null && $this->store->cursor() === $start
            and $this->store->forgetPushedOut();

        return $unchecked === null ? $result : [
            ...$result,
            'incomplete' => true,
            // The records of the snapshot before the unchecked one are all checked
            'cursor' => Cursor::encode(Cursor::EVENTS, $this->store->id, $unchecked->seq - 1),
        ];
    }
}
