<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Message;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Previewable;

/**
 * An event as the UI gets it: with the state the store keeps for it.
 *
 * @internal
 */
final class UiEvent implements \JsonSerializable
{
    /**
     * @param bool $preview For a list or the live feed: a {@see Previewable} payload gives its preview.
     * @param array{summary: string, fields: object}|null $view The summary and the fields of the event, for the API.
     */
    public function __construct(
        public readonly Event $event,
        public readonly bool $pinned = false,
        public readonly bool $preview = false,
        public readonly ?array $view = null,
    ) {}

    /**
     * @param array{summary: string, fields: object}|null $view
     */
    public static function of(Event $event, EventStore $store, bool $preview = false, ?array $view = null): self
    {
        return new self($event, $store->isPinned($event->uuid), $preview, $view);
    }

    #[\Override]
    public function jsonSerialize(): array
    {
        $data = $this->event->jsonSerialize();
        $this->preview && $this->event->payload instanceof Previewable
            and $data['payload'] = $this->event->payload->preview();

        // The UI shows a «live» marker on an event with a replace key, and keeps a sticky one on top of its list
        return $data
            + ['is_pinned' => $this->pinned]
            + ($this->event->facets === [] ? [] : ['facets' => $this->event->facets])
            + ($this->event->replaceKey === null ? [] : ['replace_key' => $this->event->replaceKey])
            + ($this->event->sticky ? ['is_sticky' => true] : [])
            + ($this->view ?? []);
    }
}
