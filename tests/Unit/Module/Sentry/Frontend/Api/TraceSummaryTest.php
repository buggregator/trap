<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Module\Sentry\Frontend\Api\TraceSummary;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\TraceCounts;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(TraceSummary::class)]
#[Test]
final class TraceSummaryTest
{
    public function testCountsThePartOfTheProjectAndTheErrorsOfTheEvents(): void
    {
        $trace = new Trace('abc');
        $trace->transactions['t1'] = new Transaction('t1', 'shop', 'abc', 's1', null, 'GET /', 'http.server', 'internal_error', 1.0, 2.0, Source::Sentry, null);
        $trace->transactions['t2'] = new Transaction('t2', 'billing', 'abc', 's2', 's1', 'pay', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, null);
        $counts = new TraceCounts(exceptions: 2, errorLogs: 3, logs: 5);

        Assert::same(TraceSummary::of($trace, 'shop', $counts)->json('ok'), [
            'span_count' => 1,
            'error_count' => 6,
            'failed_spans' => 1,
            'exceptions' => 2,
            'error_logs' => 3,
            'status' => 'error',
        ]);
        Assert::same(TraceSummary::of($trace, 'other', new TraceCounts())->json(''), [
            'span_count' => 0,
            'error_count' => 0,
            'failed_spans' => 0,
            'exceptions' => 0,
            'error_logs' => 0,
            'status' => 'ok',
        ]);
    }
}
