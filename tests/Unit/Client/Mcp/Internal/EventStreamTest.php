<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Internal;

use Buggregator\Trap\Client\Mcp\Internal\EventStream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(EventStream::class)]
final class EventStreamTest
{
    public function readsLinesBrokenByCrAlone(): void
    {
        $events = (new EventStream())->feed("data: a\rdata: b\r\rdata: c\r\r");

        Assert::same($events, ["a\nb", 'c']);
    }

    public function takesDataWithoutSpaceAfterTheColon(): void
    {
        $events = (new EventStream())->feed("data:{\"id\":1}\n\ndata:  two\n\n");

        Assert::same($events, ['{"id":1}', ' two']);
    }

    public function joinsAnEventSplitMidLine(): void
    {
        $stream = new EventStream();

        $first = $stream->feed('da');
        $second = $stream->feed("ta: {\"jsonrpc\":");
        $third = $stream->feed("\"2.0\"}\r");
        $fourth = $stream->feed("\n\r\n");

        Assert::same([$first, $second, $third], [[], [], []]);
        Assert::same($fourth, ['{"jsonrpc":"2.0"}']);
    }

    public function skipsCommentsAndOtherFields(): void
    {
        $events = (new EventStream())->feed(": ping\nevent: message\nid: 4\nretry: 100\ndata: x\n\n");

        Assert::same($events, ['x']);
    }

    public function dispatchesNoEventWithoutData(): void
    {
        $events = (new EventStream())->feed("id: 1\n\n\n");

        Assert::same($events, []);
    }
}
