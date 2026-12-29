<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Tracing\Mcp\ListTraces;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\TraceFilter;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(ListTraces::class)]
#[Test]
final class ListTracesWaitTest
{
    public function testTellsTheTimeLeftInSeconds(): void
    {
        Assert::same(ListTraces::timeLeft(10_000_000_000, 4_000_000_000), 6.0);
        Assert::same(ListTraces::timeLeft(5, 5), 0.0);
        Assert::same(ListTraces::timeLeft(4_000_000_000, 10_000_000_000), 0.0);
    }

    public function testFirstCheckGetsTheWholeScanBudgetWhateverTheTimeout(): void
    {
        $trap = new Trap();
        foreach (['a', 'b', 'c'] as $trace) {
            self::add($trap, $trace, 'shop');
        }

        $page = self::list($trap)->wait(null, new TraceFilter(), 3, 0.0, static fn(): bool => false);

        Assert::same(\count($page['traces']), 3);
    }

    public function testEndsAtTheDeadlineItself(): void
    {
        $trap = new Trap();
        self::add($trap, 'a', 'shop');
        $list = self::list($trap);
        $fiber = new \Fiber(static fn(): array => $list->wait(null, new TraceFilter(), 2, 0.0, static fn(): bool => false, clock: static fn(): int => 100));
        $fiber->start();

        Assert::true($fiber->isTerminated());
    }

    public function testChecksAgainOnlyWhenTheStoreChanges(): void
    {
        $trap = new Trap();
        self::add($trap, 'a', 'shop');
        $list = self::list($trap);
        $checks = 0;
        $takes = static function () use (&$checks): bool {
            ++$checks;

            return true;
        };
        $fiber = new \Fiber(static fn(): array => $list->wait(null, new TraceFilter(), 2, 60.0, static fn(): bool => false, $takes));
        $fiber->start();
        $fiber->resume();
        $fiber->resume();

        Assert::same($checks, 1);

        self::add($trap, 'b', 'shop');
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same($checks, 3);
    }

    public function testOnTheTimeoutAnswersTheLastCheckLessTheTracesGone(): void
    {
        $trap = new Trap();
        self::add($trap, 'a', 'gone');
        self::add($trap, 'b', 'shop');
        $list = self::list($trap);
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $fiber = new \Fiber(static fn(): array => $list->wait(null, new TraceFilter(), 3, 1.0, static fn(): bool => false, clock: $clock));
        $fiber->start();
        // A clear moves no cursor: it wakes no wait
        $trap->get(TelemetryStore::class)->clear('gone');
        $fiber->resume();
        Assert::true($fiber->isSuspended());

        $now = 2_000_000_000;
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        $page = $fiber->getReturn();
        Assert::same(\array_keys($page['traces']), [0]);
        Assert::same($page['traces'][0]['trace_id'], \str_repeat('b', 32));
    }

    private static function list(Trap $trap): ListTraces
    {
        return $trap->get(ListTraces::class);
    }

    /**
     * @param non-empty-string $project
     */
    private static function add(Trap $trap, string $trace, string $project): void
    {
        $batch = new Batch($project);
        $id = \str_repeat($trace, 32);
        $batch->transactions[] = new Transaction("t{$trace}", $project, $id, "r{$trace}", null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, null);
        $trap->get(TelemetryStore::class)->add($batch);
    }
}
