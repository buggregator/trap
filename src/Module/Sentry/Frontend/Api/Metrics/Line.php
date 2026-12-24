<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

/**
 * One line of a chart: the series with one value of the split.
 *
 * @internal
 */
final class Line
{
    /** @var array<int, Cell> The steps that have points: a split by a user ID makes many lines of few points */
    public array $cells = [];

    /** @var array<string, true> */
    public array $series = [];

    public float $weight = 0.0;

    /** @var array<int, Cell>|null Up-down counters add up over their series, plain gauges do not */
    private ?array $added = null;

    /** @var list<Stream> Up-down counters sent as changes */
    private array $levels = [];

    public function __construct(
        public readonly string $label,
        public readonly bool $other = false,
    ) {}

    /**
     * The lines beyond the limit, summed up.
     *
     * @param list<self> $lines
     */
    public static function sum(array $lines): self
    {
        $out = new self('', true);
        foreach ($lines as $line) {
            foreach ($line->cells as $i => $cell) {
                $sum = $out->cell($i);
                $sum->points += $cell->points;
                $sum->count += $cell->count;
            }
        }

        return $out;
    }

    public function cell(int $i): Cell
    {
        return $this->cells[$i] ??= new Cell();
    }

    public function addGauge(Stream $stream, Grid $grid): void
    {
        if ($stream->series->temporality === 'delta') {
            $this->levels[] = $stream;
            return;
        }

        $adds = $stream->series->temporality !== '';
        /** @var array<int, Cell> $cells */
        $cells = [];
        foreach ($stream->points as $point) {
            $i = $grid->index((float) $point->time);
            if ($i === null) {
                continue;
            }
            $cell = $adds ? ($cells[$i] ??= new Cell()) : $this->cell($i);
            $cell->gauge((float) $point->time, $point->value);
        }
        $adds and $this->addLevels($cells);
    }

    /**
     * Adds the up-down counters sent as changes. A series is silent while nothing changes, so it keeps its
     * level in every step of the line.
     */
    public function finishGauge(Grid $grid): void
    {
        if ($this->levels !== []) {
            /** @var array<int, true> $steps */
            $steps = [];
            foreach (\array_keys($this->added ?? []) as $i) {
                $steps[$i] = true;
            }
            foreach ($this->levels as $stream) {
                foreach ($stream->points as $point) {
                    $i = $grid->index((float) $point->time);
                    $i === null or $steps[$i] = true;
                }
            }
            $order = \array_keys($steps);
            \sort($order);
            foreach ($this->levels as $stream) {
                /** @var array<int, Cell> $cells */
                $cells = [];
                $level = $stream->base;
                $next = 0;
                $count = \count($stream->points);
                foreach ($order as $i) {
                    $end = (float) $grid->start($i);
                    for (; $next < $count && (float) $stream->points[$next]->time < $end; ++$next) {
                        $level += $stream->points[$next]->value;
                    }
                    for (; $next < $count; ++$next) {
                        $point = $stream->points[$next];
                        if ($grid->index((float) $point->time) !== $i) {
                            break;
                        }
                        $level += $point->value;
                        ($cells[$i] ??= new Cell())->gauge((float) $point->time, $level);
                    }
                    isset($cells[$i]) or ($cells[$i] = new Cell())->gauge($end, $level);
                }
                $this->addLevels($cells);
            }
        }

        $this->added === null or $this->cells = $this->added;
        if ($this->weight != 0) {
            return;
        }
        foreach ($this->cells as $cell) {
            $this->weight = \max($this->weight, \abs($cell->highest), \abs($cell->lowest));
        }
    }

    /**
     * The values of the line per step; null for a step without points.
     *
     * @param 'counter'|'gauge'|'distribution'|string $type
     * @return array<string, mixed>
     */
    public function stats(string $type, Grid $grid): array
    {
        $names = match ($type) {
            'gauge' => ['avg', 'min', 'max', 'last'],
            'distribution' => ['increase', 'rate', 'avg', 'p50', 'p95', 'p99'],
            default => ['increase', 'rate'],
        };
        /** @var array<string, list<float|null>> $values */
        $values = \array_fill_keys($names, \array_fill(0, $grid->steps, null));

        foreach ($this->cells as $i => $cell) {
            if ($type === 'gauge') {
                $values['avg'][$i] = $cell->sum / (float) $cell->points;
                $values['min'][$i] = $cell->lowest;
                $values['max'][$i] = $cell->highest;
                $values['last'][$i] = $cell->last;
                continue;
            }
            $values['increase'][$i] = $cell->count;
            $values['rate'][$i] = $cell->count / (float) $grid->step;
            if ($type !== 'distribution' || $cell->count == 0) {
                continue;
            }
            $cell->noSum or $values['avg'][$i] = $cell->sum / $cell->count;
            if ($cell->values !== null && !$cell->values->isEmpty()) {
                $quantiles = $cell->values->quantiles([0.5, 0.95, 0.99]);
                $values['p50'][$i] = $quantiles[0] ?? null;
                $values['p95'][$i] = $quantiles[1] ?? null;
                $values['p99'][$i] = $quantiles[2] ?? null;
            } elseif (\count($this->series) === 1) {
                // The quantiles of a Summary cannot be merged over series
                foreach (['p50' => '0.5', 'p95' => '0.95', 'p99' => '0.99'] as $name => $share) {
                    isset($cell->quantiles[$share]) and $values[$name][$i] = $cell->quantiles[$share];
                }
            }
        }

        return ['label' => $this->label, 'other' => $this->other] + $values;
    }

    /**
     * Adds one series of an up-down counter to the line.
     *
     * @param array<int, Cell> $cells
     */
    private function addLevels(array $cells): void
    {
        $this->added ??= [];
        foreach ($cells as $i => $cell) {
            $sum = $this->added[$i] ??= new Cell();
            $sum->sum += $cell->sum / (float) $cell->points;
            $sum->lowest += $cell->lowest;
            $sum->highest += $cell->highest;
            $sum->last += $cell->last;
            $sum->points = 1;
        }
    }
}
