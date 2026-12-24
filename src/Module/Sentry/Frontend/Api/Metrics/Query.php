<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

/**
 * What a request of chart lines asks of every metric.
 *
 * @internal
 */
final class Query
{
    /**
     * @param float $from Unix seconds.
     * @param float $to Unix seconds, after `$from`.
     * @param int<1, max>|null $step Seconds; chosen per metric when null.
     * @param string $by An attribute to split by, `service`, or empty for one line.
     * @param int<1, 50> $limit
     * @param array<string, string> $attributes Values the series must have.
     * @param bool $buckets Measurements per bucket and step of a distribution, for a heatmap.
     */
    public function __construct(
        public readonly float $from,
        public readonly float $to,
        public readonly ?int $step = null,
        public readonly string $by = '',
        public readonly int $limit = 8,
        public readonly array $attributes = [],
        public readonly bool $buckets = false,
    ) {}

    public function label(Stream $stream): string
    {
        return match ($this->by) {
            '' => '',
            'service' => $stream->service,
            default => $stream->series->label($this->by),
        };
    }

    public function matches(Series $series): bool
    {
        foreach ($this->attributes as $key => $value) {
            if (!$series->has($key) || $series->label($key) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Unix seconds from which points are read: the total before the first step is needed to tell what the
     * step added.
     */
    public function lower(): float
    {
        $step = \max($this->step ?? 0, Grid::stepFor(($this->to - $this->from) / (float) Grid::TARGET_STEPS));

        return $this->from - (float) ($step + Charts::LOOKBACK);
    }
}
