<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Event\AssetFiles;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Support\Json;

/**
 * An event as an object for code: its fields, `summary`, `fields`, the `payload` of its {@see EventViews} (left out as
 * `payload_omitted` past {@see self::MAX_PAYLOAD_BYTES} of JSON) and its `assets`, each named by a URI of the reader.
 * The MCP tool `event_get` with `format: payload` and `GET /api/event/{uuid}/payload` give it.
 *
 * @psalm-import-type AssetMeta from AssetFiles
 *
 * @internal
 */
final class EventAnswer
{
    /** Bytes of the JSON of a payload; a larger one is left out. */
    public const MAX_PAYLOAD_BYTES = 1024 * 1024;

    public function __construct(
        private readonly EventStore $store,
        private readonly TextCache $texts,
        private readonly EventViews $views,
    ) {}

    /**
     * @param \Closure(string, string): non-empty-string $uri The URI of an asset by the UUID of the event and its ID;
     *        the links of the payload to its assets take it too.
     *
     * @return array<non-empty-string, mixed>
     *
     * @throws \JsonException
     */
    public function of(Record $record, \Closure $uri): array
    {
        $event = $record->event;
        $result = [
            'uuid' => $event->uuid,
            'type' => $event->type,
            'project' => $event->projectKey(),
            'timestamp' => $event->timestamp,
            'is_pinned' => $this->store->isPinned($event->uuid),
        ];
        $event->sticky and $result['is_sticky'] = true;
        $event->replaceKey === null or $result['replace_key'] = $event->replaceKey;
        $result['summary'] = $this->texts->summary($record);
        $fields = $this->views->fields($event);
        // An empty array is encoded as a JSON list, not as an object
        $fields === [] or $result['fields'] = $fields;

        $json = AssetFiles::linked($event, Json::encode($this->views->payload($event)), $uri);
        $size = \strlen($json);
        if ($size > self::MAX_PAYLOAD_BYTES) {
            $result['payload_omitted'] = ['reason' => 'too_large', 'size' => $size, 'limit' => self::MAX_PAYLOAD_BYTES];
        } else {
            // Decoded as objects: an empty object of the payload stays one, not a list
            /** @var mixed $decoded */
            $decoded = \json_decode($json, false, flags: \JSON_THROW_ON_ERROR);
            /** @psalm-suppress MixedAssignment A payload is any JSON */
            $result['payload'] = $decoded === [] ? new \stdClass() : $decoded;
        }

        $assets = AssetFiles::of($event, $uri);
        $assets === [] or $result['assets'] = $assets;

        return $result;
    }
}
