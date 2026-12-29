<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Telemetry\View;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Telemetry\View\TraceCounts;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(TraceEvents::class)]
final class TraceEventsTest
{
    private const TRACE = '5b8efff798038103d269b633813fc60c';

    public function testRecordReplacedOutOfTheErrorLevelsMovesItsCounts(): void
    {
        $trap = new Trap();
        $events = $trap->get(TraceEvents::class);
        $trap->store->add(self::record('a', 'error', replaceKey: 'health'));
        $before = self::counts($events->counts(self::TRACE));

        $trap->store->add(self::record('b', 'info', replaceKey: 'health'));

        Assert::same($before, [0, 1, 1]);
        Assert::same(self::counts($events->counts(self::TRACE)), [0, 0, 1]);
    }

    public function testErrorReplacedByALogRecordOfTheSameUuidSwitchesItsKind(): void
    {
        $trap = new Trap();
        $events = $trap->get(TraceEvents::class);
        $error = $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::TRACE]]]));
        $before = self::counts($events->counts(self::TRACE));

        $trap->store->add(self::record($error->event->uuid, 'warning'));

        Assert::same($before, [1, 0, 0]);
        Assert::same(self::counts($events->counts(self::TRACE)), [0, 0, 1]);
        Assert::same($events->errors(self::TRACE), []);
    }

    public function testCountsATraceIdSentInCapitals(): void
    {
        $trap = new Trap();
        $events = $trap->get(TraceEvents::class);

        $trap->store->add(self::record('a', 'error', trace: \strtoupper(self::TRACE)));

        Assert::same(self::counts($events->counts(self::TRACE)), [0, 1, 1]);
    }

    /**
     * @param non-empty-string $uuid
     */
    private static function record(
        string $uuid,
        string $level,
        ?string $replaceKey = null,
        string $trace = self::TRACE,
    ): Event {
        return new Event($uuid, 'monolog', [
            'message' => 'Health',
            'level_name' => \strtoupper($level),
            'channel' => 'app',
            'context' => [],
            'extra' => ['trace_id' => $trace],
        ], 1_700_000_000.0, facets: [Facets::TRACE => [$trace], Facets::LEVEL => [$level]], replaceKey: $replaceKey);
    }

    /**
     * @return array{int, int, int} The exceptions, the error log lines and all the log lines.
     */
    private static function counts(TraceCounts $counts): array
    {
        return [$counts->exceptions, $counts->errorLogs, $counts->logs];
    }
}
