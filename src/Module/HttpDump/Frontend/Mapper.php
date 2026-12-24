<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\HttpDump\Frontend;

use Buggregator\Trap\Module\HttpDump\Frame as HttpFrame;
use Buggregator\Trap\Server\Event\Asset;
use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventMapper;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Support\Uuid;
use Psr\Http\Message\StreamInterface;

/**
 * @internal
 */
final class Mapper implements EventMapper
{
    public const TYPE = 'http-dump';

    /**
     * Bytes of a request body, or of its form fields together, the event keeps, for the page of the event; the feed
     * gets less, see {@see Payload::CARD_BODY_SIZE}. `/api/events` encodes the whole event buffer at once, and JSON
     * writes a control byte as 6 bytes: the bodies of every stored event have to fit under `TRAP_MEMORY_LIMIT`.
     */
    public const BODY_PREVIEW_SIZE = 128 * 1024;

    /** Uploaded files listed: PHP's default `max_file_uploads` */
    public const MAX_FILES = 20;

    /** Bytes kept of the name and of the media type of an uploaded file: both come whole from the part headers */
    public const MAX_FILE_META_SIZE = 1024;

    #[\Override]
    public function map(Frame $frame): Event
    {
        \assert($frame instanceof HttpFrame);

        $request = $frame->request;
        $parsedBody = $request->getParsedBody();
        $parsed = $parsedBody !== null;
        [$post, $postTruncated] = Payload::cutFields(\is_array($parsedBody) ? $parsedBody : [], self::BODY_PREVIEW_SIZE);
        [$body, $bodySize] = $parsed
            ? ['', \max(0, (int) $request->getBody()->getSize())]
            : self::preview($request->getBody());

        // The UI shows the path as it is and encodes it itself for the cURL command
        $uri = \rawurldecode(\ltrim($request->getUri()->getPath(), '/'));
        $uuid = Uuid::generate();
        /** @var \ArrayObject<non-empty-string, Asset> $assets */
        $assets = new \ArrayObject();
        $files = [];
        $filesTruncated = false;
        foreach ($frame->iterateUploadedFiles() as $attachment) {
            if (\count($files) === self::MAX_FILES) {
                $filesTruncated = true;
                break;
            }

            // Only a listed file becomes an asset: the list is the only way to its download
            $asset = new AttachedFile(id: Uuid::generate(), file: $attachment);
            $assets->offsetSet($asset->uuid, $asset);
            $files[] = [
                'uuid' => $asset->uuid,
                'name' => self::cutMeta($attachment->getClientFilename(), $filesTruncated),
                'uri' => "/api/http-dump/attachments/{$uuid}/{$asset->uuid}",
                'size' => $attachment->getSize(),
                'mime' => self::cutMeta($attachment->getClientMediaType(), $filesTruncated),
            ];
        }

        return new Event(
            uuid: $uuid,
            type: self::TYPE,
            payload: new Payload([
                'received_at' => $frame->time->format('Y-m-d H:i:s'),
                'host' => $request->getHeaderLine('Host'),
                'request' => [
                    'method' => $request->getMethod(),
                    'uri' => $uri,
                    'headers' => $request->getHeaders(),
                    'body' => $body,
                    'body_size' => $bodySize,
                    'body_truncated' => \strlen($body) < $bodySize && !$parsed,
                    'query' => $request->getQueryParams(),
                    'post' => $post,
                    'post_truncated' => $postTruncated,
                    'cookies' => $request->getCookieParams(),
                    'files' => $files,
                    'files_truncated' => $filesTruncated,
                ],
            ]),
            timestamp: (float) $frame->time->format('U.u'),
            assets: $assets,
            facets: (new Facets())
                ->add(Facets::HOST, \preg_replace('/:\d*$/', '', $request->getHeaderLine('Host')))
                ->add(Facets::TRACE, Facets::traceFromHeaders($request->getHeaderLine(...)))
                ->toArray(),
        );
    }

    private static function cutMeta(?string $value, bool &$cut): ?string
    {
        if ($value === null || \strlen($value) <= self::MAX_FILE_META_SIZE) {
            return $value;
        }

        $cut = true;
        return Payload::cutText($value, self::MAX_FILE_META_SIZE);
    }

    /**
     * @return array{string, int<0, max>} The first {@see self::BODY_PREVIEW_SIZE} bytes of the body
     *         and the size of the whole body.
     */
    private static function preview(StreamInterface $body): array
    {
        $body->rewind();
        $preview = '';
        // A stream may give less than asked at once. A byte past the preview tells whether the cut splits a character
        while (!$body->eof() && ($left = self::BODY_PREVIEW_SIZE + 1 - \strlen($preview)) > 0) {
            $chunk = $body->read($left);
            if ($chunk === '') {
                break;
            }
            $preview .= $chunk;
        }
        $body->rewind();
        $size = \max(\strlen($preview), (int) $body->getSize());

        return [Payload::cutText($preview, self::BODY_PREVIEW_SIZE), $size];
    }
}
