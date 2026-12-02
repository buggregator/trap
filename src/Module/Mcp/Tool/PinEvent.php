<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * Pins an event, or unpins it: the pin of the web UI, kept by Trap. A clear keeps a pinned event, and the
 * `maxEvents` limit pushes it out last.
 *
 * The web UI shows a pin it didn't make when it loads the event list again, as a pin made in another tab.
 *
 * @internal
 */
final class PinEvent implements Tool
{
    public function __construct(
        private readonly EventStore $store,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'pin_event';
    }

    #[\Override]
    public function title(): string
    {
        return 'Pin event';
    }

    #[\Override]
    public function description(): string
    {
        return 'Pins a caught event by ID, or unpins it with `pinned: false`: `clear_events`, and a clear of the '
            . 'web UI that keeps the pinned events, keep it, and newer events push it out last. Pin an event the user is to '
            . 'keep, as the one a finding rests on; the web UI shows the pin when it loads the event list again. '
            . 'Take the ID from `list_events`.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'minLength' => 1, 'description' => 'The ID of the event, from `list_events`.'],
                'pinned' => ['type' => 'boolean', 'default' => true, 'description' => '`false` unpins the event.'],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'description' => 'The ID of the event: the one it is stored under.'],
                'pinned' => ['type' => 'boolean', 'description' => 'Whether the event is pinned now.'],
            ],
            'required' => ['id', 'pinned'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return [
            'readOnlyHint' => false,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ];
    }

    /**
     * @return array{id: non-empty-string, pinned: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        /** @var mixed $id */
        $id = $arguments['id'] ?? null;
        \is_string($id) && $id !== '' or throw new \InvalidArgumentException('`id` must be a non-empty string.');
        // A client may send `null` for an argument left unset, as the other tools take it
        /** @var mixed $pinned */
        $pinned = $arguments['pinned'] ?? true;
        \is_bool($pinned) or throw new \InvalidArgumentException('`pinned` must be a boolean.');

        $record = $this->store->record($id) ?? throw new \InvalidArgumentException(
            "No event with ID `$id`: it may have been deleted. Call `list_events` for the current IDs.",
        );
        $this->store->pin($id, $pinned);

        return ['id' => $record->event->uuid, 'pinned' => $pinned];
    }
}
