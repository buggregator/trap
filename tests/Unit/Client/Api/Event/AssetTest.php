<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Event;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Event\Asset;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Asset::class)]
#[Covers(Caller::class)]
final class AssetTest
{
    private const URI = '/api/event/e1/assets/a1';
    private const ASSET = ['uri' => self::URI, 'name' => 'a.bin', 'mime_type' => null, 'size' => 3];
    private const EVENT = [
        'uuid' => 'e1',
        'type' => 'http-dump',
        'project' => 'default',
        'timestamp' => 1765102242.5,
        'is_pinned' => false,
        'summary' => 'POST /upload',
        'payload' => [],
        'assets' => [self::ASSET],
    ];

    private FakeTransport $transport;

    public function readGetsTheBytesOfItsPath(): void
    {
        $asset = $this->asset(new Response(200, ['Content-Type' => 'application/octet-stream'], "\x00\xFFz"));

        $bytes = $asset->read();

        Assert::same($bytes, "\x00\xFFz");
        Assert::same([$asset->uri, $asset->name, $asset->mimeType, $asset->size], [self::URI, 'a.bin', null, 3]);
        Assert::same($this->transport->calls()[1], ['method' => 'GET', 'path' => self::URI, 'query' => [], 'body' => null]);
        Assert::same($this->transport->requests[2]->url, 'http://127.0.0.1:8000' . self::URI);
    }

    public function readTakesAnEmptyBody(): void
    {
        Assert::same($this->asset(new Response(200, [], ''))->read(), '');
    }

    public function readGetsTheBytesOnEachCall(): void
    {
        $asset = $this->asset(FakeTransport::text('one'), FakeTransport::text('two'));

        Assert::same([$asset->read(), $asset->read()], ['one', 'two']);
        Assert::same(\array_column($this->transport->calls(), 'path'), ['/api/event/e1/payload', self::URI, self::URI]);
    }

    public function readWaitsTheTimeoutOfTheClient(): void
    {
        $this->transport = new FakeTransport(
            FakeTransport::settings(),
            FakeTransport::json(self::EVENT),
            FakeTransport::text(''),
        );
        $asset = Api::create(transport: $this->transport)->withTimeout(30.0)->event('e1')->payload()->assets[0];

        $asset->read();

        Assert::same($this->transport->requests[2]->timeout, 30.0);
    }

    public function assetOfEventGoneIsNotFound(): void
    {
        $asset = $this->asset(FakeTransport::error(404, 'No asset a1 of the event e1.', 'not_found'));

        try {
            $asset->read();
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same(
                [$notFound->method, $notFound->path, $notFound->parameters, $notFound->kind, $notFound->status],
                ['GET', self::URI, [], NotFound::NOT_FOUND, 404],
            );
            Assert::same($notFound->getMessage(), '`GET ' . self::URI . '` failed: No asset a1 of the event e1.');
        }
    }

    #[DataSet(['buggregator://events/e1/assets/a1'], 'resource URI')]
    #[DataSet(['api/event/e1/assets/a1'], 'relative path')]
    #[DataSet([''], 'empty')]
    public function uriThatIsNoPathIsAProtocolError(string $uri): never
    {
        $this->transport = new FakeTransport(
            FakeTransport::settings(),
            FakeTransport::json(['assets' => [['uri' => $uri] + self::ASSET]] + self::EVENT),
        );
        $event = Api::create(transport: $this->transport)->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining("An asset has no path as its `uri`: `{$uri}`.");

        $event->payload();
    }

    #[DataSet(['name', 1, '`name` of an asset is not a string'], 'name')]
    #[DataSet(['mime_type', 1, '`mime_type` of an asset is not a string'], 'media type')]
    #[DataSet(['size', '3', '`size` of an asset is not an integer'], 'size')]
    public function assetOfAWrongFieldIsAProtocolError(string $key, mixed $value, string $message): never
    {
        $this->transport = new FakeTransport(
            FakeTransport::settings(),
            FakeTransport::json(['assets' => [[$key => $value] + self::ASSET]] + self::EVENT),
        );
        $event = Api::create(transport: $this->transport)->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining($message);

        $event->payload();
    }

    public function dumpShowsTheDataOnly(): void
    {
        $asset = $this->asset();

        Assert::same($asset->__debugInfo(), ['uri' => self::URI, 'name' => 'a.bin', 'mimeType' => null, 'size' => 3]);
    }

    /**
     * The asset of {@see EVENT}.
     *
     * @param Response ...$answers After the payload.
     */
    private function asset(Response ...$answers): Asset
    {
        $this->transport = new FakeTransport(FakeTransport::settings(), FakeTransport::json(self::EVENT), ...$answers);

        return Api::create(transport: $this->transport)->event('e1')->payload()->assets[0];
    }
}
