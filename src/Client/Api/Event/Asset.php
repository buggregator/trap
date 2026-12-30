<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Event;

use Buggregator\Trap\Client\Api\Exception\ApiException;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Data;

/**
 * A file of an event, as a mail attachment, a file uploaded with a request, or the raw bytes no protocol took. The
 * payload gives its metadata; {@see read()} gets its bytes.
 *
 */
final class Asset
{
    /**
     * @internal Built by the client: a test that needs an asset gets it through a fake transport.
     *
     * @param non-empty-string $uri The path of its bytes, `/api/event/{uuid}/assets/{asset}`; the payload links the
     *        asset by it.
     * @param string $name The file name, as sent.
     * @param string|null $mimeType The media type, as sent; null when none was.
     * @param int $size Bytes.
     */
    public function __construct(
        public readonly string $uri,
        public readonly string $name,
        public readonly ?string $mimeType,
        public readonly int $size,
        private readonly Caller $client,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data An item of `assets` of `GET /api/event/{uuid}/payload`.
     *
     * @throws ProtocolError
     */
    public static function fromArray(array $data, Caller $client): self
    {
        $where = 'an asset';
        $uri = Data::string($data, 'uri', $where);
        $uri !== '' && $uri[0] === '/' or throw new ProtocolError("An asset has no path as its `uri`: `{$uri}`.");

        return new self(
            $uri,
            Data::string($data, 'name', $where),
            Data::optionalString($data, 'mime_type', $where),
            Data::int($data, 'size', $where),
            $client,
        );
    }

    /**
     * The bytes of the asset, read from the server on each call: `GET` of its {@see self::$uri}.
     *
     * @throws NotFound The event or its asset is gone.
     * @throws ApiException
     */
    public function read(): string
    {
        return $this->client->body($this->uri);
    }

    /**
     * @return array<string, mixed> The data of the asset, without the client it came from.
     */
    public function __debugInfo(): array
    {
        return [
            'uri' => $this->uri,
            'name' => $this->name,
            'mimeType' => $this->mimeType,
            'size' => $this->size,
        ];
    }
}
