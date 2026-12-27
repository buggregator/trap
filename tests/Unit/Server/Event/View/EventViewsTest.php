<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Event\View;

use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\View\EventViews;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\ViewModule;
use Internal\Container\ObjectContainer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(EventViews::class)]
final class EventViewsTest
{
    public static function views(): EventViews
    {
        $container = new ObjectContainer();
        $container->set(new Modules($container, [ViewModule::class]));

        return $container->get(EventViews::class);
    }

    public function testModuleViewGoesFirst(): void
    {
        $event = PayloadSummaryTest::event('fixed', ['message' => 'from the payload']);

        Assert::same(self::views()->summary($event), 'fixed summary');
        Assert::same(self::views()->text(new Record($event, 1, [])), 'fixed text');
    }

    public function testPayloadSummaryIsNext(): void
    {
        $event = PayloadSummaryTest::event('monolog', ['message' => 'from the payload', 'level_name' => 'INFO']);

        Assert::same(self::views()->summary($event), 'INFO from the payload');
    }

    public function testSummaryFallsBackToType(): void
    {
        Assert::same(self::views()->summary(PayloadSummaryTest::event('unknown', [])), 'unknown');
    }

    public function testFailedSummaryFallsBackToType(): void
    {
        Assert::same(self::views()->summary(PayloadSummaryTest::event('broken', [])), 'broken');
    }

    public function testModuleFieldsGoFirstWithoutEmptyValues(): void
    {
        Assert::same(self::views()->fields(PayloadSummaryTest::event('fixed', [])), ['answer' => 42]);
    }

    public function testPayloadFieldsAreNext(): void
    {
        $event = PayloadSummaryTest::event('monolog', ['level_name' => 'INFO', 'channel' => 'app']);

        Assert::same(self::views()->fields($event), ['level' => 'INFO', 'channel' => 'app']);
    }

    #[DataSet(['monolog'])]
    #[DataSet(['sentry'])]
    #[DataSet(['smtp'])]
    #[DataSet(['http-dump'])]
    #[DataSet(['profiler'])]
    public function testTraceIdComesFromTheTraceFacet(string $type): void
    {
        $event = new Event('5a4f8e1c-0000-4000-8000-000000000001', $type, [], 1.0, facets: [Facets::TRACE => ['4bf92f3577b34da6a3ce929d0e0e4736']]);

        Assert::same(self::views()->fields($event)['trace_id'] ?? null, '4bf92f3577b34da6a3ce929d0e0e4736');
    }

    public function testTraceIdOfOtherTypesIsNoField(): void
    {
        $event = new Event('5a4f8e1c-0000-4000-8000-000000000001', 'fixed', [], 1.0, facets: [Facets::TRACE => ['4bf92f3577b34da6a3ce929d0e0e4736']]);

        Assert::same(self::views()->fields($event), ['answer' => 42]);
    }

    public function testEventWithoutTraceHasNoTraceId(): void
    {
        $event = PayloadSummaryTest::event('monolog', ['level_name' => 'INFO']);

        Assert::false(\array_key_exists('trace_id', self::views()->fields($event)));
    }

    public function testFailedOrUnknownEventHasNoFields(): void
    {
        Assert::same(self::views()->fields(PayloadSummaryTest::event('broken', [])), []);
        Assert::same(self::views()->fields(PayloadSummaryTest::event('unknown', [])), []);
    }

    public function testFieldNamesOfTheFirstProviderWin(): void
    {
        $names = self::views()->fieldNames();

        Assert::same($names['fixed'], ['answer', 'empty']);
        Assert::same($names['monolog'], ['ignored', 'trace_id']);
        Assert::same($names['smtp'], ['subject', 'from', 'to', 'cc', 'bcc', 'trace_id']);
    }

    public function testTextFallsBackToPayloadJson(): void
    {
        $record = new Record(PayloadSummaryTest::event('unknown', ['key' => 'value/1']), 1, []);

        Assert::same(self::views()->text($record), "{\n    \"key\": \"value/1\"\n}");
    }

    public function testPayloadJsonCannotEncodeIsReported(): void
    {
        $record = new Record(PayloadSummaryTest::event('unknown', ['value' => \INF]), 1, []);

        $prefix = 'The event has no text view: ';
        $text = self::views()->text($record);

        Assert::string($text)->startsWith($prefix)->contains('Inf and NaN');
    }
}
