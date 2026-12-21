<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\Tool\PinEvent;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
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

        $pinned = $tool->call(['uuid' => $id]);
        Assert::true($trap->store->isPinned($id));
        $unpinned = $tool->call(['uuid' => $id, 'pinned' => false]);

        Assert::same($pinned, ['uuid' => $id, 'is_pinned' => true]);
        Assert::same($unpinned, ['uuid' => $id, 'is_pinned' => false]);
        Assert::false($trap->store->isPinned($id));
        Assert::same(JsonSchema::errors($pinned, (array) $tool->outputSchema()), []);
    }

    public function testIdOfAnUpdateInPlacePinsTheStoredEvent(): void
    {
        $trap = new Trap();
        $trap->store->add(new Event('a', 'monolog', [], 1.0, replaceKey: 'k'));
        $trap->store->add(new Event('b', 'monolog', [], 2.0, replaceKey: 'k'));

        $result = $trap->get(PinEvent::class)->call(['uuid' => 'b']);

        Assert::same($result, ['uuid' => 'a', 'is_pinned' => true]);
        Assert::true($trap->store->isPinned('a'));
    }

    public function testNullPinnedPins(): void
    {
        $trap = new Trap();
        $id = $trap->add(Trap::dump('kept'))->event->uuid;

        $trap->get(PinEvent::class)->call(['uuid' => $id, 'pinned' => null]);

        Assert::true($trap->store->isPinned($id));
    }

    public function testUnknownIdFails(): void
    {
        try {
            (new Trap())->get(PinEvent::class)->call(['uuid' => 'nope']);
            Assert::fail('The call must fail.');
        } catch (ToolError $e) {
            Assert::same($e->kind, ErrorKind::NotFound);
            Assert::same($e->getMessage(), 'No event with UUID `nope`: it may have been deleted. Call `events_list` for the current UUIDs.');
        }
    }

    public function testOldRouteGivesTheOldResult(): void
    {
        $tool = (new Trap())->get(PinEvent::class);
        $route = $tool->oldRoute();

        $old = $route->result(['uuid' => 'a', 'is_pinned' => false]);

        Assert::same($tool->name(), 'event_pin');
        Assert::same($route->name, 'pin_event');
        Assert::same($route->arguments(['id' => 'a', 'pinned' => false]), ['uuid' => 'a', 'pinned' => false]);
        Assert::same($old, ['id' => 'a', 'pinned' => false]);
    }
}
