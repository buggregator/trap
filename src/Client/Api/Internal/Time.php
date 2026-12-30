<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

/**
 * The time arguments `from` and `to`, sent as timestamps: the routes of events, traces and logs read other forms of a
 * time each their own way. A duration turns into a timestamp once per terminal method, so that a loop of calls keeps
 * one window.
 *
 * @internal
 */
final class Time
{
    /** Seconds of a duration unit; lower case only. */
    private const UNITS = ['s' => 1.0, 'm' => 60.0, 'h' => 3600.0, 'd' => 86400.0, 'w' => 604800.0];

    /** Seconds of the longest duration: 100 years of 365.25 days. */
    private const MAX_DURATION = 3_155_760_000.0;

    /** The last second of the year 9999. */
    private const MAX_TIMESTAMP = 253_402_300_799.0;

    /** ISO 8601 as a date, or a date and a time in UTC or with an offset. */
    private const ISO = '/^(\d{4})-(\d\d)-(\d\d)(?:T([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,6}))?)?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)?)?\z/';

    /**
     * @param 'from'|'to' $name The argument: a date alone is the start of its day as `from`, the end as `to`.
     *
     * @return float|non-empty-string A timestamp, or a duration to fix with {@see fix()}.
     *
     * @throws \InvalidArgumentException
     */
    public static function check(float|int|\DateTimeInterface|string $time, string $name): float|string
    {
        if ($time instanceof \DateTimeInterface) {
            $time = (float) $time->format('U.u');
        }

        if (!\is_string($time)) {
            \is_finite((float) $time) && $time > 0 && $time <= self::MAX_TIMESTAMP
                or throw new \InvalidArgumentException("`{$name}` must be a Unix timestamp above 0 to the year 9999.");

            return $time;
        }

        $time = \trim($time);
        $time === '' and throw new \InvalidArgumentException("`{$name}` must not be empty.");
        \preg_match('//u', $time) === 1 or throw new \InvalidArgumentException("`{$name}` is not valid UTF-8.");
        \preg_match('/^\d+(?:\.\d+)?$/', $time) === 1 and throw new \InvalidArgumentException(
            "`{$name}` takes a timestamp as a number, not as the string `{$time}`.",
        );
        if (\preg_match('/^\d+(?:\.\d+)?\s*[a-z]+$/i', $time) === 1) {
            $seconds = self::duration($time) ?? throw new \InvalidArgumentException(
                "`{$name}` takes a duration with a unit of s, m, h, d or w in lower case, as `5m`; got `{$time}`.",
            );
            $seconds <= self::MAX_DURATION or throw new \InvalidArgumentException(
                "`{$name}` takes a duration of at most 100 years; got `{$time}`.",
            );

            return $time;
        }

        $stamp = self::iso($time, $name === 'to') ?? throw new \InvalidArgumentException(
            "`{$name}` takes a timestamp, a DateTimeInterface, ISO 8601 as `2026-12-07` or `2026-12-07T10:00:00` (UTC"
            . " unless it has `Z` or an offset), or a duration as `5m`; got `{$time}`.",
        );
        $stamp > 0 && $stamp <= self::MAX_TIMESTAMP or throw new \InvalidArgumentException(
            "`{$name}` must be a time after the start of 1970 up to the year 9999; got `{$time}`.",
        );

        return $stamp;
    }

    /**
     * A duration as the timestamp it counts back to from `$now`, one second after 1970 at the earliest; a timestamp
     * as it is.
     *
     * @param float $now Unix time, in seconds.
     */
    public static function fix(float|string $time, float $now): float
    {
        if (!\is_string($time)) {
            return $time;
        }

        /** @var float $seconds A duration {@see check()} took */
        $seconds = self::duration($time);

        return \max(1.0, $now - $seconds);
    }

    /**
     * @return float|null Seconds; null for a string that is no duration.
     */
    private static function duration(string $time): ?float
    {
        return \preg_match('/\A(?<amount>\d+(?:\.\d+)?)\s*(?<unit>[smhdw])\z/', $time, $match) === 1
            ? \floatval($match['amount']) * self::UNITS[$match['unit']]
            : null;
    }

    /**
     * The timestamp of ISO 8601, whatever its range; null for another string or a date that does not exist.
     *
     * @param bool $end A date alone is the last microsecond of its day.
     */
    private static function iso(string $time, bool $end): ?float
    {
        if (\preg_match(self::ISO, $time, $m, \PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        [, $year, $month, $day, $hour, $minute, $second, $fraction, $offset] = $m;
        if (!\checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        $date = new \DateTimeImmutable(\sprintf(
            '%s-%s-%sT%s:%s:%s.%s%s',
            (string) $year,
            (string) $month,
            (string) $day,
            $hour ?? '00',
            $minute ?? '00',
            $second ?? '00',
            $fraction ?? '0',
            $offset ?? 'Z',
        ));
        $stamp = (float) $date->format('U.u');
        $hour === null && $end and $stamp += 86_400.0 - 0.000_001;

        // The end of the last day is the last second the routes take
        return $stamp <= self::MAX_TIMESTAMP + 1.0 ? \min($stamp, self::MAX_TIMESTAMP) : $stamp;
    }
}
