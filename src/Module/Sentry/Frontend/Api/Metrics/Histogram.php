<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

/**
 * What one point of a counter or a distribution measured: the numbers since its process started (a running
 * total) or since the last export (a delta).
 *
 * @internal
 */
final class Histogram
{
    /**
     * @param list<float> $bounds Explicit bounds.
     * @param list<float> $buckets One more than the bounds.
     * @param array<int, float> $positive Exponential: bucket i holds (base^i, base^(i+1)], base = 2^(2^-scale).
     * @param array<int, float> $negative
     */
    public function __construct(
        public readonly float $count = 0.0,
        public readonly float $sum = 0.0,
        public readonly bool $hasSum = true,
        public readonly array $bounds = [],
        public readonly array $buckets = [],
        public readonly bool $exponential = false,
        public readonly int $scale = 0,
        public readonly float $zero = 0.0,
        public readonly array $positive = [],
        public readonly array $negative = [],
    ) {}

    /**
     * A distribution point of OpenTelemetry, from the attributes its mapper stored.
     *
     * @return array{self, array<string, float>}|null The histogram and the quantiles of a Summary; null for a
     *         point without a count.
     */
    public static function fromAttributes(array $attributes): ?array
    {
        /** @var mixed $count */
        $count = $attributes['otel.count'] ?? null;
        if (!\is_int($count) && !\is_float($count)) {
            return null;
        }

        /** @var mixed $sum */
        $sum = $attributes['otel.sum'] ?? null;
        $hasSum = (\is_int($sum) || \is_float($sum)) && \is_finite((float) $sum);

        $bounds = self::numbers($attributes['otel.bucket_bounds'] ?? null);
        $buckets = self::numbers($attributes['otel.bucket_counts'] ?? null);
        if ($bounds === [] || \count($buckets) !== \count($bounds) + 1) {
            $bounds = $buckets = [];
        }

        /** @var mixed $scale */
        $scale = $attributes['otel.scale'] ?? null;
        /** @var mixed $zero */
        $zero = $attributes['otel.zero_count'] ?? 0.0;

        /** @var mixed $quantiles */
        $quantiles = $attributes['otel.quantiles'] ?? [];
        $shares = [];
        if (\is_array($quantiles)) {
            /** @var mixed $value */
            foreach ($quantiles as $share => $value) {
                (\is_int($value) || \is_float($value)) and $shares[(string) $share] = (float) $value;
            }
        }

        return [
            new self(
                count: (float) $count,
                sum: $hasSum ? (float) $sum : 0.0,
                hasSum: $hasSum,
                bounds: $bounds,
                buckets: $buckets,
                exponential: \is_int($scale),
                scale: \is_int($scale) ? $scale : 0,
                zero: \is_int($zero) || \is_float($zero) ? (float) $zero : 0.0,
                positive: self::exponentialBuckets($attributes['otel.positive'] ?? null),
                negative: self::exponentialBuckets($attributes['otel.negative'] ?? null),
            ),
            $shares,
        ];
    }

    /**
     * What was added after an earlier total of the same series; null when this one does not continue it:
     * something went down, or the buckets are cut differently.
     */
    public function since(self $prev): ?self
    {
        if ($this->count < $prev->count || $this->exponential !== $prev->exponential || $this->bounds !== $prev->bounds) {
            return null;
        }

        $buckets = [];
        foreach ($this->buckets as $i => $n) {
            $buckets[$i] = $n - ($prev->buckets[$i] ?? 0.0);
            if ($buckets[$i] < 0) {
                return null;
            }
        }

        $scale = $this->scale;
        $zero = $this->zero;
        $positive = $this->positive;
        $negative = $this->negative;
        if ($this->exponential) {
            // The SDK lowers the scale, widening the buckets, as the values spread
            $scale = \min($this->scale, $prev->scale);
            $zero -= $prev->zero;
            $positive = self::subtract($this->positive, $prev->positive, $this->scale - $scale, $prev->scale - $scale);
            $negative = self::subtract($this->negative, $prev->negative, $this->scale - $scale, $prev->scale - $scale);
            if ($zero < 0 || $positive === null || $negative === null) {
                return null;
            }
        }

        return new self(
            count: $this->count - $prev->count,
            sum: $this->sum - $prev->sum,
            hasSum: $this->hasSum && $prev->hasSum,
            bounds: $this->bounds,
            buckets: \array_values($buckets),
            exponential: $this->exponential,
            scale: $scale,
            zero: $zero,
            positive: $positive,
            negative: $negative,
        );
    }

    /**
     * @param array<int, float> $now
     * @param array<int, float> $prev
     * @return array<int, float>|null Null when a bucket went down.
     */
    private static function subtract(array $now, array $prev, int $shiftNow, int $shiftPrev): ?array
    {
        $out = [];
        foreach ($now as $i => $n) {
            $out[$i >> $shiftNow] = ($out[$i >> $shiftNow] ?? 0.0) + $n;
        }
        foreach ($prev as $i => $n) {
            $out[$i >> $shiftPrev] = ($out[$i >> $shiftPrev] ?? 0.0) - $n;
        }
        foreach ($out as $i => $n) {
            if ($n < 0) {
                return null;
            }
            if ($n == 0) {
                unset($out[$i]);
            }
        }

        return $out;
    }

    /**
     * @return array<int, float> Counts by bucket index; empty buckets left out.
     */
    private static function exponentialBuckets(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        /** @var mixed $offset */
        $offset = $value['offset'] ?? 0;
        $offset = \is_int($offset) ? $offset : 0;
        $out = [];
        foreach (self::numbers($value['bucket_counts'] ?? null) as $i => $n) {
            $n > 0 and $out[$offset + $i] = $n;
        }

        return $out;
    }

    /**
     * @return list<float> Empty when one is not a finite number.
     */
    private static function numbers(mixed $value): array
    {
        if (!\is_array($value) || !\array_is_list($value)) {
            return [];
        }

        $out = [];
        /** @var mixed $n */
        foreach ($value as $n) {
            if ((!\is_int($n) && !\is_float($n)) || !\is_finite((float) $n)) {
                return [];
            }
            $out[] = (float) $n;
        }

        return $out;
    }
}
