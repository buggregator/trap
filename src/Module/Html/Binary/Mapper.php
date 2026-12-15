<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Html\Binary;

use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventMapper;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Support\Uuid;
use Nyholm\Psr7\UploadedFile;

/**
 * Maps the traffic no protocol took to an `html` event: the UI has no type of its own for raw bytes,
 * and an `html` event shows any markup, a hexdump and a viewer among them.
 *
 * A connection without bytes makes no event: port checks and TCP health checks connect and close, and would
 * push the events out of the store.
 *
 * @internal
 */
final class Mapper implements EventMapper
{
    #[\Override]
    public function map(Frame $frame): ?Event
    {
        \assert($frame instanceof Frame\Binary);

        if ($frame->getSize() === 0) {
            return null;
        }

        $uuid = Uuid::generate();
        $payload = new Payload($uuid, $frame->stream, $frame->time);
        // The bytes as a file too, for the MCP tools, which give bytes as assets only
        $asset = new AttachedFile(
            Uuid::generate(),
            new UploadedFile($frame->stream, $payload->size, \UPLOAD_ERR_OK, $payload->fileName(), 'application/octet-stream'),
        );

        return new Event(
            uuid: $uuid,
            type: 'html',
            payload: $payload,
            timestamp: (float) $frame->time->format('U.u'),
            assets: new \ArrayObject([$asset->uuid => $asset]),
        );
    }
}
