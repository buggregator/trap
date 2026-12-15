<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Resource;

use Buggregator\Trap\Module\Mcp\Protocol\RpcError;
use Buggregator\Trap\Server\Event\Asset;
use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Event\EmbeddedFile;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * The assets of the stored events as MCP resources: the files of {@see Event::$assets}, read by their URI with
 * `resources/read`. Outputs give their metadata and URI, never their bytes.
 *
 * @psalm-type AssetMeta = array{uri: non-empty-string, name: string, mime_type: string|null, size: int<0, max>}
 *
 * @internal
 */
final class EventAssets
{
    public const TEMPLATE = 'buggregator://events/{uuid}/assets/{asset}';

    /**
     * Bytes `resources/read` gives at most: base64 in JSON takes about 3.7 times the size in memory, all on the event
     * loop. The web UI downloads a larger file.
     */
    public const MAX_READ_BYTES = 32 * 1024 * 1024;

    private const URI = '~^buggregator://events/([^/]+)/assets/([^/]+)$~';

    /** @var \WeakMap<StreamInterface, StreamInterface> A stream that reads once => a seekable copy of it */
    private \WeakMap $copies;

    public function __construct(
        private readonly EventStore $store,
    ) {
        /** @var \WeakMap<StreamInterface, StreamInterface> */
        $this->copies = new \WeakMap();
    }

    /**
     * @return non-empty-string
     */
    public static function uri(string $event, string $asset): string
    {
        return \sprintf('buggregator://events/%s/assets/%s', \rawurlencode($event), \rawurlencode($asset));
    }

    /**
     * @return array<non-empty-string, mixed> An item of `resources/templates/list`.
     */
    public static function template(): array
    {
        return [
            'uriTemplate' => self::TEMPLATE,
            'name' => 'event-asset',
            'title' => 'Event asset',
            'description' => 'The bytes of an asset of an event: a mail attachment, a file uploaded with a request, '
                . 'the raw data no protocol took. `event_get` with `format: payload` lists the URIs in `assets`.',
        ];
    }

    /**
     * @return list<AssetMeta>
     */
    public static function of(Event $event): array
    {
        $assets = [];
        foreach ($event->assets ?? [] as $id => $asset) {
            $file = self::file($asset);
            $file === null or $assets[] = [
                'uri' => self::uri($event->uuid, $id),
                'name' => $file->getClientFilename() ?? ($asset instanceof EmbeddedFile ? $asset->name : $id),
                'mime_type' => $file->getClientMediaType(),
                'size' => \max(0, (int) ($file->getSize() ?? $file->getStream()->getSize())),
            ];
        }

        return $assets;
    }

    /**
     * @param list<AssetMeta> $assets
     *
     * @return list<array<non-empty-string, mixed>> A `resource_link` item of `content` for each.
     */
    public static function links(array $assets): array
    {
        return \array_map(static fn(array $asset): array => [
            'type' => 'resource_link',
            'uri' => $asset['uri'],
            'name' => $asset['name'],
            ...($asset['mime_type'] === null ? [] : ['mimeType' => $asset['mime_type']]),
            'size' => $asset['size'],
        ], $assets);
    }

    /**
     * The links of the web UI to the assets of the event, in the JSON of its payload, as their URIs. The web UI
     * serves an asset at a path of its API that ends with the UUID of an event and the ID of the asset, as
     * `/api/smtp/attachments/<event>/<asset>`. The event UUID of a link may be another one than the stored: an
     * event that replaced the stored one by its replace key links its assets by its own UUID, now an alias. The
     * asset IDs are random UUIDs, so the ID alone tells the asset.
     */
    public static function linked(Event $event, string $json): string
    {
        $ids = [];
        foreach ($event->assets ?? [] as $id => $asset) {
            self::file($asset) === null or $ids[] = \preg_quote($id, '~');
        }
        if ($ids === []) {
            return $json;
        }

        $pattern = '~(?:https?://[^/"\s]+)?/api/[a-z0-9/-]*?/[A-Za-z0-9-]+/(' . \implode('|', $ids)
            . ')(?![A-Za-z0-9-])~';

        return (string) \preg_replace_callback(
            $pattern,
            static fn(array $match): string => self::uri($event->uuid, $match[1]),
            $json,
        );
    }

    /**
     * @return array{contents: list<array{uri: string, mimeType: string, blob: string}>} The result of
     *         `resources/read`.
     *
     * @throws RpcError For a URI of no asset of a stored event.
     */
    public function read(string $uri): array
    {
        \preg_match(self::URI, $uri, $match) === 1 or throw RpcError::resourceNotFound(
            $uri,
            'An asset URI is ' . self::TEMPLATE . ', from `event_get` with `format: payload`.',
        );
        $uuid = \rawurldecode($match[1]);
        $event = $this->store->get($uuid) ?? throw RpcError::resourceNotFound(
            $uri,
            "No event with UUID `$uuid`: it may have been deleted. Call `events_list` for the current UUIDs.",
        );
        /** @var non-empty-string $id Decoded from a non-empty one */
        $id = \rawurldecode($match[2]);
        $file = self::file($event->assets[$id] ?? null) ?? throw RpcError::resourceNotFound(
            $uri,
            "The event has no asset `$id`. Call `event_get` with `format: payload` for its assets.",
        );

        // Checked before any read, then on the copy of a stream that tells no size
        $size = $file->getStream()->getSize() ?? $file->getSize();
        $size === null || $size <= self::MAX_READ_BYTES
            or throw RpcError::resourceTooLarge($uri, $size, self::MAX_READ_BYTES);
        $stream = $this->seekable($file->getStream());
        $size = \max(0, (int) $stream->getSize());
        $size <= self::MAX_READ_BYTES or throw RpcError::resourceTooLarge($uri, $size, self::MAX_READ_BYTES);

        return ['contents' => [[
            'uri' => $uri,
            'mimeType' => $file->getClientMediaType() ?? 'application/octet-stream',
            'blob' => \base64_encode(self::bytes($stream)),
        ]]];
    }

    private static function file(?Asset $asset): ?UploadedFileInterface
    {
        return $asset instanceof AttachedFile || $asset instanceof EmbeddedFile ? $asset->file : null;
    }

    /**
     * All the bytes, the position of the stream left as it was for its other readers.
     */
    private static function bytes(StreamInterface $stream): string
    {
        $position = $stream->tell();
        try {
            $stream->rewind();

            return $stream->getContents();
        } finally {
            $stream->seek($position);
        }
    }

    /**
     * The stream, or for one that reads once a seekable copy of it, made on the first read and kept while the
     * stream lives, so that the next read gets the bytes too. Every asset stream Trap makes is seekable.
     */
    private function seekable(StreamInterface $stream): StreamInterface
    {
        if ($stream->isSeekable()) {
            return $stream;
        }

        $copy = $this->copies[$stream] ?? null;
        if ($copy === null) {
            $copy = Stream::create('');
            while (!$stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $copy->write($chunk);
            }
            $this->copies[$stream] = $copy;
        }

        return $copy;
    }
}
