<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

/**
 * Measurements counted by interval `(lo, hi]`; `lo == hi` is a single value. The intervals may overlap: series
 * with other bounds or scales add up in one spread.
 *
 * @internal
 */
final class Spread
{
    private const HEATMAP_BUCKETS = 20;

    /** @var array<string, array{float, float, float}> lo, hi and the count, by the interval */
    private array $intervals = [];

    /**
     * The bounds a heatmap of the spreads is drawn with when the points do not share their own: equal steps,
     * or equal ratios when the values span orders of magnitude.
     *
     * @param list<self> $spreads
     * @return list<float>
     */
    public static function heatmapBounds(array $spreads): array
    {
        $lowest = \INF;
        $highest = -\INF;
        foreach ($spreads as $spread) {
            foreach ($spread->intervals as [$lo, $hi]) {
                [$lo, $hi] = self::closed($lo, $hi);
                $lowest = \min($lowest, $lo);
                $highest = \max($highest, $hi);
            }
        }
        if ($lowest > $highest) {
            return [];
        }
        if ($lowest == $highest) {
            return [$lowest];
        }

        $out = [];
        for ($i = 0; $i < self::HEATMAP_BUCKETS; ++$i) {
            $share = (float) ($i + 1) / (float) self::HEATMAP_BUCKETS;
            $out[] = match (true) {
                $i === self::HEATMAP_BUCKETS - 1 => $highest,
                $lowest > 0 && $highest / $lowest > 50 => $lowest * ($highest / $lowest) ** $share,
                default => $lowest + ($highest - $lowest) * $share,
            };
        }

        return $out;
    }

    public function isEmpty(): bool
    {
        return $this->intervals === [];
    }

    public function addValue(float $value, float $count): void
    {
        $this->addInterval($value, $value, $count);
    }

    public function add(Histogram $h): void
    {
        foreach ($h->buckets as $i => $n) {
            if ($n == 0) {
                continue;
            }
            $this->addInterval($i > 0 ? $h->bounds[$i - 1] : -\INF, $h->bounds[$i] ?? \INF, $n);
        }

        if (!$h->exponential) {
            return;
        }

        $h->zero > 0 and $this->addInterval(0.0, 0.0, $h->zero);
        $edge = static fn(int $i): float => \min(2 ** ($i * 2 ** -$h->scale), \PHP_FLOAT_MAX);
        foreach ($h->positive as $i => $n) {
            $this->addInterval($edge($i), $edge($i + 1), $n);
        }
        foreach ($h->negative as $i => $n) {
            $this->addInterval(-$edge($i + 1), -$edge($i), $n);
        }
    }

    /**
     * The values below which the shares (ascending) of the measurements lie, taking the measurements of a
     * bucket as evenly spread over it.
     *
     * @param list<float> $shares
     * @return list<float|null> Null when nothing was measured.
     */
    public function quantiles(array $shares): array
    {
        $out = \array_fill(0, \count($shares), null);
        /** @var array<string, float> $single Measurements at an edge */
        $single = [];
        /** @var array<string, float> $density Change of measurements per unit at an edge */
        $density = [];
        /** @var array<string, float> $edges */
        $edges = [];
        $total = 0.0;
        foreach ($this->intervals as [$lo, $hi, $n]) {
            [$lo, $hi] = self::closed($lo, $hi);
            $total += $n;
            if ($lo == $hi) {
                $single[self::key($lo)] = ($single[self::key($lo)] ?? 0.0) + $n;
                $edges[self::key($lo)] = $lo;
                continue;
            }
            $density[self::key($lo)] = ($density[self::key($lo)] ?? 0.0) + $n / ($hi - $lo);
            $density[self::key($hi)] = ($density[self::key($hi)] ?? 0.0) - $n / ($hi - $lo);
            $edges[self::key($lo)] = $lo;
            $edges[self::key($hi)] = $hi;
        }
        if ($total == 0) {
            return $out;
        }

        \sort($edges);
        $seen = $slope = 0.0;
        $next = 0;
        // The sums are rounded
        $slack = 1e-9;
        $count = \count($shares);
        foreach ($edges as $i => $x) {
            $seen += $single[self::key($x)] ?? 0.0;
            for (; $next < $count && $seen + $slack * $total >= $shares[$next] * $total; ++$next) {
                $out[$next] = $x;
            }
            $slope += $density[self::key($x)] ?? 0.0;
            if ($i + 1 === \count($edges)) {
                break;
            }
            $width = $edges[$i + 1] - $x;
            $inside = \max($slope, 0.0) * $width;
            for (; $next < $count && $inside > 0 && $seen + $inside >= $shares[$next] * $total; ++$next) {
                $out[$next] = $x + ($shares[$next] * $total - $seen) / $inside * $width;
            }
            $seen += $inside;
        }
        $highest = (float) \end($edges);
        for (; $next < $count; ++$next) {
            $out[$next] = $highest;
        }

        return \array_values($out);
    }

    /**
     * The measurements per bucket of the bounds, as OpenTelemetry cuts them: one bucket more than the bounds,
     * the upper bound belongs to its bucket.
     *
     * @param list<float> $bounds
     * @return list<float>
     */
    public function into(array $bounds): array
    {
        $out = \array_fill(0, \count($bounds) + 1, 0.0);
        $above = static function (float $value) use ($bounds): int {
            foreach ($bounds as $i => $bound) {
                if ($bound > $value) {
                    return $i;
                }
            }

            return \count($bounds);
        };
        $atLeast = static function (float $value) use ($bounds): int {
            foreach ($bounds as $i => $bound) {
                if ($bound >= $value) {
                    return $i;
                }
            }

            return \count($bounds);
        };

        foreach ($this->intervals as [$lo, $hi, $n]) {
            if ($hi === \INF && $lo !== -\INF) {
                $out[$above($lo)] += $n;
                continue;
            }
            if ($lo === -\INF || $lo == $hi) {
                $out[$atLeast(self::closed($lo, $hi)[1])] += $n;
                continue;
            }
            $from = $lo;
            for ($i = $above($lo); $i <= \count($bounds) && $from < $hi; ++$i) {
                $to = $i < \count($bounds) ? \min($hi, $bounds[$i]) : $hi;
                $out[$i] += $n * ($to - $from) / ($hi - $lo);
                $from = $to;
            }
        }

        return \array_values(\array_map(static fn(float $n): float => \round($n, 3), $out));
    }

    /**
     * Finite ends for an open-ended bucket, as Prometheus gives them: the last one counts as its lower bound,
     * the first one starts at 0 or, when it lies below 0, counts as its upper bound.
     *
     * @return array{float, float}
     */
    private static function closed(float $lo, float $hi): array
    {
        return match (true) {
            $hi === \INF && $lo === -\INF => [0.0, 0.0],
            $hi === \INF => [$lo, $lo],
            $lo === -\INF && $hi > 0 => [0.0, $hi],
            $lo === -\INF => [$hi, $hi],
            default => [$lo, $hi],
        };
    }

    private static function key(float $value): string
    {
        return \var_export($value, true);
    }

    private function addInterval(float $lo, float $hi, float $count): void
    {
        $key = self::key($lo) . '|' . self::key($hi);
        $this->intervals[$key] = [$lo, $hi, ($this->intervals[$key][2] ?? 0.0) + $count];
    }
}
