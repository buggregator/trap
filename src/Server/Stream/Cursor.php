<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Stream;

/**
 * A point in the streams of Trap, for `since` of the HTTP API: the receive time and, taken from a Trap process, the
 * ID of the process and the sequence numbers of its events, traces and log lines at that point.
 *
 * Encoded as `<UTC time, RFC 3339 with microseconds>~<process>.<events>.<traces>.<logs>`. {@see self::parse()} also
 * takes a plain time, as Buggregator Server's cursor is: RFC 3339, Unix seconds or milliseconds.
 *
 * @internal
 */
final class Cursor
{
    /** A number above it is Unix milliseconds, as JavaScript's `Date.now()` gives. */
    private const MILLISECONDS = 1e12;

    /**
     * @param float $time Unix seconds.
     * @param non-empty-string|null $process Null for a plain time.
     * @param int<0, max> $events
     * @param int<0, max> $traces
     * @param int<0, max> $logs
     */
    public function __construct(
        public readonly float $time,
        public readonly ?string $process = null,
        public readonly int $events = 0,
        public readonly int $traces = 0,
        public readonly int $logs = 0,
    ) {}

    /**
     * @throws \InvalidArgumentException For a value that is neither a cursor nor a time.
     */
    public static function parse(string $value): self
    {
        $value = \trim($value);
        // Trimmed: no line break before the end
        if (\preg_match('/^([^~]++)~([0-9a-f]++)\.(\d++)\.(\d++)\.(\d++)$/', $value, $m) === 1) {
            $time = self::time($m[1]);
            /** @var non-empty-string $process */
            $process = $m[2];
            /** @var list<int<0, max>> $seqs Digits only */
            $seqs = [(int) $m[3], (int) $m[4], (int) $m[5]];
            // Longer than an int: no store numbers so far
            if ($time !== null && \max(\strlen($m[3]), \strlen($m[4]), \strlen($m[5])) < 19) {
                return new self($time, $process, ...$seqs);
            }
        } else {
            $time = self::time($value);
            if ($time !== null) {
                return new self($time);
            }
        }

        throw new \InvalidArgumentException(
            \sprintf('not a cursor or a time: "%s" (a cursor, RFC 3339 or Unix seconds)', $value),
        );
    }

    /**
     * @return non-empty-string RFC 3339 in UTC with microseconds.
     */
    public static function format(float $time): string
    {
        $date = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $time), new \DateTimeZone('UTC'));
        \assert($date !== false);

        return $date->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * @return non-empty-string
     */
    public function encode(): string
    {
        $time = self::format($this->time);

        return $this->process === null
            ? $time
            : "{$time}~{$this->process}.{$this->events}.{$this->traces}.{$this->logs}";
    }

    /**
     * @return float|null Unix seconds; null for a value of no time, or before 1970.
     */
    private static function time(string $value): ?float
    {
        if (\is_numeric($value)) {
            $time = (float) $value;
            if (!\is_finite($time) || $time <= 0.0) {
                return null;
            }

            return $time > self::MILLISECONDS ? $time / 1000.0 : $time;
        }

        // The fraction goes apart: PHP's formats take at most 6 digits of it, RFC 3339 any number. `/D`: the time
        // of a cursor is not trimmed
        $date = \preg_match('/^(\d{4}-\d\d-\d\d)[Tt ](\d\d:\d\d:\d\d)(\.\d++)?([Zz]|[+-]\d\d:\d\d)$/D', $value, $m) === 1
            ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP', "{$m[1]} {$m[2]}{$m[4]}")
            : false;
        // Errors since PHP 8.2 only when there are some, as a date that does not exist
        if ($date === false || \DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        // The seconds and the fraction as written, without the rounding of a sum
        $time = (float) ($date->getTimestamp() . $m[3]);

        return $time > 0 ? $time : null;
    }
}
