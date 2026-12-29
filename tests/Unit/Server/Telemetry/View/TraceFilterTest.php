<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Telemetry\View;

use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\SpanCondition;
use Buggregator\Trap\Server\Telemetry\View\TraceCounts;
use Buggregator\Trap\Server\Telemetry\View\TraceFilter;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(TraceFilter::class)]
#[Test]
final class TraceFilterTest
{
    public function testTraceOfUnknownDurationIsShorterThanAnyMinimum(): void
    {
        $unknown = self::summary(new Transaction('t1', 'default', 'abc', 's1', null, 'GET /', 'http.server', 'ok', 1.0, null, Source::Sentry, null));
        $known = self::summary(new Transaction('t2', 'default', 'abc', 's2', null, 'GET /', 'http.server', 'ok', 1.0, 1.0, Source::Sentry, null));

        Assert::false(self::matches(new TraceFilter(minDuration: 0.0), $unknown));
        Assert::true(self::matches(new TraceFilter(minDuration: 0.0), $known));
    }

    public function testEachSpanConditionIsMetByANode(): void
    {
        $trace = self::summary(
            new Transaction('t1', 'default', 'abc', 's1', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'shop'),
            new Transaction('t2', 'default', 'abc', 's2', 's1', 'job', 'queue.task', 'ok', 1.0, 2.0, Source::Sentry, 'worker'),
        );
        $conditions = static fn(array ...$spans): array => SpanCondition::fromArguments(['spans' => $spans]);

        Assert::true(self::matches(new TraceFilter(spans: $conditions(['op' => 'http.server'], ['op' => 'queue.task'])), $trace));
        Assert::false(self::matches(new TraceFilter(spans: $conditions(['op' => 'http.server'], ['op' => 'db'])), $trace));
        Assert::false(self::matches(new TraceFilter(spans: $conditions(['op' => 'db'], ['op' => 'http.server'])), $trace));
    }

    private static function summary(Transaction ...$transactions): TraceSummary
    {
        $trace = new Trace('abc');
        foreach ($transactions as $transaction) {
            $trace->transactions[$transaction->id] = $transaction;
        }

        $summary = TraceSummary::of($trace);
        \assert($summary !== null);

        return $summary;
    }

    private static function matches(TraceFilter $filter, TraceSummary $trace): bool
    {
        return $filter->matches($trace, new TraceCounts(), static fn(): int => 0);
    }
}
