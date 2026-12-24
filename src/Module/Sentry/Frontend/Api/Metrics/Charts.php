<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Module\Sentry\Frontend\Api\Json;
use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Source;

/**
 * The Metrics page of the UI: the metrics of a period, and the lines of their charts, as buggregator/server
 * computes them.
 *
 * A chart shows one metric: a name, a type, a unit and a source. Counters come as increases, not as the
 * running totals OpenTelemetry sends by default: what a step added is computed per series, so a restart of
 * the process gives no negative value, and the first total of a series whose past is unknown adds nothing.
 *
 * @internal
 */
final class Charts
{
    /** How far before the period points are read, seconds */
    public const LOOKBACK = 900;

    private const MAX_LABEL_VALUES = 50;
    private const MAX_EXEMPLARS = 100;
    private const MAX_RESTARTS = 100;

    /**
     * One entry per name, type, unit and source, with what its chart can be split by.
     *
     * @param iterable<Metric> $metrics Of the period.
     * @return list<array<string, mixed>>
     */
    public static function names(iterable $metrics): array
    {
        /** @var array<string, array{id: array{string, string, string, string}, services: array<string, true>, temporalities: array<string, true>, series: array<string, true>, attributes: array<string, array<string, true>>, points: int, traced: int, last: float, value: float, buckets: bool}> $entries */
        $entries = [];
        foreach ($metrics as $metric) {
            if ($metric->time === null) {
                continue;
            }
            $id = self::id($metric);
            $key = self::key($id);
            $entries[$key] ??= [
                'id' => $id,
                'services' => [],
                'temporalities' => [],
                'series' => [],
                'attributes' => [],
                'points' => 0,
                'traced' => 0,
                'last' => -\INF,
                'value' => 0.0,
                'buckets' => false,
            ];
            $entry = &$entries[$key];
            $series = Series::of($metric);
            $service = (string) $metric->service;
            ++$entry['points'];
            // A chart marks the exemplars of an OpenTelemetry point, the trace of a Sentry one
            ($metric->source === Source::Otel ? $metric->exemplars !== [] : $metric->traceId !== null)
                and ++$entry['traced'];
            $service === '' or $entry['services'][$service] = true;
            $series->temporality === '' or $entry['temporalities'][$series->temporality] = true;
            $entry['series'][$service . "\0" . $series->id] = true;
            $entry['buckets'] = $entry['buckets'] || $series->buckets
                || $metric->type === 'distribution' && $metric->source !== Source::Otel;
            foreach (\array_keys($series->attributes) as $attribute) {
                $entry['attributes'][(string) $attribute][$series->label((string) $attribute)] = true;
            }
            if ($metric->time >= $entry['last']) {
                $entry['last'] = $metric->time;
                $entry['value'] = $metric->value;
            }
            unset($entry);
        }

        \uasort($entries, static fn(array $a, array $b): int => self::compare($a['id'], $b['id']));

        return \array_values(\array_map(static function (array $entry): array {
            $attributes = [];
            foreach ($entry['attributes'] as $attribute => $values) {
                $values = self::sortedKeys($values);
                $attributes[$attribute] = \array_slice($values, 0, self::MAX_LABEL_VALUES);
            }
            [$name, $type, $unit, $source] = $entry['id'];

            return [
                'name' => $name,
                'type' => $type,
                'unit' => $unit,
                'source' => $source,
                'services' => self::sortedKeys($entry['services']),
                'points' => $entry['points'],
                'series' => \count($entry['series']),
                'last_value' => $entry['value'],
                'last_ts' => Json::time($entry['last']),
                'temporality' => \count($entry['temporalities']) === 1 ? \array_key_first($entry['temporalities']) : '',
                'has_buckets' => $entry['buckets'],
                'has_traces' => $entry['traced'] > 0,
                'attributes' => (object) $attributes,
            ];
        }, $entries));
    }

    /**
     * The chart of every metric that has points: per metric its lines.
     *
     * @param iterable<Metric> $metrics Every point of the asked metrics, of any time: the points before the
     *        period give the running totals and the levels the period starts from.
     * @return list<array<string, mixed>>
     */
    public static function series(iterable $metrics, Query $query): array
    {
        $recent = $query->lower();
        $upper = \floor($query->to) + 1.0;

        /** @var array<string, array{id: array{string, string, string, string}, streams: array<string, Stream>, recent: bool}> $charts */
        $charts = [];
        foreach ($metrics as $metric) {
            $time = $metric->time;
            if ($time === null || $time >= $upper) {
                continue;
            }

            $id = self::id($metric);
            $key = self::key($id);
            $charts[$key] ??= ['id' => $id, 'streams' => [], 'recent' => false];
            // A metric without points about the period is left out; older points give the totals and levels before
            $time >= $recent and $charts[$key]['recent'] = true;
            self::stream($charts[$key]['streams'], $metric)->points[] = $metric;
        }

        $charts = \array_filter($charts, static fn(array $chart): bool => $chart['recent']);
        \uasort($charts, static fn(array $a, array $b): int => self::compare($a['id'], $b['id']));

        return \array_values(\array_map(
            static fn(array $chart): array => self::chart($chart['id'], $chart['streams'], $query),
            $charts,
        ));
    }

    /**
     * @param array{string, string, string, string} $id
     * @param array<string, Stream> $streams Of the points before the end of the period.
     * @return array<string, mixed>
     */
    private static function chart(array $id, array $streams, Query $query): array
    {
        [$name, $type, $unit, $source] = $id;
        // Two exports a step at least: with fewer, the jitter of the export puts none in one step and two in the next
        $step = $query->step ?? Grid::stepFor(\max(
            ($query->to - $query->from) / (float) Grid::TARGET_STEPS,
            2.0 * self::interval($source, $streams, $query->lower()),
        ));
        $grid = Grid::of($query->from, $query->to, $step);

        // The total before the first step tells what that step added; the steps are known only now
        $lower = \min($query->lower(), (float) ($grid->from - $grid->step - self::LOOKBACK));
        /** @var list<array{t: int, value: float, trace_id: string, span_id: string, label: string, at: float}> $exemplars */
        $exemplars = [];
        foreach ($streams as $key => $stream) {
            $changes = $type === 'gauge' && $stream->series->temporality === 'delta';
            $kept = [];
            foreach ($stream->points as $point) {
                if ((float) $point->time >= $lower) {
                    $kept[] = $point;
                } elseif ($changes) {
                    // The level of an up-down counter sent as changes is the sum of all the changes before
                    $stream->base += $point->value;
                }
            }
            $stream->points = $kept;
            if ($kept === [] && !$changes) {
                unset($streams[$key]);
                continue;
            }
            if (!$query->matches($stream->series)) {
                continue;
            }
            $label = $query->label($stream);
            foreach ($kept as $point) {
                // OpenTelemetry sends single measurements with the point; a Sentry metric is one measurement
                $measurements = $source === Source::Otel->value
                    ? $point->exemplars
                    : ($point->traceId === null ? [] : [[
                        'time' => (float) $point->time,
                        'value' => $point->value,
                        'trace_id' => $point->traceId,
                        'span_id' => (string) $point->spanId,
                    ]]);
                foreach ($measurements as $measurement) {
                    $exemplars[] = [
                        't' => (int) \floor($measurement['time']),
                        'value' => $measurement['value'],
                        'trace_id' => $measurement['trace_id'],
                        'span_id' => $measurement['span_id'],
                        'label' => $label,
                        'at' => $measurement['time'],
                    ];
                }
            }
        }

        /** @var list<Stream> $active */
        $active = [];
        /** @var list<Stream> $quiet Nothing in the period, only a level from before */
        $quiet = [];
        /** @var array<string, float> $seen When each process reported first */
        $seen = [];
        foreach ($streams as $stream) {
            if ($stream->points === []) {
                $quiet[] = $stream;
                continue;
            }
            \usort($stream->points, static fn(Metric $a, Metric $b): int => $a->time <=> $b->time);
            $active[] = $stream;
            $first = $stream->first();
            foreach ([$stream->sameProcess(), $stream->sameProcess() . "\0" . $stream->startKey()] as $key) {
                $seen[$key] = \min($seen[$key] ?? \INF, $first);
            }
        }
        \usort($active, static fn(Stream $a, Stream $b): int => $a->first() <=> $b->first()
            ?: \strcmp($a->sameSeries() . $a->startKey(), $b->sameSeries() . $b->startKey()));

        /** @var array<string, Line> $lines */
        $lines = [];
        /** @var array<string, list<array{float, float}>> $restarts The gaps the restarts of each process lie in */
        $restarts = [];
        /** @var array<string, float> $lastSeen */
        $lastSeen = [];
        /** @var list<float>|null $bounds */
        $bounds = null;
        $sharedBounds = true;
        foreach ($active as $stream) {
            if (!$query->matches($stream->series)) {
                continue;
            }
            $label = $query->label($stream);
            $line = $lines[$label] ??= new Line($label);
            $line->series[$stream->sameSeries()] = true;
            if ($type === 'gauge') {
                $line->addGauge($stream, $grid);
                continue;
            }

            // The same series under a later start: its process was restarted
            $last = $lastSeen[$stream->sameSeries()] ?? null;
            if ($last !== null && $stream->start !== null && $stream->start > $last && $grid->index($stream->first()) !== null) {
                $restarts[$stream->sameProcess()][] = [$last, $stream->first()];
            }
            $lastSeen[$stream->sameSeries()] = \max($last ?? -\INF, $stream->last());

            self::increases(
                $type,
                $source,
                $stream,
                $seen,
                static function (Metric $point, Histogram $d, array $quantiles, ?float $before) use (
                    $grid,
                    $line,
                    $stream,
                    $type,
                    $source,
                    &$restarts,
                    &$bounds,
                    &$sharedBounds,
                ): void {
                    $time = (float) $point->time;
                    $i = $grid->index($time);
                    if ($i === null) {
                        return;
                    }
                    $before === null or $restarts[$stream->sameProcess()][] = [$before, $time];
                    $cell = $line->cell($i);
                    ++$cell->points;
                    $cell->count += $d->count;
                    $cell->sum += $d->sum;
                    $cell->noSum = $cell->noSum || $d->count > 0 && !$d->hasSum;
                    $cell->quantiles = $quantiles;
                    $line->weight += $d->count;
                    if ($type !== 'distribution' || $d->count == 0) {
                        return;
                    }
                    $cell->values ??= new Spread();
                    if ($source !== Source::Otel->value) {
                        $cell->values->addValue($point->value, $d->count);
                        $sharedBounds = false;
                        return;
                    }
                    $cell->values->add($d);
                    $own = $d->bounds === [] ? null : $d->bounds;
                    if ($d->exponential || ($bounds !== null && $bounds !== $own)) {
                        $sharedBounds = false;
                    }
                    $bounds = $own;
                },
            );
        }

        foreach ($quiet as $stream) {
            $line = $lines[$query->label($stream)] ?? null;
            $line !== null && $query->matches($stream->series) and $line->addGauge($stream, $grid);
        }

        foreach ($lines as $line) {
            $line->finishGauge($grid);
        }
        $sorted = \array_values($lines);
        \usort($sorted, static fn(Line $a, Line $b): int => $b->weight <=> $a->weight ?: \strcmp($a->label, $b->label));
        $total = \count($sorted);
        if ($total > $query->limit) {
            $rest = \array_slice($sorted, $query->limit);
            $sorted = \array_slice($sorted, 0, $query->limit);
            $type === 'counter' and $sorted[] = Line::sum($rest);
        }
        /** @var array<string, true> $shown */
        $shown = [];
        foreach ($sorted as $line) {
            $line->other or $shown[$line->label] = true;
        }

        if ($query->buckets && $type === 'distribution' && !$sharedBounds) {
            $spreads = [];
            foreach ($sorted as $line) {
                foreach ($line->cells as $cell) {
                    $cell->values === null or $spreads[] = $cell->values;
                }
            }
            $bounds = Spread::heatmapBounds($spreads);
        }
        $bounds ??= [];

        $series = [];
        foreach ($sorted as $line) {
            $out = $line->stats($type, $grid);
            if ($query->buckets && $type === 'distribution') {
                $counts = \array_fill(0, $grid->steps, null);
                foreach ($line->cells as $i => $cell) {
                    $counts[$i] = ($cell->values ?? new Spread())->into($bounds);
                }
                $out['buckets'] = ['bounds' => $bounds, 'counts' => $counts];
            }
            $series[] = $out;
        }

        return [
            'name' => $name,
            'type' => $type,
            'unit' => $unit,
            'source' => $source,
            'from' => $grid->from,
            'step' => $grid->step,
            'steps' => $grid->steps,
            'partial' => $grid->partial,
            'by' => $query->by,
            'series_total' => $total,
            'series' => $series,
            'resets' => self::restartTimes($restarts),
            'exemplars' => self::exemplars($exemplars, $grid, $shown),
        ];
    }

    /**
     * Calls the callback with what each point of a stream added to its series.
     *
     * A running total is compared with the point before. A total that went down was restarted and counts from
     * zero, and so does the first point of a stream known to be new. Otherwise the first total has an unknown
     * past and adds nothing, so a chart does not open with a spike. For a point that follows a restart the
     * callback gets the time of the point before it.
     *
     * @param array<string, float> $seen
     * @param \Closure(Metric, Histogram, array<string, float>, float|null): void $add
     */
    private static function increases(string $type, string $source, Stream $stream, array $seen, \Closure $add): void
    {
        $read = static function (Metric $point) use ($type, $source): array {
            if ($type === 'distribution' && $source === Source::Otel->value) {
                $histogram = Histogram::fromAttributes($point->attributes);
                if ($histogram !== null) {
                    return $histogram;
                }
            }

            return [
                $type === 'counter'
                    ? new Histogram(count: $point->value, sum: $point->value)
                    : new Histogram(count: 1.0, sum: $point->value),
                [],
            ];
        };

        if (!$stream->runningTotal($source)) {
            foreach ($stream->points as $point) {
                [$d, $quantiles] = $read($point);
                $add($point, $d, $quantiles, null);
            }
            return;
        }

        $prev = null;
        $previous = null;
        foreach ($stream->points as $point) {
            [$now, $quantiles] = $read($point);
            if ($prev === null) {
                $add($point, self::fresh($stream, $seen) ? $now : new Histogram(hasSum: false), $quantiles, null);
            } else {
                $d = $now->since($prev);
                $add($point, $d ?? $now, $quantiles, $d === null ? $previous : null);
            }
            $prev = $now;
            $previous = (float) $point->time;
        }
    }

    /**
     * Whether the first total of a stream was counted whole while Trap listened: the process has just started,
     * or started after its name was first seen, or already reported other series.
     *
     * @param array<string, float> $seen
     */
    private static function fresh(Stream $stream, array $seen): bool
    {
        $at = $stream->first();
        $start = $stream->start;
        if ($start !== null && ($at - $start <= 120 || $start > ($seen[$stream->sameProcess()] ?? \INF))) {
            return true;
        }

        return $at - ($seen[$stream->sameProcess() . "\0" . $stream->startKey()] ?? $at) >= 1;
    }

    /**
     * How often the points of a metric arrive, the median, in seconds; 0 when unknown or sent only when
     * something happens.
     *
     * @param array<string, Stream> $streams
     * @param float $lower Unix seconds of the first point counted.
     */
    private static function interval(string $source, array $streams, float $lower): float
    {
        if ($source !== Source::Otel->value) {
            return 0.0;
        }

        $gaps = [];
        foreach ($streams as $stream) {
            $times = [];
            foreach ($stream->points as $point) {
                (float) $point->time >= $lower and $times[] = (float) $point->time;
            }
            \sort($times);
            for ($i = 1, $n = \count($times); $i < $n; ++$i) {
                $gap = $times[$i] - $times[$i - 1];
                $gap > 0 and $gaps[] = $gap;
            }
        }
        if ($gaps === []) {
            return 0.0;
        }
        \sort($gaps);

        // The clock of an export is never exact: 15.002 s is 15 s
        return \round($gaps[\intdiv(\count($gaps), 2)] * 10.0) / 10.0;
    }

    /**
     * One time per restart: a process restarts all its series at once, but a rare one shows it only with its
     * next point. The newest ones.
     *
     * @param array<string, list<array{float, float}>> $restarts
     * @return list<int>
     */
    private static function restartTimes(array $restarts): array
    {
        $out = [];
        foreach ($restarts as $gaps) {
            \usort($gaps, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
            $last = null;
            foreach ($gaps as [$before, $at]) {
                if ($last === null || $before >= $last) {
                    $last = $at;
                    $out[] = (int) \floor($last);
                }
            }
        }
        $out = \array_values(\array_unique($out));
        \sort($out);

        return \array_slice($out, -self::MAX_RESTARTS);
    }

    /**
     * Single measurements with their trace in the period, of the lines shown, newest first.
     *
     * @param list<array{t: int, value: float, trace_id: string, span_id: string, label: string, at: float}> $exemplars
     * @param array<string, true> $shown
     * @return list<array{t: int, value: float, trace_id: string, span_id: string, label: string}>
     */
    private static function exemplars(array $exemplars, Grid $grid, array $shown): array
    {
        \usort($exemplars, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
        $out = [];
        $seen = [];
        foreach ($exemplars as $exemplar) {
            $key = \serialize($exemplar);
            if (\count($out) >= self::MAX_EXEMPLARS || isset($seen[$key]) || !isset($shown[$exemplar['label']])
                || $grid->index($exemplar['at']) === null
            ) {
                continue;
            }
            $seen[$key] = true;
            unset($exemplar['at']);
            $out[] = $exemplar;
        }

        return $out;
    }

    /**
     * @param array<string, Stream> $streams
     */
    private static function stream(array &$streams, Metric $metric): Stream
    {
        $series = Series::of($metric);
        $service = (string) $metric->service;
        $begin = $metric->start;
        $key = $metric->project . "\0" . $service . "\0" . $series->id . "\0" . ($begin === null ? '' : \sprintf('%.6F', $begin));

        return $streams[$key] ??= new Stream($series, $service, $metric->project, $begin);
    }

    /**
     * @return array{string, string, string, string} Name, type, unit, source.
     */
    private static function id(Metric $metric): array
    {
        return [$metric->name, $metric->type, $metric->unit, $metric->source->value];
    }

    /**
     * @param array{string, string, string, string} $id
     */
    private static function key(array $id): string
    {
        return \implode("\0", $id);
    }

    /**
     * @param array{string, string, string, string} $a
     * @param array{string, string, string, string} $b
     */
    private static function compare(array $a, array $b): int
    {
        foreach ($a as $i => $part) {
            $order = \strcmp($part, $b[$i]);
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    /**
     * @param array<array-key, true> $set
     * @return list<string>
     */
    private static function sortedKeys(array $set): array
    {
        $keys = \array_map(\strval(...), \array_keys($set));
        \sort($keys, \SORT_STRING);

        return $keys;
    }
}
