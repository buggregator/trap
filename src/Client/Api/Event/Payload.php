<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Event;

use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Data;

/**
 * An event as the web UI gets it: its payload and its assets.
 *
 */
final class Payload
{
    /**
     * @internal Built by the client.
     *
     * @param array<array-key, mixed>|null $data The payload of the event type, as the web UI reads it; the links of
     *        the web UI to the assets are their {@see Asset::$uri}. Null when the payload is too large to send. A JSON
     *        object and a list both read as an array, an empty object as `[]`.
     * @param list<Asset> $assets
     * @param PayloadOmitted|null $omitted Why {@see $data} is null.
     */
    public function __construct(
        public readonly ?array $data,
        public readonly array $assets,
        public readonly ?PayloadOmitted $omitted,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data The answer of `GET /api/event/{uuid}/payload`.
     *
     * @throws ProtocolError
     */
    public static function fromArray(array $data, Caller $client): self
    {
        $where = 'the payload of an event';
        $payload = Data::optionalArray($data, 'payload', $where);
        $omitted = Data::optionalArray($data, 'payload_omitted', $where);
        $payload === null xor $omitted === null or throw new ProtocolError(
            "{$where} gives none or both of `payload` and `payload_omitted`.",
        );

        $assets = [];
        foreach (Data::objects($data, 'assets', $where) as $asset) {
            $assets[] = Asset::fromArray($asset, $client);
        }

        return new self(
            $payload,
            $assets,
            $omitted === null ? null : new PayloadOmitted(
                Data::string($omitted, 'reason', '`payload_omitted`'),
                Data::int($omitted, 'size', '`payload_omitted`'),
                Data::int($omitted, 'limit', '`payload_omitted`'),
            ),
        );
    }
}
