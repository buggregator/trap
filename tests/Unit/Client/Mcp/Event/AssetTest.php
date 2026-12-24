<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Event;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event\Asset;
use Buggregator\Trap\Client\Mcp\Exception\CallFailed;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\TooLarge;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Asset::class)]
#[Covers(Caller::class)]
#[Covers(TooLarge::class)]
final class AssetTest
{
    private const URI = 'buggregator://events/u1/assets/a1';
    private const EVENT = [
        'uuid' => 'u1',
        'type' => 'http-dump',
        'project' => 'default',
        'timestamp' => 1765102242.5,
        'is_pinned' => false,
        'summary' => 'POST /upload',
        'payload' => [],
        'assets' => [['uri' => self::URI, 'name' => 'a.bin', 'mime_type' => null, 'size' => 3]],
    ];

    private FakeTransport $transport;

    public function readDecodesTheBlob(): void
    {
        $asset = $this->asset(FakeTransport::rpc(
            ['contents' => [['uri' => self::URI, 'mimeType' => 'application/octet-stream', 'blob' => \base64_encode("\x00\xFFz")]]],
        ));

        $bytes = $asset->read();

        Assert::same($bytes, "\x00\xFFz");
        Assert::null($asset->mimeType);
        Assert::same($this->transport->message(3)['method'], 'resources/read');
        Assert::same($this->transport->message(3)['params'], ['uri' => self::URI]);
    }

    public function readTakesTheTextOfATextResource(): void
    {
        $asset = $this->asset(FakeTransport::rpc(['contents' => [['uri' => self::URI, 'text' => 'plain']]]));

        Assert::same($asset->read(), 'plain');
    }

    public function readWaitsTheTimeoutOfTheClient(): void
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        $this->transport->push(
            FakeTransport::tool(self::EVENT),
            FakeTransport::rpc(['contents' => [['uri' => self::URI, 'blob' => '']]]),
        );
        $asset = Mcp::create(transport: $this->transport)->withTimeout(30.0)->event('u1')->payload()->assets[0];

        $asset->read();

        Assert::same($this->transport->requests[3]->timeout, 30.0);
    }

    public function assetOfEventGoneIsNotFound(): void
    {
        $asset = $this->asset(FakeTransport::rpcError(-32002, 'Resource not found: ' . self::URI . '.'));

        try {
            $asset->read();
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same(
                [$notFound->method, $notFound->target, $notFound->arguments, $notFound->kind],
                ['resources/read', self::URI, [], CallFailed::NOT_FOUND],
            );
            Assert::string($notFound->getMessage())->startsWith('`resources/read` failed: Resource not found');
        }
    }

    public function assetPastTheCapIsTooLarge(): void
    {
        $asset = $this->asset(FakeTransport::rpcError(-32603, 'Resource too large.', ['size' => 40, 'limit' => 32]));

        try {
            $asset->read();
            Assert::fail('No exception.');
        } catch (TooLarge $tooLarge) {
            Assert::same([$tooLarge->size, $tooLarge->limit, $tooLarge->target, $tooLarge->kind], [40, 32, self::URI, CallFailed::LIMIT_EXCEEDED]);
        }
    }

    #[DataSet([-32603, null], 'no data')]
    #[DataSet([-32603, ['size' => 40]], 'no limit')]
    #[DataSet([-32603, ['size' => '40', 'limit' => '32']], 'sizes as strings')]
    #[DataSet([-32000, ['size' => 40, 'limit' => 32]], 'sizes with another code')]
    public function errorWithoutSizesOfTooLargeIsAProtocolError(int $code, mixed $data): never
    {
        $asset = $this->asset(FakeTransport::rpcError($code, 'Boom.', $data));

        Expect::exception(ProtocolError::class)->withMessageContaining("JSON-RPC error {$code}: Boom.");

        $asset->read();
    }

    public function blobThatIsNoBase64IsAProtocolError(): never
    {
        $asset = $this->asset(FakeTransport::rpc(['contents' => [['uri' => self::URI, 'blob' => '%%%']]]));

        Expect::exception(ProtocolError::class)->withMessageContaining('is not base64');

        $asset->read();
    }

    public function resultWithoutContentsIsAProtocolError(): never
    {
        $asset = $this->asset(FakeTransport::rpc(['contents' => []]));

        Expect::exception(ProtocolError::class)->withMessageContaining('has no `blob`');

        $asset->read();
    }

    public function dumpShowsTheDataOnly(): void
    {
        $asset = $this->asset();

        Assert::same(\array_keys($asset->__debugInfo()), ['uri', 'name', 'mimeType', 'size']);
    }

    /**
     * The asset of {@see EVENT}.
     *
     * @param \Closure(Request): Response ...$answers After `event_get`.
     */
    private function asset(\Closure ...$answers): Asset
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        $this->transport->push(FakeTransport::tool(self::EVENT), ...$answers);

        return Mcp::create(transport: $this->transport)->event('u1')->payload()->assets[0];
    }
}
