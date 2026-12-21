<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * Deletes events by UUID from the buffer the web UI shares: the UI shows them no more after a reload.
 *
 * The store keeps no trace of a deleted event, so a UUID deleted before is as unknown as a wrong one. A call that
 * finds none of its UUIDs fails; one that finds some deletes them and lists the others as `not_found`.
 *
 * @internal
 */
final class DeleteEvent implements RenamedTool
{
    public const MAX_IDS = 200;

    public function __construct(
        private readonly EventStore $store,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'event_delete';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute('delete_event', ['id' => 'uuid', 'ids' => 'uuids']);
    }

    #[\Override]
    public function title(): string
    {
        return 'Delete event';
    }

    #[\Override]
    public function description(): string
    {
        return 'Deletes caught events by UUID: one with `uuid`, or up to ' . self::MAX_IDS . ' with `uuids`. '
            . 'The Trap web UI drops them on its next load. Take the UUIDs from `events_list`. A UUID of no stored '
            . 'event, deleted before too, is listed in `not_found`; when none of the UUIDs is found, the call fails. '
            . 'To delete events by type, time, text or fields, use `events_clear`.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        $uuid = ['type' => 'string', 'minLength' => 1];

        return [
            'type' => 'object',
            'properties' => [
                'uuid' => [...$uuid, 'description' => 'The UUID of the event, from `events_list`.'],
                'uuids' => [
                    'type' => 'array',
                    'items' => $uuid,
                    'minItems' => 1,
                    'maxItems' => self::MAX_IDS,
                    'description' => 'The UUIDs of several events, instead of `uuid`.',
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
                'deleted' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The number of deleted events.'],
                'not_found' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Present when some of the UUIDs are of no stored event: deleted before, pushed '
                        . 'out by newer events, or wrong.',
                ],
            ],
            'required' => ['deleted'],
            'additionalProperties' => false,
        ];
    }

    /**
     * A repeated call deletes nothing more: it fails, as its UUIDs are unknown then.
     */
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
     * @return array{deleted: positive-int, not_found?: non-empty-list<non-empty-string>}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $ids = self::ids($arguments);
        // Checked before the first deletion: a call that fails deletes nothing
        $found = \array_values(\array_filter($ids, fn(string $id): bool => $this->store->record($id) !== null));
        $found === [] and throw ToolError::notFound(\sprintf(
            '%s: %s deleted before or pushed out by newer events. Call `events_list` for the current UUIDs.',
            \count($ids) === 1 ? "No event with UUID `$ids[0]`" : 'None of the UUIDs is of a stored event',
            \count($ids) === 1 ? 'it may have been' : 'they may have been',
        ));

        // An event updated in place has the UUID it came with too: two UUIDs of one event delete it once
        $events = [];
        foreach ($found as $id) {
            $events[(string) $this->store->record($id)?->event->uuid] = true;
        }
        foreach ($events as $uuid => $_) {
            /** @psalm-suppress RedundantCast A digits-only UUID is an integer key */
            $this->store->delete((string) $uuid);
        }

        $missing = \array_values(\array_diff($ids, $found));

        return $missing === []
            ? ['deleted' => \count($events)]
            : ['deleted' => \count($events), 'not_found' => $missing];
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return non-empty-list<non-empty-string> Without repeats.
     *
     * @throws \InvalidArgumentException
     */
    private static function ids(array $arguments): array
    {
        /** @var mixed $id */
        $id = $arguments['uuid'] ?? null;
        /** @var mixed $ids */
        $ids = $arguments['uuids'] ?? null;
        ($id === null) !== ($ids === null) or throw new \InvalidArgumentException(
            'Pass either `uuid`, the UUID of one event, or `uuids`, a list of them.',
        );

        if ($id !== null) {
            \is_string($id) && $id !== '' or throw new \InvalidArgumentException('`uuid` must be a non-empty string.');

            return [$id];
        }

        \is_array($ids) && $ids !== [] && \array_is_list($ids) && \count($ids) <= self::MAX_IDS && \array_filter(
            $ids,
            static fn(mixed $item): bool => \is_string($item) && $item !== '',
        ) === $ids or throw new \InvalidArgumentException(\sprintf(
            '`uuids` must be a list of 1 to %d non-empty strings.',
            self::MAX_IDS,
        ));
        /** @var non-empty-list<non-empty-string> $ids */

        return \array_values(\array_unique($ids));
    }
}
