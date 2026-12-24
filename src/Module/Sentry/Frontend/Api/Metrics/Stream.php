<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Source;

/**
 * The points of one series of one process, in time order once read.
 *
 * @internal
 */
final class Stream
{
    /** @var list<Metric> */
    public array $points = [];

    /** An up-down counter sent as changes: its level before the first point */
    public float $base = 0.0;

    /**
     * @param float|null $start Unix seconds the running total counts from, when the SDK tells.
     */
    public function __construct(
        public readonly Series $series,
        public readonly string $service,
        public readonly string $project,
        public readonly ?float $start,
    ) {}

    public function sameProcess(): string
    {
        return $this->project . "\0" . $this->service . "\0" . $this->series->process;
    }

    public function sameSeries(): string
    {
        return $this->project . "\0" . $this->service . "\0" . $this->series->id;
    }

    public function startKey(): string
    {
        return $this->start === null ? '' : \sprintf('%.6F', $this->start);
    }

    /**
     * The points are totals since the process started. OpenTelemetry says so per metric, and does by default;
     * a Sentry SDK sends single measurements.
     */
    public function runningTotal(string $source): bool
    {
        return $source === Source::Otel->value && $this->series->temporality !== 'delta';
    }

    public function first(): float
    {
        return (float) $this->points[0]->time;
    }

    public function last(): float
    {
        $last = \end($this->points);

        return $last === false ? 0.0 : (float) $last->time;
    }
}
