<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Stacks;

use Buggregator\Trap\Module\Profiler\Stacks\SamplingPeriod;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(SamplingPeriod::class)]
#[Test]
final class SamplingPeriodTest
{
    /**
     * A trace followed for hours: now and then phpspy catches up after a delay, two samples close together.
     */
    public function testRareShortTimesOfALongTraceDoNotMakeThePeriod(): void
    {
        $sampling = new SamplingPeriod();
        $at = 100.0;
        for ($i = 1; $i <= 300_000; ++$i) {
            $at += 0.01;
            $sampling->add($at, '1');
            // Of the same cluster, but each in a bucket of its own
            if ($i % 50_000 === 0) {
                $short = 0.0001 * (1.0 + $i / 5_000_000);
                $sampling->add($at + $short, '1');
                $at += $short;
            }
        }

        Assert::float($sampling->seconds())->greaterThan(0.0099)->lessThan(0.0101);
    }

    public function testTimesFarApartTellNoPeriod(): void
    {
        $sampling = new SamplingPeriod();
        foreach ([1.0, 2.0, 102.0] as $at) {
            $sampling->add($at, '1');
        }

        Assert::null($sampling->seconds());
    }

    public function testOneTimeTellsNoPeriod(): void
    {
        $sampling = new SamplingPeriod();
        $sampling->add(1.0, '1');
        $sampling->add(2.0, '1');

        Assert::null($sampling->seconds());
    }
}
