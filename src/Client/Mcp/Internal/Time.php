<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * The time arguments `from` and `to`: checked as the server would, and with a duration turned into a timestamp
 * once per terminal method, so that a loop of calls keeps one window.
 *
 * @see spec/mcp/tools/event_filter.md#time
 *
 * @internal
 */
final class Time
{
    /** Seconds of a duration unit; lower case only, as the server takes them. */
    private const UNITS = ['s' => 1.0, 'm' => 60.0, 'h' => 3600.0, 'd' => 86400.0, 'w' => 604800.0];

    /** Seconds of the longest duration the server takes: 100 years of 365.25 days. */
    private const MAX_DURATION = 3_155_760_000.0;

    /** The last second of the year 9999. */
    private const MAX_TIMESTAMP = 253_402_300_799.0;

    /**
     * @param string $name The argument, for the message.
     *
     * @return float|non-empty-string A timestamp, or a string of ISO 8601 or a duration.
     *
     * @throws \InvalidArgumentException
     */
    public static function check(float|int|\DateTimeInterface|string $time, string $name): float|string
    {
        if ($time instanceof \DateTimeInterface) {
            $time = (float) $time->format('U.u');
        }

        if (!\is_string($time)) {
            \is_finite((float) $time) && $time >= 0 && $time <= self::MAX_TIMESTAMP
                or throw new \InvalidArgumentException("`{$name}` must be a Unix timestamp from 0 to the year 9999.");

            return (float) $time;
        }

        $time = \trim($time);
        $time === '' and throw new \InvalidArgumentException("`{$name}` must not be empty.");
        \preg_match('//u', $time) === 1 or throw new \InvalidArgumentException("`{$name}` is not valid UTF-8.");
        \preg_match('/^\d+(?:\.\d+)?$/', $time) === 1 and throw new \InvalidArgumentException(
            "`{$name}` takes a timestamp as a number, not as the string `{$time}`.",
        );
        if (\preg_match('/^\d+(?:\.\d+)?\s*[a-z]+$/i', $time) === 1) {
            self::duration($time) ?? throw new \InvalidArgumentException(
                "`{$name}` takes a duration with a unit of s, m, h, d or w in lower case, as `5m`; got `{$time}`.",
            );
            self::duration($time) <= self::MAX_DURATION or throw new \InvalidArgumentException(
                "`{$name}` takes a duration of at most 100 years; got `{$time}`.",
            );
        }

        return $time;
    }

    /**
     * A duration as the timestamp it counts back to from `$now`; any other time as it is.
     *
     * @param float $now Unix time, in seconds.
     */
    public static function fix(float|string $time, float $now): float|string
    {
        $seconds = \is_string($time) ? self::duration($time) : null;

        return $seconds === null ? $time : \max(0.0, $now - $seconds);
    }

    /**
     * @return float|null Seconds; null for a string that is no duration.
     */
    private static function duration(string $time): ?float
    {
        return \preg_match('/^(\d+(?:\.\d+)?)\s*([smhdw])$/', $time, $match) === 1
            ? (float) $match[1] * self::UNITS[$match[2]]
            : null;
    }
}
