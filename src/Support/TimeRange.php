<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support;

/**
 * The `from` and `to` arguments, in whole microseconds: a time compared as a float may land a fraction off the
 * `timestamp` listed, and the ISO 8601 times some tools list have milliseconds only.
 *
 * @internal
 */
final class TimeRange
{
    /**
     * @param int|null $from Unix time in microseconds of the first included moment; unbounded when null.
     * @param int|null $to Unix time in microseconds of the last included moment; unbounded when null.
     */
    public function __construct(
        public readonly ?int $from = null,
        public readonly ?int $to = null,
    ) {}

    /**
     * @param float $timestamp Unix time in seconds.
     *
     * @return int Unix time in whole microseconds.
     */
    public static function micros(float $timestamp): int
    {
        return (int) \round($timestamp * 1e6);
    }

    public function isUnbounded(): bool
    {
        return $this->from === null && $this->to === null;
    }

    /**
     * @param float $timestamp Unix time in seconds.
     */
    public function contains(float $timestamp): bool
    {
        $time = self::micros($timestamp);

        return ($this->from === null || $time >= $this->from) && ($this->to === null || $time <= $this->to);
    }
}
