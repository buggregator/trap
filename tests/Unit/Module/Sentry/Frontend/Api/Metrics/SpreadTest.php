<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Histogram;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Spread;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Spread::class)]
#[Test]
final class SpreadTest
{
    public function testHeatmapBoundsOfNothingAndOfOneValue(): void
    {
        $one = self::spread([3.0, 3.0, 2.0], [3.0, 3.0, 1.0]);

        Assert::same(Spread::heatmapBounds([]), []);
        Assert::same(Spread::heatmapBounds([new Spread()]), []);
        Assert::same(Spread::heatmapBounds([$one]), [3.0]);
    }

    public function testHeatmapBoundsInEqualStepsOverEverySpread(): void
    {
        $low = self::spread([0.0, 10.0, 1.0]);
        $high = self::spread([10.0, 20.0, 1.0]);

        $bounds = Spread::heatmapBounds([$low, $high]);

        Assert::same($bounds, \array_map(static fn(int $i): float => (float) $i, \range(1, 20)));
    }

    public function testHeatmapBoundsInEqualRatiosOverOrdersOfMagnitude(): void
    {
        $bounds = Spread::heatmapBounds([self::spread([1.0, 1.0, 1.0], [1024.0, 1024.0, 1.0])]);

        Assert::count($bounds, 20);
        Assert::same(\round($bounds[0], 6), \round(1024 ** 0.05, 6));
        Assert::same(\round($bounds[9], 6), 32.0);
        Assert::same($bounds[19], 1024.0);
    }

    public function testHeatmapBoundsStayLinearAtARatioOf50(): void
    {
        $bounds = Spread::heatmapBounds([self::spread([1.0, 1.0, 1.0], [50.0, 50.0, 1.0])]);

        Assert::same(\round($bounds[0], 6), \round(1 + 49 * 0.05, 6));
    }

    public function testHeatmapBoundsCloseOpenBuckets(): void
    {
        // (-inf, -4] counts as -4, (8, inf) as 8
        $bounds = Spread::heatmapBounds([self::spread([-\INF, -4.0, 1.0], [8.0, \INF, 1.0])]);

        Assert::same([$bounds[0], $bounds[19]], [-4.0 + 12 * 0.05, 8.0]);
    }

    public function testIntoSplitsAnIntervalOverTheBoundsByItsWidth(): void
    {
        $spread = self::spread([10.0, 20.0, 10.0], [10.0, 20.0, 2.0]);

        Assert::same($spread->into([12.0, 15.0, 30.0]), [2.4, 3.6, 6.0, 0.0]);
    }

    public function testIntoRoundsToThousandths(): void
    {
        Assert::same(self::spread([0.0, 3.0, 1.0])->into([1.0]), [0.333, 0.667]);
    }

    public function testIntoPutsSingleValuesAndOpenBucketsWhereTheirEndsBelong(): void
    {
        $spread = self::spread(
            // At a bound: the bound's own bucket
            [5.0, 5.0, 1.0],
            // Above the last bound
            [50.0, 50.0, 2.0],
            // Open upward from 7: above 7
            [7.0, \INF, 4.0],
            // Open downward to 3: counts as (0, 3], its upper end 3
            [-\INF, 3.0, 8.0],
            // Open downward to -2: counts as -2
            [-\INF, -2.0, 16.0],
        );

        Assert::same($spread->into([5.0, 10.0]), [25.0, 4.0, 2.0]);
    }

    public function testIntoAnIntervalAboveEveryBound(): void
    {
        Assert::same(self::spread([20.0, 30.0, 3.0])->into([5.0, 10.0]), [0.0, 0.0, 3.0]);
    }

    public function testIntoWithoutBounds(): void
    {
        Assert::same(self::spread([1.0, 2.0, 3.0], [4.0, 4.0, 1.0])->into([]), [4.0]);
    }

    public function testQuantilesOfEvenlySpreadMeasurements(): void
    {
        $spread = self::spread([0.0, 10.0, 10.0]);

        Assert::same($spread->quantiles([0.0, 0.25, 0.5, 0.95, 1.0]), [0.0, 2.5, 5.0, 9.5, 10.0]);
    }

    public function testQuantilesOfSingleValuesAreThoseValues(): void
    {
        $spread = self::spread([1.0, 1.0, 1.0], [2.0, 2.0, 1.0], [3.0, 3.0, 2.0]);

        Assert::same($spread->quantiles([0.25, 0.5, 0.75, 1.0]), [1.0, 2.0, 3.0, 3.0]);
    }

    public function testQuantilesOverAGapBetweenIntervals(): void
    {
        // 4 in (0, 4], none in (4, 6], 4 in (6, 10]
        $spread = self::spread([0.0, 4.0, 4.0], [6.0, 10.0, 4.0]);

        Assert::same($spread->quantiles([0.25, 0.5, 0.75]), [2.0, 4.0, 8.0]);
    }

    public function testQuantilesOfOverlappingIntervals(): void
    {
        $spread = self::spread([0.0, 10.0, 10.0], [5.0, 10.0, 10.0]);

        // Density 1 over (0, 5], 3 over (5, 10]: half of 20 lies below 5 + 5/3
        Assert::same(\round($spread->quantiles([0.5])[0], 9), \round(5 + 5 / 3, 9));
    }

    public function testQuantilesOfOpenBuckets(): void
    {
        $below = self::spread([-\INF, 4.0, 4.0]);
        $above = self::spread([4.0, \INF, 4.0]);
        $negative = self::spread([-\INF, -4.0, 4.0]);
        $everything = self::spread([-\INF, \INF, 4.0]);

        Assert::same($below->quantiles([0.5]), [2.0], 'Open downward to a positive bound: from 0.');
        Assert::same($above->quantiles([0.5]), [4.0], 'Open upward: its lower bound.');
        Assert::same($negative->quantiles([0.5]), [-4.0], 'Open downward to a negative bound: that bound.');
        Assert::same($everything->quantiles([0.5]), [0.0]);
    }

    public function testQuantilesFallBackToTheHighestEdge(): void
    {
        // The rounding of the shares never leaves a quantile unset
        Assert::same(self::spread([0.0, 1.0, 3.0])->quantiles([1.0]), [1.0]);
    }

    public function testAddingTheSameIntervalSumsItsCount(): void
    {
        $spread = new Spread();
        $spread->addValue(2.0, 1.0);
        $spread->addValue(2.0, 2.0);
        $spread->addValue(-0.0, 1.0);

        Assert::false($spread->isEmpty());
        Assert::same($spread->into([1.0]), [1.0, 3.0]);
        Assert::true((new Spread())->isEmpty());
    }

    public function testExplicitBucketsBecomeIntervals(): void
    {
        $spread = new Spread();
        $spread->add(new Histogram(count: 7, bounds: [10.0, 20.0], buckets: [1.0, 0.0, 6.0]));

        // (-inf, 10] counts as (0, 10]; (20, inf) as 20
        Assert::same($spread->into([10.0, 20.0]), [1.0, 0.0, 6.0]);
        Assert::same(\array_map(static fn(?float $v): ?float => $v === null ? null : \round($v, 9), $spread->quantiles([0.1, 1.0])), [7.0, 20.0]);
    }

    public function testExponentialBucketsWithZerosAndNegatives(): void
    {
        $spread = new Spread();
        // Scale 0: bucket i is (2^i, 2^(i+1)]
        $spread->add(new Histogram(
            count: 8,
            exponential: true,
            scale: 0,
            zero: 2.0,
            positive: [1 => 4.0],
            negative: [0 => 2.0],
        ));

        Assert::same($spread->into([-1.5, 0.0, 2.0, 4.0]), [1.0, 3.0, 0.0, 4.0, 0.0]);
    }

    public function testExponentialBucketsOfANegativeScale(): void
    {
        $spread = new Spread();
        // Scale -1: bucket i is (4^i, 4^(i+1)]
        $spread->add(new Histogram(count: 2, exponential: true, scale: -1, positive: [1 => 2.0]));

        Assert::same($spread->into([4.0, 10.0, 16.0]), [0.0, 1.0, 1.0, 0.0]);
    }

    /**
     * @param array{float, float, float} ...$intervals lo, hi, count
     */
    private static function spread(array ...$intervals): Spread
    {
        $spread = new Spread();
        foreach ($intervals as [$lo, $hi, $count]) {
            if ($lo === $hi) {
                $spread->addValue($lo, $count);
                continue;
            }
            $bounds = [];
            $buckets = [];
            // One explicit bucket (lo, hi]: the open ones from an infinite end
            if ($lo === -\INF) {
                $bounds = [$hi];
                $buckets = [$count, 0.0];
            } elseif ($hi === \INF) {
                $bounds = [$lo];
                $buckets = [0.0, $count];
            } else {
                $bounds = [$lo, $hi];
                $buckets = [0.0, $count, 0.0];
            }
            $spread->add(new Histogram(count: $count, bounds: $bounds, buckets: $buckets));
        }

        return $spread;
    }
}
