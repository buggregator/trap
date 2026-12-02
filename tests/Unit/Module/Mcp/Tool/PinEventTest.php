<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool\PinEvent;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PinEvent::class)]
final class PinEventTest
{
    public function testPinsAndUnpinsAnEvent(): void
    {
        $trap = new Trap();
        $id = $trap->add(Trap::dump('kept'))->event->uuid;
        $tool = $trap->get(PinEvent::class);

        $pinned = $tool->call(['id' => $id]);
        Assert::true($trap->store->isPinned($id));
        $unpinned = $tool->call(['id' => $id, 'pinned' => false]);

        Assert::same($pinned, ['id' => $id, 'pinned' => true]);
        Assert::same($unpinned, ['id' => $id, 'pinned' => false]);
        Assert::false($trap->store->isPinned($id));
        Assert::same(JsonSchema::errors($pinned, (array) $tool->outputSchema()), []);
    }

    public function testIdOfAnUpdateInPlacePinsTheStoredEvent(): void
    {
        $trap = new Trap();
        $trap->store->add(new Event('a', 'monolog', [], 1.0, replaceKey: 'k'));
        $trap->store->add(new Event('b', 'monolog', [], 2.0, replaceKey: 'k'));

        $result = $trap->get(PinEvent::class)->call(['id' => 'b']);

        Assert::same($result, ['id' => 'a', 'pinned' => true]);
        Assert::true($trap->store->isPinned('a'));
    }

    public function testNullPinnedPins(): void
    {
        $trap = new Trap();
        $id = $trap->add(Trap::dump('kept'))->event->uuid;

        $trap->get(PinEvent::class)->call(['id' => $id, 'pinned' => null]);

        Assert::true($trap->store->isPinned($id));
    }

    public function testUnknownIdFails(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('No event with ID `nope`');

        (new Trap())->get(PinEvent::class)->call(['id' => 'nope']);
    }
}
