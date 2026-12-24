<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

/**
 * The points of one line in one step.
 *
 * @internal
 */
final class Cell
{
    public int $points = 0;
    public float $count = 0.0;
    public float $sum = 0.0;
    public bool $noSum = false;
    public ?Spread $values = null;
    public float $lowest = 0.0;
    public float $highest = 0.0;
    public float $last = 0.0;
    public float $lastAt = 0.0;

    /** @var array<string, float> The quantiles of an OpenTelemetry Summary */
    public array $quantiles = [];

    public function gauge(float $at, float $value): void
    {
        if ($this->points === 0 || $value < $this->lowest) {
            $this->lowest = $value;
        }
        if ($this->points === 0 || $value > $this->highest) {
            $this->highest = $value;
        }
        if ($this->points === 0 || $at >= $this->lastAt) {
            $this->last = $value;
            $this->lastAt = $at;
        }
        ++$this->points;
        $this->sum += $value;
    }
}
