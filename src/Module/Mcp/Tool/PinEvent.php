<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * Pins an event, or unpins it: the pin of the web UI, kept by Trap. A clear keeps a pinned event, and the
 * `maxEvents` limit pushes it out last.
 *
 * The web UI shows a pin it didn't make when it loads the event list again, as a pin made in another tab.
 *
 * @internal
 */
final class PinEvent implements RenamedTool
{
    public function __construct(
        private readonly EventStore $store,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'event_pin';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute(
            'pin_event',
            ['id' => 'uuid'],
            static fn(array $result): array => ['id' => $result['uuid'] ?? null, 'pinned' => $result['is_pinned'] ?? null],
        );
    }

    #[\Override]
    public function title(): string
    {
        return 'Pin event';
    }

    #[\Override]
    public function description(): string
    {
        return 'Pins a caught event by UUID, or unpins it with `pinned: false`: `events_clear`, and a clear of the '
            . 'web UI that keeps the pinned events, keep it, and newer events push it out last. Pin an event the user is to '
            . 'keep, as the one a finding rests on; the web UI shows the pin when it loads the event list again. '
            . 'Take the UUID from `events_list`.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'uuid' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'The UUID of the event, from `events_list`.',
                ],
                'pinned' => ['type' => 'boolean', 'default' => true, 'description' => '`false` unpins the event.'],
            ],
            'required' => ['uuid'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        return [
            'type' => 'object',
            'properties' => [
                'uuid' => ['type' => 'string', 'description' => 'The UUID of the event: the one it is stored under.'],
                'is_pinned' => ['type' => 'boolean', 'description' => 'Whether the event is pinned now.'],
            ],
            'required' => ['uuid', 'is_pinned'],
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
     * @return array{uuid: non-empty-string, is_pinned: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        /** @var mixed $uuid */
        $uuid = $arguments['uuid'] ?? null;
        \is_string($uuid) && $uuid !== '' or throw new \InvalidArgumentException('`uuid` must be a non-empty string.');
        // A client may send `null` for an argument left unset, as the other tools take it
        /** @var mixed $pinned */
        $pinned = $arguments['pinned'] ?? true;
        \is_bool($pinned) or throw new \InvalidArgumentException('`pinned` must be a boolean.');

        $record = $this->store->record($uuid) ?? throw ToolError::notFound(
            "No event with UUID `$uuid`: it may have been deleted. Call `events_list` for the current UUIDs.",
        );
        $this->store->pin($uuid, $pinned);

        return ['uuid' => $record->event->uuid, 'is_pinned' => $pinned];
    }
}
