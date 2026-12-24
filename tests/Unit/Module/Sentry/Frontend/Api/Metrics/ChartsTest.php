<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Charts;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Histogram;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Query;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Spread;
use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Source;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * The cases of buggregator/server's `metric_series_test.go`: a chart of 6 steps of 10 s from T0.
 */
#[Covers(Charts::class)]
#[Covers(Histogram::class)]
#[Covers(Spread::class)]
#[Test]
final class ChartsTest
{
    /** 2026-12-23T10:00:00Z */
    private const T0 = 1_798_020_000;

    #[DataSet([[[-5, 100, -9000], [5, 103, -9000], [15, 103, -9000], [35, 110, -9000]], '', ['' => '3,0,null,7,null,null'], []], 'a running total gives differences, the point before the period included')]
    #[DataSet([[[5, 5000, -9000], [15, 5001, -9000]], '', ['' => '0,1,null,null,null,null'], []], 'a first total of unknown age adds nothing')]
    #[DataSet([[[5, 4, 1], [15, 6, 1]], '', ['' => '4,2,null,null,null,null'], []], 'a process that has just started counts from zero')]
    #[DataSet([[[5, 10, -9000], [15, 12, -9000], [25, 40, 18]], '', ['' => '0,2,40,null,null,null'], [25]], 'a restart told by the start time, though the total went up')]
    #[DataSet([[[5, 10, null], [15, 12, null], [25, 3, null]], '', ['' => '0,2,3,null,null,null'], [25]], 'a restart told by the total going down')]
    #[DataSet([[[5, 10, -9000, ['status' => 'ok']], [5, 2, -9000, ['status' => 'error']], [25, 4, 18, ['status' => 'ok']], [45, 1, 18, ['status' => 'error']]], '', ['' => '0,null,4,null,1,null'], [25]], 'one restart is marked once, however late a series shows it')]
    #[DataSet([[[5, 10, -9000], [6, 100, -8000], [15, 12, -9000], [16, 105, -8000], [25, 13, -9000], [26, 106, -8000]], 'step=30', ['' => '9,null'], []], 'two processes of one name do not restart each other')]
    #[DataSet([[[5, 10, -9000, ['status' => 'ok']], [15, 12, -9000, ['status' => 'ok']], [15, 1, -9000, ['status' => 'error']]], 'by=status', ['ok' => '0,2,null,null,null,null', 'error' => 'null,1,null,null,null,null'], []], 'the first error of a running process counts')]
    #[DataSet([[[5, 10, -9000, ['status' => 'ok']], [15, 1, -9000, ['status' => 'error']]], 'attr=status:error', ['' => 'null,1,null,null,null,null'], []], 'also when only the errors are asked for')]
    #[DataSet([[[-5, 100, -9000, ['otel.span.sampling_result' => 'RECORD']], [-4.9, 5, -9000, ['otel.span.sampling_result' => 'DROP']], [5, 110, -9000, ['otel.span.sampling_result' => 'RECORD']], [5.1, 6, -9000, ['otel.span.sampling_result' => 'DROP']]], 'by=otel.span.sampling_result', ['RECORD' => '10,null,null,null,null,null', 'DROP' => '1,null,null,null,null,null'], []], "the sender's own otel.* attributes tell series apart")]
    public function testCounterOfRunningTotals(array $rows, string $query, array $want, array $resets): void
    {
        $metrics = \array_map(
            static fn(array $row): Metric => self::metric('counter', Source::Otel, $row[0], $row[1], self::otel('cumulative', $row[3] ?? []), $row[2]),
            $rows,
        );

        $chart = self::chart($metrics, $query);

        Assert::same(self::lines($chart, 'increase'), $want);
        Assert::same($chart['resets'], \array_map(static fn(int $at): int => self::T0 + $at, $resets));
    }

    public function testCountersOfChangesAndOfSentry(): void
    {
        $delta = static fn(float $at, float $value, array $attributes = []): Metric
            => self::metric('counter', Source::Otel, $at, $value, self::otel('delta', $attributes));
        $sentry = static fn(float $at, float $value, array $attributes): Metric
            => self::metric('counter', Source::Sentry, $at, $value, $attributes);

        Assert::same(
            self::lines(self::chart([$delta(5, 3), $delta(6, 4), $delta(25, 1)]), 'increase'),
            ['' => '7,null,1,null,null,null'],
            'Changes are summed.',
        );
        Assert::same(
            self::lines(self::chart([$delta(5, 3, ['job' => ['type' => 'import']])], 'by=job'), 'increase'),
            ['{"type":"import"}' => '3,null,null,null,null,null'],
            'An OpenTelemetry map with a type is no typed Sentry attribute.',
        );
        Assert::same(
            self::lines(self::chart([
                $sentry(5, 1, ['code' => ['value' => 200, 'type' => 'integer']]),
                $sentry(6, 2, ['code' => ['value' => 500, 'type' => 'integer']]),
                $sentry(15, 5, ['code' => ['value' => 200, 'type' => 'integer']]),
            ], 'by=code'), 'increase'),
            ['200' => '1,5,null,null,null,null', '500' => '2,null,null,null,null,null'],
            'Sentry sends single increments, attributes typed.',
        );
        Assert::same(
            self::lines(self::chart([$sentry(5, 9, ['u' => 'a']), $sentry(5, 2, ['u' => 'b']), $sentry(5, 3, ['u' => 'c'])], 'by=u&limit=1'), 'increase'),
            ['a' => '9,null,null,null,null,null', '(other)' => '5,null,null,null,null,null'],
            'The smaller lines are summed up.',
        );
    }

    public function testCounterRateAndGrid(): void
    {
        $chart = self::chart([self::metric('counter', Source::Otel, 5, 3, self::otel('delta'))]);

        Assert::same(self::lines($chart, 'rate'), ['' => '0.3,null,null,null,null,null']);
        Assert::same([$chart['from'], $chart['step'], $chart['steps'], $chart['partial']], [self::T0, 10, 6, false]);
    }

    public function testGauge(): void
    {
        $chart = self::chart([
            self::metric('gauge', Source::Otel, 1, 10, self::otel('', ['host' => 'a'])),
            self::metric('gauge', Source::Otel, 5, 20, self::otel('', ['host' => 'a'])),
            self::metric('gauge', Source::Otel, 15, 40, self::otel('', ['host' => 'b'])),
        ]);

        Assert::same(self::lines($chart, 'avg'), ['' => '15,40,null,null,null,null']);
        Assert::same(self::lines($chart, 'min'), ['' => '10,40,null,null,null,null']);
        Assert::same(self::lines($chart, 'max'), ['' => '20,40,null,null,null,null']);
        Assert::same(self::lines($chart, 'last'), ['' => '20,40,null,null,null,null']);
    }

    public function testUpDownCounterAddsUpItsSeriesAndChanges(): void
    {
        $levels = self::chart([
            self::metric('gauge', Source::Otel, 1, 3, self::otel('cumulative', ['pool' => 'a'])),
            self::metric('gauge', Source::Otel, 2, 4, self::otel('cumulative', ['pool' => 'b'])),
        ]);
        $changes = self::chart(\array_map(
            static fn(array $row): Metric => self::metric('gauge', Source::Otel, $row[0], $row[1], self::otel('delta')),
            [[-9000, 5], [-60, 2], [5, -3], [15, 1]],
        ));

        Assert::same(self::lines($levels, 'last'), ['' => '7,null,null,null,null,null']);
        Assert::same(self::lines($changes, 'last'), ['' => '4,5,null,null,null,null']);
    }

    #[DataSet([[[1, 5, 'a'], [1, 3, 'b'], [11, 1, 'a']], '', ['' => '8,9,null,null,null,null']], 'silent in a step')]
    #[DataSet([[[-9000, 5, 'a'], [1, 3, 'b']], '', ['' => '8,null,null,null,null,null']], 'silent since long before the period')]
    #[DataSet([[[-9000, 5, 'a'], [1, 3, 'b']], 'attr=pool:b', ['' => '3,null,null,null,null,null']], 'a filter leaves it out')]
    #[DataSet([[[-9000, 5, 'a'], [-9000, 1, 'b'], [1, 3, 'b'], [35, -2, 'b']], 'by=pool', ['b' => '4,null,null,2,null,null']], 'a split keeps the lines apart')]
    public function testUpDownCounterSeriesSilentWhileItsLevelStays(array $rows, string $query, array $want): void
    {
        $metrics = \array_map(
            static fn(array $row): Metric => self::metric('gauge', Source::Otel, $row[0], $row[1], self::otel('delta', ['pool' => $row[2]])),
            $rows,
        );

        Assert::same(self::lines(self::chart($metrics, $query), 'last'), $want);
    }

    public function testHistogramOfRunningTotals(): void
    {
        $chart = self::chart([
            self::histogram(5, -9000, 'cumulative', 1000, [50, 50, 0, 0]),
            // 10 more: all in (10, 20], 150 in total
            self::histogram(15, -9000, 'cumulative', 1150, [50, 60, 0, 0]),
            // Nothing measured, then one beyond the last bound
            self::histogram(25, -9000, 'cumulative', 1150, [50, 60, 0, 0]),
            self::histogram(35, -9000, 'cumulative', 1200, [50, 60, 0, 1]),
        ], 'buckets');

        Assert::same(self::lines($chart, 'increase'), ['' => '0,10,0,1,null,null']);
        Assert::same(self::lines($chart, 'avg'), ['' => 'null,15,null,50,null,null']);
        Assert::same(self::lines($chart, 'p50'), ['' => 'null,15,null,40,null,null']);
        Assert::same(self::lines($chart, 'p95'), ['' => 'null,19.5,null,40,null,null']);
        Assert::same(
            \json_encode($chart['series'][0]['buckets']),
            '{"bounds":[10,20,40],"counts":[[0,0,0,0],[0,10,0,0],[0,0,0,0],[0,0,0,1],null,null]}',
        );
    }

    public function testHistogramOfChangesOfTwoSeries(): void
    {
        $chart = self::chart([
            self::histogram(15, null, 'delta', 75, [0, 5, 0, 0]),
            self::histogram(16, null, 'delta', 75, [0, 5, 0, 0], ['host' => 'b']),
        ]);

        Assert::same(self::lines($chart, 'p95'), ['' => 'null,19.5,null,null,null,null']);
    }

    public function testSentryDistributionIsExact(): void
    {
        $chart = self::chart(\array_map(
            static fn(int $i): Metric => self::metric('distribution', Source::Sentry, 5, (float) $i, []),
            \range(1, 100),
        ), 'buckets');

        foreach (['p50' => '50', 'p95' => '95', 'p99' => '99', 'avg' => '50.5', 'increase' => '100'] as $stat => $want) {
            Assert::same(self::lines($chart, $stat), ['' => $want . ',null,null,null,null,null'], $stat);
        }
        Assert::same(\array_sum($chart['series'][0]['buckets']['counts'][0]), 100.0, 'The heatmap holds every measurement.');
    }

    public function testSummaryHasTheQuantilesItsSdkSent(): void
    {
        $summary = static fn(float $at, int $count, float $sum, array $quantiles, float $start): Metric => self::metric(
            'distribution',
            Source::Otel,
            $at,
            0,
            self::otel('cumulative', ['otel.count' => $count, 'otel.sum' => $sum, 'otel.quantiles' => $quantiles]),
            $start,
        );
        $first = $summary(5, 5, 10.0, ['0.5' => 1.5, '0.99' => 9.0], 1);

        $chart = self::chart([$first]);
        // A restart does not make two series of one
        $restarted = self::chart([$first, $summary(25, 2, 4.0, ['0.5' => 2.5], 20)]);

        Assert::same(self::lines($chart, 'p50'), ['' => '1.5,null,null,null,null,null']);
        Assert::same(self::lines($chart, 'p95'), ['' => 'null,null,null,null,null,null']);
        Assert::same(self::lines($chart, 'avg'), ['' => '2,null,null,null,null,null']);
        Assert::same(self::lines($restarted, 'p50'), ['' => '1.5,null,2.5,null,null,null']);
    }

    public function testExponentialHistogramSinceAnEarlierTotal(): void
    {
        // Scale 1: bucket i is (√2^i, √2^(i+1)]. Two buckets merge into one of scale 0.
        $prev = new Histogram(count: 3, exponential: true, scale: 1, positive: [2 => 1.0, 3 => 2.0]);
        $now = new Histogram(count: 9, exponential: true, scale: 0, positive: [1 => 4.0, 5 => 4.0], negative: [-1 => 1.0]);

        $d = $now->since($prev);
        $spread = new Spread();
        $d === null or $spread->add($d);

        Assert::notNull($d);
        Assert::same([$d->count, $d->positive, $d->negative], [6.0, [1 => 1.0, 5 => 4.0], [-1 => 1.0]]);
        Assert::same($spread->quantiles([0.5, 1.0]), [40.0, 64.0]);
        Assert::null($prev->since($now), 'A smaller count continues the larger one.');
        Assert::same((new Spread())->quantiles([0.5]), [null]);
    }

    public function testStepFollowsTheExportsAndKeepsTo1440Steps(): void
    {
        $metrics = \array_map(
            static fn(int $at): Metric => self::metric('counter', Source::Otel, $at, $at, self::otel('cumulative'), -1),
            \range(0, 3540, 60),
        );
        $hour = new Query(self::T0, self::T0 + 3600);

        $chart = Charts::series($metrics, $hour)[0];
        $narrow = Charts::series($metrics, new Query(self::T0, self::T0 + 3600, step: 1))[0];

        Assert::same([$chart['step'], $chart['steps']], [120, 30], 'Exports every minute: two a step at least.');
        Assert::same($narrow['step'], 5, 'At most 1440 steps.');
        Assert::same(Charts::series($metrics, new Query(self::T0 + 3, self::T0 + 3605))[0]['partial'], true);
    }

    public function testExemplarsAreTheMeasurementsOfTheirTraces(): void
    {
        $trace = '30313233343536373839616263646566';
        // A running total repeats its exemplars with every export
        $exported = static fn(float $at): Metric => new Metric(
            id: 'm' . $at,
            project: 'default',
            name: 'm',
            type: 'distribution',
            value: 4.5,
            time: self::T0 + $at,
            source: Source::Otel,
            traceId: $trace,
            service: 'shop',
            attributes: self::otel('cumulative', ['otel.count' => 2, 'otel.sum' => 9.0]),
            start: self::T0,
            exemplars: [['time' => self::T0 + 4.0, 'value' => 7.0, 'trace_id' => $trace, 'span_id' => '3031323334353637']],
        );
        $sentry = new Metric('s', 'default', 'm', 'counter', 2, self::T0 + 25, Source::Sentry, traceId: $trace, spanId: 'aa', service: 'shop');

        $otel = self::chart([$exported(5), $exported(15)])['exemplars'];
        $single = self::chart([$sentry])['exemplars'];

        Assert::same($otel, [['t' => self::T0 + 4, 'value' => 7.0, 'trace_id' => $trace, 'span_id' => '3031323334353637', 'label' => '']]);
        Assert::same($single, [['t' => self::T0 + 25, 'value' => 2.0, 'trace_id' => $trace, 'span_id' => 'aa', 'label' => '']]);
    }

    public function testFirstStepOfAWidenedStepHasTheTotalBeforeIt(): void
    {
        // Exports every 15 minutes widen the step to 30: the grid starts before the period and its total
        $start = self::T0 - self::T0 % 1800;
        $metrics = \array_map(
            static fn(int $i): Metric => self::metric('counter', Source::Otel, (float) ($start - self::T0 + $i * 900), 100.0 + 10 * $i, self::otel('cumulative')),
            \range(0, 6),
        );

        $chart = Charts::series($metrics, new Query($start + 1200, $start + 4800))[0];

        Assert::same([$chart['from'], $chart['step']], [$start, 1800]);
        Assert::same(self::lines($chart, 'increase'), ['' => '10,20,20']);
    }

    public function testNamesHaveTracesOnlyWhenAChartCanMarkOne(): void
    {
        $otel = static fn(string $name, array $exemplars): Metric => new Metric(
            id: $name,
            project: 'default',
            name: $name,
            type: 'counter',
            value: 1,
            time: self::T0,
            source: Source::Otel,
            // The trace of an exemplar without a span: no exemplar for a chart
            traceId: '30313233343536373839616263646566',
            attributes: self::otel('delta'),
            exemplars: $exemplars,
        );

        $names = Charts::names([
            $otel('marked', [['time' => self::T0 + 0.0, 'value' => 1.0, 'trace_id' => '30313233343536373839616263646566', 'span_id' => '3031323334353637']]),
            $otel('unmarked', []),
        ]);

        Assert::same(\array_column($names, 'has_traces', 'name'), ['marked' => true, 'unmarked' => false]);
    }

    public function testNamesTellWhatAChartCanBeSplitBy(): void
    {
        $metrics = [
            self::metric('counter', Source::Otel, 5, 10, self::otel('cumulative', ['status' => 'ok'])),
            self::metric('counter', Source::Otel, 15, 12, self::otel('cumulative', ['status' => 'ok'])),
            self::metric('counter', Source::Otel, 10, 1, self::otel('cumulative', ['status' => 'error'])),
            self::metric('distribution', Source::Sentry, 20, 7, []),
        ];

        $names = Charts::names($metrics);

        Assert::count($names, 2);
        Assert::same(\json_decode((string) \json_encode($names[0]), true), [
            'name' => 'm',
            'type' => 'counter',
            'unit' => '',
            'source' => 'otel',
            'services' => ['shop'],
            'points' => 3,
            'series' => 2,
            'last_value' => 12,
            'last_ts' => '2026-12-23T10:00:15.000000Z',
            'temporality' => 'cumulative',
            'has_buckets' => false,
            'has_traces' => false,
            'attributes' => ['status' => ['error', 'ok']],
        ]);
        Assert::same([$names[1]['type'], $names[1]['points'], $names[1]['has_buckets']], ['distribution', 1, true]);
    }

    /**
     * @param list<Metric> $metrics
     * @param string $query `by=...`, `limit=...`, `step=...`, `attr=key:value`, `buckets`, joined by `&`.
     * @return array<string, mixed>
     */
    private static function chart(array $metrics, string $query = ''): array
    {
        $options = ['step' => 10, 'by' => '', 'limit' => 8, 'attributes' => [], 'buckets' => false];
        foreach (\array_filter(\explode('&', $query)) as $part) {
            [$key, $value] = \explode('=', $part, 2) + [1 => ''];
            match ($key) {
                'step' => $options['step'] = (int) $value,
                'by' => $options['by'] = $value,
                'limit' => $options['limit'] = (int) $value,
                'attr' => $options['attributes'][\explode(':', $value)[0]] = \explode(':', $value)[1],
                'buckets' => $options['buckets'] = true,
            };
        }

        $charts = Charts::series($metrics, new Query(self::T0, self::T0 + 60, ...$options));
        Assert::count($charts, 1);

        return $charts[0];
    }

    /**
     * The numbers of a stat by label, as text; the summed-up rest is `(other)`.
     *
     * @return array<string, string>
     */
    private static function lines(array $chart, string $stat): array
    {
        $out = [];
        foreach ($chart['series'] as $line) {
            $out[$line['other'] ? '(other)' : $line['label']] = \implode(',', \array_map(
                static fn(?float $v): string => match (true) {
                    $v === null => 'null',
                    $v == (int) $v => (string) (int) $v,
                    default => (string) \round($v, 10),
                },
                $line[$stat],
            ));
        }

        return $out;
    }

    private static function metric(string $type, Source $source, float $at, float $value, array $attributes, ?float $start = null): Metric
    {
        static $id = 0;

        return new Metric(
            id: 'm' . ++$id,
            project: 'default',
            name: 'm',
            type: $type,
            value: $value,
            time: self::T0 + $at,
            source: $source,
            service: 'shop',
            attributes: $attributes,
            start: $start === null ? null : self::T0 + $start,
        );
    }

    /**
     * @param list<int> $counts
     */
    private static function histogram(float $at, ?float $start, string $temporality, float $sum, array $counts, array $attributes = []): Metric
    {
        return self::metric('distribution', Source::Otel, $at, 0, self::otel($temporality, $attributes + [
            'otel.count' => \array_sum($counts),
            'otel.sum' => $sum,
            'otel.bucket_bounds' => [10.0, 20.0, 40.0],
            'otel.bucket_counts' => $counts,
        ]), $start);
    }

    private static function otel(string $temporality, array $attributes = []): array
    {
        $out = $attributes + ['otel.resource' => ['service.name' => 'shop']];
        $temporality === '' or $out['otel.temporality'] = $temporality;

        return $out;
    }
}
