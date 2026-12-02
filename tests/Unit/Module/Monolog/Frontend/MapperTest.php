<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Monolog\Frontend;

use Buggregator\Trap\Module\Monolog\Frame as MonologFrame;
use Buggregator\Trap\Module\Monolog\Frontend\Mapper;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Mapper::class)]
#[Test]
final class MapperTest
{
    public function testFacetsAreChannelLevelHostnameAndTraceId(): void
    {
        $event = (new Mapper())->map(new MonologFrame([
            'message' => 'Payment failed',
            'channel' => 'payments',
            'level_name' => 'WARNING',
            'context' => ['trace_id' => 'from-context'],
            'extra' => ['hostname' => 'web-1', 'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736'],
        ]));

        Assert::same($event->facets, [
            'channel' => ['payments'],
            'level' => ['warning'],
            'host' => ['web-1'],
            'trace' => ['4bf92f3577b34da6a3ce929d0e0e4736'],
        ]);
    }

    public function testTraceIdOfContextWhenExtraHasNone(): void
    {
        $event = (new Mapper())->map(new MonologFrame(['message' => 'x', 'context' => ['trace_id' => 'abc'], 'extra' => []]));

        Assert::same($event->facets, ['trace' => ['abc']]);
    }

    public function testReplaceKeyOfContextOrExtraAndStickyAtTheTop(): void
    {
        $mapper = new Mapper();

        $context = $mapper->map(new MonologFrame(['message' => 'x', 'context' => ['replace_key' => 'a'], 'extra' => ['replace_key' => 'b'], 'is_sticky' => true]));
        $extra = $mapper->map(new MonologFrame(['message' => 'x', 'context' => [], 'extra' => ['replace_key' => 'b']]));
        $nested = $mapper->map(new MonologFrame(['message' => 'x', 'context' => ['is_sticky' => true]]));
        $top = $mapper->map(new MonologFrame(['message' => 'x', 'replace_key' => 'c']));

        Assert::same($context->replaceKey, 'a');
        Assert::true($context->sticky);
        Assert::same($extra->replaceKey, 'b');
        Assert::false($extra->sticky);
        Assert::null($nested->replaceKey);
        Assert::false($nested->sticky);
        Assert::same($top->replaceKey, 'c');
    }
}
