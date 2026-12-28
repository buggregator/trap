<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

use Psr\Http\Message\UploadedFileInterface;

/**
 * The files of {@see Event::$assets}: mail attachments, files uploaded with a request, the raw bytes no protocol took.
 * A reader names each by a URI of its own: an MCP resource, a path of the HTTP API.
 *
 * @psalm-type AssetMeta = array{uri: non-empty-string, name: string, mime_type: string|null, size: int<0, max>}
 *
 * @internal
 */
final class AssetFiles
{
    /**
     * @param \Closure(string, string): non-empty-string $uri The URI of an asset by the UUID of the event and its ID.
     *
     * @return list<AssetMeta>
     */
    public static function of(Event $event, \Closure $uri): array
    {
        $assets = [];
        foreach ($event->assets ?? [] as $id => $asset) {
            $file = self::file($asset);
            if ($file === null) {
                continue;
            }

            /** @var int<0, max> $size The bytes of the stream, whatever size the sender told */
            $size = $file->getStream()->getSize() ?? $file->getSize() ?? 0;
            $assets[] = [
                'uri' => $uri($event->uuid, (string) $id),
                'name' => self::name($asset, $file, (string) $id),
                'mime_type' => $file->getClientMediaType(),
                'size' => $size,
            ];
        }

        return $assets;
    }

    /**
     * The links of the web UI to the assets of the event, in the JSON of its payload, as their URIs. The web UI
     * serves an asset at a path of its API that ends with the UUID of an event and the ID of the asset, as
     * `/api/smtp/attachments/<event>/<asset>`. The event UUID of a link may be another one than the stored: an
     * event that replaced the stored one by its replace key links its assets by its own UUID, now an alias. The
     * asset IDs are random UUIDs, so the ID alone tells the asset.
     *
     * @param \Closure(string, string): non-empty-string $uri The URI of an asset by the UUID of the event and its ID.
     */
    public static function linked(Event $event, string $json, \Closure $uri): string
    {
        $ids = [];
        foreach ($event->assets ?? [] as $id => $asset) {
            self::file($asset) === null or $ids[] = \preg_quote((string) $id, '~');
        }
        if ($ids === []) {
            return $json;
        }

        $pattern = '~(?:https?://[^/"\s]+)?/api/[a-z0-9/-]*?/[A-Za-z0-9-]+/(' . \implode('|', $ids)
            . ')(?![A-Za-z0-9-])~';

        return (string) \preg_replace_callback(
            $pattern,
            static fn(array $match): string => $uri($event->uuid, $match[1]),
            $json,
        );
    }

    /**
     * The file of an asset that has one with its bytes: a file of a failed upload has none.
     */
    public static function file(?Asset $asset): ?UploadedFileInterface
    {
        $file = match (true) {
            $asset instanceof AttachedFile, $asset instanceof EmbeddedFile => $asset->file,
            default => null,
        };

        return $file?->getError() === \UPLOAD_ERR_OK ? $file : null;
    }

    /**
     * The name of the file as sent, else the name of an inline part, else the ID of the asset.
     */
    public static function name(Asset $asset, UploadedFileInterface $file, string $id): string
    {
        return $file->getClientFilename() ?? ($asset instanceof EmbeddedFile ? $asset->name : $id);
    }
}
