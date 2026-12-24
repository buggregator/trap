<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

/**
 * A period cut into steps aligned to the step.
 *
 * @internal
 */
final class Grid
{
    /** The step sizes picked from, in seconds */
    private const STEPS = [1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400, 604800, 2592000];

    public const TARGET_STEPS = 120;
    public const MAX_STEPS = 1440;

    /**
     * @param int<1, max> $step Seconds.
     * @param int<1, max> $steps
     * @param bool $partial The last step reaches past the end of the period.
     */
    private function __construct(
        public readonly int $from,
        public readonly int $step,
        public readonly int $steps,
        public readonly bool $partial,
    ) {}

    /**
     * @param int<1, max> $step Widened to keep to {@see self::MAX_STEPS}.
     */
    public static function of(float $from, float $to, int $step): self
    {
        $wide = ($to - $from) / (float) self::MAX_STEPS;
        (float) $step < $wide and $step = self::stepFor($wide);
        $start = \intdiv((int) \floor($from), $step) * $step;
        $span = (int) \floor($to) - $start;

        return new self($start, $step, \max(\intdiv($span + $step - 1, $step), 1), $span % $step !== 0);
    }

    /**
     * The smallest step of at least the seconds.
     *
     * @return int<1, max>
     */
    public static function stepFor(float $seconds): int
    {
        foreach (self::STEPS as $step) {
            if ($step >= $seconds) {
                return $step;
            }
        }

        return \max(1, (int) \ceil($seconds / 86400.0) * 86400);
    }

    /**
     * The step of a moment; null outside the period. The second the period ends with belongs to it.
     */
    public function index(float $time): ?int
    {
        $since = (int) \floor($time) - $this->from;
        $i = \intdiv($since, $this->step);
        $since === $this->steps * $this->step and $i = $this->steps - 1;

        return $since >= 0 && $i < $this->steps ? $i : null;
    }

    /**
     * Unix seconds the step starts at.
     */
    public function start(int $i): int
    {
        return $this->from + $i * $this->step;
    }
}
