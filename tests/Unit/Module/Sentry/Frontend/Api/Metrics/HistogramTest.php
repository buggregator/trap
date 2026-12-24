<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Histogram;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(Histogram::class)]
#[Test]
final class HistogramTest
{
    #[DataSet([[]], 'no count')]
    #[DataSet([['otel.count' => '3']], 'a count as text')]
    #[DataSet([['otel.count' => null]], 'a null count')]
    public function testAPointWithoutACountIsNoHistogram(array $attributes): void
    {
        Assert::null(Histogram::fromAttributes($attributes));
    }

    public function testReadsCountSumAndExplicitBuckets(): void
    {
        [$h, $quantiles] = Histogram::fromAttributes([
            'otel.count' => 3,
            'otel.sum' => 45,
            'otel.bucket_bounds' => [10, 20.5],
            'otel.bucket_counts' => [1, 2, 0],
        ]) ?? [null, null];

        Assert::notNull($h);
        Assert::same([$h->count, $h->sum, $h->hasSum], [3.0, 45.0, true]);
        Assert::same([$h->bounds, $h->buckets, $h->exponential], [[10.0, 20.5], [1.0, 2.0, 0.0], false]);
        Assert::same($quantiles, []);
    }

    #[DataSet([['otel.count' => 2.0]], 'no sum')]
    #[DataSet([['otel.count' => 2, 'otel.sum' => 'NaN']], 'a sum as text')]
    #[DataSet([['otel.count' => 2, 'otel.sum' => \INF]], 'an infinite sum')]
    #[DataSet([['otel.count' => 2, 'otel.sum' => \NAN]], 'a sum not a number')]
    public function testASumThatIsNoNumberIsNone(array $attributes): void
    {
        [$h] = Histogram::fromAttributes($attributes) ?? [null];

        Assert::notNull($h);
        Assert::same([$h->count, $h->sum, $h->hasSum], [2.0, 0.0, false]);
    }

    #[DataSet([['otel.bucket_bounds' => [10.0], 'otel.bucket_counts' => [1.0]]], 'one count short')]
    #[DataSet([['otel.bucket_bounds' => [10.0], 'otel.bucket_counts' => [1.0, 2.0, 3.0]]], 'one count too many')]
    #[DataSet([['otel.bucket_bounds' => [], 'otel.bucket_counts' => [1.0]]], 'no bounds')]
    #[DataSet([['otel.bucket_bounds' => [10.0, \INF], 'otel.bucket_counts' => [1.0, 2.0, 3.0]]], 'an infinite bound')]
    #[DataSet([['otel.bucket_bounds' => [10.0], 'otel.bucket_counts' => [1.0, '2']]], 'a count as text')]
    #[DataSet([['otel.bucket_bounds' => ['a' => 10.0], 'otel.bucket_counts' => [1.0, 2.0]]], 'bounds not a list')]
    #[DataSet([['otel.bucket_bounds' => 10.0, 'otel.bucket_counts' => [1.0, 2.0]]], 'bounds not an array')]
    public function testBucketsThatDoNotFitTheirBoundsAreDropped(array $attributes): void
    {
        [$h] = Histogram::fromAttributes(['otel.count' => 3] + $attributes) ?? [null];

        Assert::notNull($h);
        Assert::same([$h->bounds, $h->buckets], [[], []]);
    }

    public function testReadsExponentialBuckets(): void
    {
        [$h] = Histogram::fromAttributes([
            'otel.count' => 5,
            'otel.scale' => -2,
            'otel.zero_count' => 1,
            'otel.positive' => ['offset' => 3, 'bucket_counts' => [2, 0, 1]],
            'otel.negative' => ['offset' => 'x', 'bucket_counts' => [1]],
        ]) ?? [null];

        Assert::notNull($h);
        Assert::same([$h->exponential, $h->scale, $h->zero], [true, -2, 1.0]);
        Assert::same($h->positive, [3 => 2.0, 5 => 1.0], 'Empty buckets are left out.');
        Assert::same($h->negative, [0 => 1.0], 'An offset that is no integer counts as 0.');
    }

    public function testExponentialPartsThatAreNoNumbers(): void
    {
        [$h] = Histogram::fromAttributes([
            'otel.count' => 1,
            'otel.scale' => '1',
            'otel.zero_count' => 'x',
            'otel.positive' => 'x',
        ]) ?? [null];

        Assert::notNull($h);
        Assert::same([$h->exponential, $h->scale, $h->zero, $h->positive], [false, 0, 0.0, []]);
    }

    public function testReadsTheQuantilesOfASummary(): void
    {
        [, $quantiles] = Histogram::fromAttributes([
            'otel.count' => 2,
            'otel.quantiles' => ['0.5' => 12, '0.9' => 'x', '0.99' => 20.5, 1 => 30],
        ]) ?? [null, null];
        [, $none] = Histogram::fromAttributes(['otel.count' => 2, 'otel.quantiles' => 'x']) ?? [null, null];

        Assert::same($quantiles, ['0.5' => 12.0, '0.99' => 20.5, '1' => 30.0]);
        Assert::same($none, []);
    }

    public function testSinceAnEarlierTotalOfExplicitBuckets(): void
    {
        $prev = new Histogram(count: 3, sum: 30, bounds: [10.0], buckets: [1.0, 2.0]);
        $now = new Histogram(count: 7, sum: 100, bounds: [10.0], buckets: [2.0, 5.0]);

        $d = $now->since($prev);

        Assert::notNull($d);
        Assert::same([$d->count, $d->sum, $d->hasSum, $d->bounds, $d->buckets], [4.0, 70.0, true, [10.0], [1.0, 3.0]]);
    }

    public function testSinceKeepsASumOnlyWhenBothHaveOne(): void
    {
        $with = new Histogram(count: 1, sum: 1);
        $without = new Histogram(count: 2, hasSum: false);

        Assert::false($without->since($with)?->hasSum ?? true);
        Assert::false((new Histogram(count: 3, sum: 3))->since($without)?->hasSum ?? true);
        Assert::true((new Histogram(count: 3, sum: 3))->since($with)?->hasSum ?? false);
    }

    #[DataSet([new Histogram(count: 2), new Histogram(count: 3)], 'a smaller count')]
    #[DataSet([new Histogram(count: 3, bounds: [10.0], buckets: [1.0, 2.0]), new Histogram(count: 2, bounds: [20.0], buckets: [1.0, 1.0])], 'other bounds')]
    #[DataSet([new Histogram(count: 3, bounds: [10.0], buckets: [0.0, 3.0]), new Histogram(count: 2, bounds: [10.0], buckets: [1.0, 1.0])], 'a bucket that went down')]
    #[DataSet([new Histogram(count: 3, exponential: true), new Histogram(count: 2)], 'exponential after explicit')]
    #[DataSet([new Histogram(count: 3, exponential: true, zero: 1.0), new Histogram(count: 2, exponential: true, zero: 2.0)], 'a zero count that went down')]
    #[DataSet([new Histogram(count: 3, exponential: true, positive: [1 => 1.0]), new Histogram(count: 2, exponential: true, positive: [1 => 2.0])], 'a positive bucket that went down')]
    #[DataSet([new Histogram(count: 3, exponential: true, negative: [1 => 1.0]), new Histogram(count: 2, exponential: true, negative: [1 => 2.0])], 'a negative bucket that went down')]
    public function testATotalThatDoesNotContinueTheOneBefore(Histogram $now, Histogram $prev): void
    {
        Assert::null($now->since($prev));
    }

    public function testSinceOfExponentialBucketsMergesToTheLowerScale(): void
    {
        $prev = new Histogram(count: 2, exponential: true, scale: 0, zero: 1.0, negative: [2 => 1.0]);
        // Scale 1: buckets 4 and 5 make bucket 2 of scale 0, -1 makes -1
        $now = new Histogram(count: 6, exponential: true, scale: 1, zero: 1.0, positive: [-1 => 1.0], negative: [4 => 2.0, 5 => 1.0]);

        $d = $now->since($prev);

        Assert::notNull($d);
        Assert::same([$d->scale, $d->zero, $d->positive, $d->negative], [0, 0.0, [-1 => 1.0], [2 => 2.0]]);
    }
}
