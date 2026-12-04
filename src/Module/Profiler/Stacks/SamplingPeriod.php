<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Stacks;

/**
 * The sampling period of a phpspy trace, measured by the `# trace_ts` records of `-d t`: from the times between the
 * successive samples of a process, the samples of each `# pid` apart. A trace followed as it grows keeps it from
 * one profile to the next, as a profile of a short burst has too few samples to tell it.
 *
 * phpspy writes no sample while the process runs no PHP, so most times may be several periods. The shortest times
 * that come a few times, within a quarter of the shortest of them, find the times of a single period; a few shorter
 * ones are noise. The period is the mean of the times around them, taken again around that mean: the times of one
 * period spread as much below it as above, as the time a sample takes varies, while the next cluster, of two
 * periods, stays out.
 *
 * @internal
 */
final class SamplingPeriod
{
    /** Share of the times between samples that tells the period. */
    private const MIN_GAP_SHARE = 0.02;

    /** Times between samples that tell the period, whatever their share. */
    private const MIN_GAPS = 5.0;

    /** Buckets of the times between samples per a factor of e: a bucket spans 1% of a time. */
    private const BUCKETS_PER_E = 100.0;

    /** Processes whose last timestamps are kept: a trace followed for hours sees many come and go. */
    private const MAX_PIDS = 4096;

    /**
     * Times between samples kept: past them, the counts are halved, so that the rare short ones of a trace followed
     * for hours, as when phpspy catches up after a delay, don't add up to a cluster of their own.
     */
    private const MAX_GAPS = 100_000;

    /** @var array<string, float> The last timestamps by pids, the process seen longest ago first */
    private array $lastAt = [];

    /**
     * @var array<int, array{float, int<1, max>}> The sums and counts of the times between the samples of a process,
     *      by buckets of those times, see {@see self::BUCKETS_PER_E}
     */
    private array $gaps = [];

    /** @var int<0, max> Times in {@see self::$gaps} */
    private int $count = 0;

    /**
     * Takes the timestamp of a sample.
     */
    public function add(float $timestamp, string $pid): void
    {
        $last = $this->lastAt[$pid] ?? null;
        $gap = $last === null ? 0.0 : $timestamp - $last;
        if ($gap > 0.0) {
            $bucket = (int) \floor(\log(\max($gap, 1e-6) * 1e6) * self::BUCKETS_PER_E);
            [$sum, $n] = $this->gaps[$bucket] ?? [0.0, 0];
            $this->gaps[$bucket] = [$sum + $gap, $n + 1];
            ++$this->count > self::MAX_GAPS and $this->halve();
        }

        unset($this->lastAt[$pid]);
        $this->lastAt[$pid] = $timestamp;
        // Unset, not spliced: a pid is an integer key, which a splice would renumber
        if (\count($this->lastAt) > self::MAX_PIDS) {
            unset($this->lastAt[\array_key_first($this->lastAt)]);
        }
    }

    /**
     * @return float|null Seconds; null without three samples of a process, or two of two processes, with their
     *         timestamps.
     */
    public function seconds(): ?float
    {
        $period = $this->shortestGaps();
        for ($i = 0; $i < 3 && $period !== null; ++$i) {
            $sum = 0.0;
            $taken = 0;
            foreach ($this->gaps as [$gapSum, $n]) {
                $mean = $gapSum / (float) $n;
                if ($mean > $period / 1.5 && $mean < $period * 1.5) {
                    $sum += $gapSum;
                    $taken += $n;
                }
            }
            $period = $taken > 0 ? $sum / (float) $taken : $period;
        }

        return $period !== null && $period > 0.0 && \is_finite($period) ? $period : null;
    }

    /**
     * Halves the counts of the times, and their sums: the means stay.
     */
    private function halve(): void
    {
        $count = 0;
        foreach ($this->gaps as $bucket => [$sum, $n]) {
            $half = \intdiv($n, 2);
            if ($half < 1) {
                unset($this->gaps[$bucket]);
                continue;
            }
            $this->gaps[$bucket] = [$sum * (float) $half / (float) $n, $half];
            $count += $half;
        }
        $this->count = $count;
    }

    /**
     * @return float|null The mean of the shortest times between samples that come a few times.
     */
    private function shortestGaps(): ?float
    {
        $count = $this->count;
        // Two times at least, a single one may be an outlier
        if ($count < 2) {
            return null;
        }

        \ksort($this->gaps);
        $buckets = \array_keys($this->gaps);
        $min = \max(2.0, \min((float) $count * self::MIN_GAP_SHARE, self::MIN_GAPS));
        $window = (int) \ceil(\log(1.25) * self::BUCKETS_PER_E);
        foreach ($buckets as $i => $bucket) {
            $sum = 0.0;
            $taken = 0;
            for ($j = $i; $j < \count($buckets) && $buckets[$j] <= $bucket + $window; ++$j) {
                [$gapSum, $n] = $this->gaps[$buckets[$j]];
                $sum += $gapSum;
                $taken += $n;
            }
            if ((float) $taken >= $min) {
                return $sum / (float) $taken;
            }
        }

        return null;
    }
}
