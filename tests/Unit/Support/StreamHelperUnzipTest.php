<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Support;

use Buggregator\Trap\Support\Stream\DecodingFailed;
use Buggregator\Trap\Support\StreamHelper;
use Buggregator\Trap\Tests\Unit\FiberTrait;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(StreamHelper::class)]
final class StreamHelperUnzipTest
{
    use FiberTrait;

    #[Test]
    #[DataSet(['hello'], 'short')]
    #[DataSet([''], 'empty')]
    public function testInflatesBody(string $body): void
    {
        Assert::same($this->unzip(\gzencode($body)), $body);
    }

    #[Test]
    public function testInflatesBodyLargerThanOneChunk(): void
    {
        // Random bytes don't compress, so the gzip data spans several read chunks
        $body = \random_bytes(300 * 1024);

        Assert::same($this->unzip(\gzencode($body)), $body);
    }

    #[Test]
    public function testSuspendsBetweenChunks(): void
    {
        $request = (new ServerRequest('POST', '/'))->withBody(Stream::create(\gzencode(\random_bytes(300 * 1024))));
        $fiber = new \Fiber(static fn() => StreamHelper::decodeBody($request, 'gzip'));

        $fiber->start();

        Assert::true($fiber->isSuspended());
    }

    #[Test]
    public function testCorruptedBodyFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body is not valid gzip data.');

        $this->unzip("\x1f\x8b\x07\x00garbage");
    }

    #[Test]
    public function testTruncatedBodyFails(): never
    {
        $gzip = \gzencode(\str_repeat('abc', 10_000));

        Expect::exception(DecodingFailed::class)
            ->withMessage('The request body ends before the end of its gzip data.');

        $this->unzip(\substr($gzip, 0, \intdiv(\strlen($gzip), 2)));
    }

    #[Test]
    public function testDataAfterGzipEndThatIsNoMemberFails(): never
    {
        Expect::exception(DecodingFailed::class)->withMessage('The request body is not valid gzip data.');

        $this->unzip(\gzencode('hello') . 'trailing');
    }

    #[Test]
    public function testInflatesEveryMember(): void
    {
        Assert::same($this->unzip(\gzencode('hello, ') . \gzencode('') . \gzencode('world')), 'hello, world');
    }

    private function unzip(string $gzip): string
    {
        $request = (new ServerRequest('POST', '/'))->withBody(Stream::create($gzip));

        return (string) $this->runInFiber(static fn() => StreamHelper::decodeBody($request, 'gzip'))->getBody();
    }
}
