<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Event\Event;

/**
 * An {@see EventView} that gives `event_get` with `format: payload` a payload other than the one the web UI gets:
 * one whose web UI payload carries bytes, which the MCP tools give as assets only.
 *
 * @internal
 */
interface EventPayload
{
    /**
     * @return array<non-empty-string, mixed>|null Null to leave the event to the next view.
     */
    public function payload(Event $event): ?array;
}
