<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Event;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\TooLarge;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A file of an event, as a mail attachment, a file uploaded with a request, or the raw bytes no protocol took. The
 * payload gives its metadata; {@see read()} gets its bytes.
 *
 * @see spec/mcp/conventions.md#assets
 */
final class Asset
{
    /**
     * @internal Built by the client: a test that needs an asset gets it through a fake transport.
     *
     * @param non-empty-string $uri `buggregator://events/{uuid}/assets/{asset}`; the payload links the asset by it.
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
     * @param array<array-key, mixed> $data An item of `assets` of `event_get`.
     *
     * @throws ProtocolError
     */
    public static function fromArray(array $data, Caller $client): self
    {
        $where = 'an asset';
        $uri = Data::string($data, 'uri', $where);
        $uri !== '' or throw new ProtocolError('An asset has an empty `uri`.');

        return new self(
            $uri,
            Data::string($data, 'name', $where),
            Data::optionalString($data, 'mime_type', $where),
            Data::int($data, 'size', $where),
            $client,
        );
    }

    /**
     * The bytes of the asset, read from the server on each call. They come base64 in JSON: a read holds about three
     * times the size of the asset in memory at its peak.
     *
     * @throws NotFound The event or its asset is gone.
     * @throws TooLarge The asset is larger than the server gives with `resources/read`.
     * @throws McpException
     */
    public function read(): string
    {
        $where = "the result of `resources/read` of {$this->uri}";
        foreach (Data::objects($this->client->resource($this->uri), 'contents', $where) as $content) {
            if (isset($content['blob'])) {
                $bytes = \base64_decode(Data::string($content, 'blob', $where), true);

                return $bytes === false ? throw new ProtocolError("`blob` of {$where} is not base64.") : $bytes;
            }
            // A server outside the contract may give a text resource as text
            if (isset($content['text'])) {
                return Data::string($content, 'text', $where);
            }
        }

        throw new ProtocolError("{$where} has no `blob`.");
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
