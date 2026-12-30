<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Internal;

use Buggregator\Trap\Client\Api\Internal\Time;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Time::class)]
final class TimeTest
{
    #[DataSet([1, 1.0], 'one second')]
    #[DataSet([1765102242.5, 1765102242.5], 'fraction')]
    #[DataSet([253_402_300_799, 253_402_300_799.0], 'last second of 9999')]
    public function numberIsATimestamp(int|float $time, float $expected): void
    {
        Assert::same(Time::check($time, 'from'), $expected);
        Assert::same(Time::check($time, 'to'), $expected);
    }

    #[DataSet([0], 'zero')]
    #[DataSet([0.0], 'zero float')]
    #[DataSet([-1], 'negative')]
    #[DataSet([253_402_300_799.5], 'after 9999')]
    #[DataSet([\INF], 'infinity')]
    #[DataSet([\NAN], 'not a number')]
    public function numberOutOfRangeIsRefused(int|float $time): void
    {
        foreach (['from', 'to'] as $name) {
            try {
                Time::check($time, $name);
                Assert::fail("No exception for `{$name}`.");
            } catch (\InvalidArgumentException $e) {
                Assert::same($e->getMessage(), "`{$name}` must be a Unix timestamp above 0 to the year 9999.");
            }
        }
    }

    public function dateTimeIsItsTimestamp(): void
    {
        Assert::same(Time::check(new \DateTimeImmutable('@1765102242.25'), 'to'), 1765102242.25);
        Assert::same(Time::check(new \DateTimeImmutable('2026-12-07T12:00:00+02:00'), 'from'), 1_796_637_600.0);
    }

    public function dateTimeOfTheEpochIsRefused(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('above 0');

        Time::check(new \DateTimeImmutable('@0'), 'from');
    }

    #[DataSet(['5m'], 'minutes')]
    #[DataSet(['1.5h'], 'fraction')]
    #[DataSet(['2 d'], 'space before the unit')]
    #[DataSet(['100w'], 'weeks')]
    #[DataSet(['36525d'], '100 years')]
    public function durationIsKeptUntilFixed(string $time): void
    {
        Assert::same(Time::check($time, 'from'), $time);
        Assert::same(Time::check(" {$time} ", 'to'), $time);
    }

    #[DataSet(['30s', 970.0], 'seconds')]
    #[DataSet(['5m', 700.0], 'minutes')]
    #[DataSet(['0.25h', 100.0], 'hours')]
    #[DataSet(['1 m', 940.0], 'space')]
    public function fixCountsADurationBackFromNow(string $time, float $expected): void
    {
        Assert::same(Time::fix($time, 1_000.0), $expected);
    }

    #[DataSet(['3000w'], 'longer than the time since 1970')]
    #[DataSet(['1000s'], 'exactly now')]
    #[DataSet(['999.5s'], 'half a second after 1970')]
    public function fixKeepsADurationOneSecondAfter1970(string $time): void
    {
        Assert::same(Time::fix(Time::check($time, 'from'), 1_000.0), 1.0);
    }

    public function fixKeepsATimestamp(): void
    {
        Assert::same(Time::fix(1765102242.5, 1_000.0), 1765102242.5);
        Assert::same(Time::fix(0.5, 1_000.0), 0.5);
    }

    #[DataSet(['5M', 'lower case'], 'upper-case unit')]
    #[DataSet(['5y', 'lower case'], 'unknown unit')]
    #[DataSet(['5min', 'lower case'], 'long unit')]
    #[DataSet(['5300w', 'at most 100 years'], 'over 100 years')]
    #[DataSet(['1765102242', 'not as the string'], 'digits')]
    #[DataSet(['1765102242.5', 'not as the string'], 'digits with a fraction')]
    #[DataSet(['', 'must not be empty'], 'empty')]
    #[DataSet(['  ', 'must not be empty'], 'spaces')]
    #[DataSet(["2026-12-07\xFF", 'not valid UTF-8'], 'not UTF-8')]
    public function stringThatIsNoTimeIsRefused(string $time, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        Time::check($time, 'from');
    }

    #[DataSet(['2026-12-07', 'from', 1_796_601_600.0], 'date as from: the start of its day')]
    #[DataSet(['2026-12-07', 'to', 1_796_687_999.999999], 'date as to: the end of its day')]
    #[DataSet(['1970-01-01', 'to', 86_399.999999], 'first day as to')]
    #[DataSet(['9999-12-31', 'to', 253_402_300_799.0], 'last day as to: its last second')]
    #[DataSet(['2026-12-07T10:00+14:00', 'from', 1_796_587_200.0], 'largest offset')]
    #[DataSet(['2024-02-29', 'from', 1_709_164_800.0], 'leap day')]
    #[DataSet(['2026-12-07T10:00', 'from', 1_796_637_600.0], 'minutes in UTC')]
    #[DataSet(['2026-12-07T10:00', 'to', 1_796_637_600.0], 'minutes in UTC as to')]
    #[DataSet(['2026-12-07T10:00:00', 'to', 1_796_637_600.0], 'seconds')]
    #[DataSet(['2026-12-07T10:00:00Z', 'from', 1_796_637_600.0], 'Z')]
    #[DataSet(['2026-12-07T10:00:00.5Z', 'from', 1_796_637_600.5], 'fraction')]
    #[DataSet(['2026-12-07T10:00:00.000001', 'from', 1_796_637_600.000001], 'microseconds')]
    #[DataSet(['2026-12-07T10:00:00+02:00', 'from', 1_796_630_400.0], 'offset ahead of UTC')]
    #[DataSet(['2026-12-07T10:00-01:30', 'to', 1_796_643_000.0], 'offset behind UTC')]
    #[DataSet(['2026-12-07T23:59:59', 'from', 1_796_687_999.0], 'last second of a day')]
    #[DataSet(['9999-12-31T23:59:59Z', 'to', 253_402_300_799.0], 'last second of 9999')]
    #[DataSet(['9999-12-31T23:00:00-01:00', 'to', 253_402_300_799.0], 'start of 10000 by its offset: the last second of 9999')]
    #[DataSet([' 2026-12-07 ', 'from', 1_796_601_600.0], 'spaces around')]
    public function isoIsItsTimestamp(string $time, string $name, float $expected): void
    {
        Assert::same(Time::check($time, $name), $expected);
    }

    #[DataSet(['2026-02-30'], 'day that does not exist')]
    #[DataSet(['2025-02-29'], 'leap day of no leap year')]
    #[DataSet(['2026-13-01'], 'month 13')]
    #[DataSet(['2026-00-10'], 'month 0')]
    #[DataSet(['2026-12-00'], 'day 0')]
    #[DataSet(['0000-01-01'], 'year 0')]
    #[DataSet(['2026-12-07T24:00'], 'hour 24')]
    #[DataSet(['2026-12-07T10:60'], 'minute 60')]
    #[DataSet(['2026-12-07T10:00:60'], 'second 60')]
    #[DataSet(['2026-12-07T10'], 'hour without minutes')]
    #[DataSet(['2026-12-07 10:00'], 'space for T')]
    #[DataSet(['2026-12-07t10:00'], 'lower-case t')]
    #[DataSet(['2026-12-07T10:00:00z'], 'lower-case z')]
    #[DataSet(['2026-12-07T10:00:00.1234567'], 'seven digits of a fraction')]
    #[DataSet(['2026-12-07T10:00:00.'], 'dot without a fraction')]
    #[DataSet(['2026-12-07T10:00:00+0200'], 'offset without a colon')]
    #[DataSet(['2026-12-07T10:00:00+02'], 'offset of hours')]
    #[DataSet(['26-12-07'], 'two-digit year')]
    #[DataSet(['2026-1-07'], 'one-digit month')]
    #[DataSet(['20261207T1000'], 'basic format')]
    #[DataSet(['x2026-12-07'], 'text before')]
    #[DataSet(['2026-12-07x'], 'text after')]
    #[DataSet(['yesterday'], 'relative words')]
    #[DataSet(['2026-12-07T10:00+99:99'], 'offset out of range')]
    #[DataSet(['2026-12-07T10:00+15:00'], 'offset past 14 hours')]
    #[DataSet(['2026-12-07T10:00+02:60'], 'offset minutes past 59')]
    public function isoThatIsNoTimeIsRefused(string $time): void
    {
        foreach (['from', 'to'] as $name) {
            try {
                Time::check($time, $name);
                Assert::fail("No exception for `{$name}`.");
            } catch (\InvalidArgumentException $e) {
                Assert::string($e->getMessage())
                    ->startsWith("`{$name}` takes a timestamp, a DateTimeInterface, ISO 8601 as `2026-12-07`")
                    ->contains('or a duration as `5m`; got `' . \trim($time) . '`.');
            }
        }
    }

    public function stringThatIsNoTimeRaisesNoWarning(): void
    {
        \set_error_handler(static fn(int $level, string $message): never => throw new \ErrorException($message, 0, $level));
        try {
            Time::check('yesterday', 'from');
            Assert::fail('No exception.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('got `yesterday`');
        } finally {
            \restore_error_handler();
        }
    }

    public function epochDateIsRefusedAsFromOnly(): void
    {
        Assert::same(Time::check('1970-01-01', 'to'), 86_399.999999);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('`from` must be a time after the start of 1970 up to the year 9999; got `1970-01-01`.');

        Time::check('1970-01-01', 'from');
    }

    #[DataSet(['1970-01-01T00:00:00Z'], 'the epoch')]
    #[DataSet(['1969-12-31T23:59:59Z'], 'before 1970')]
    #[DataSet(['1970-01-01T01:00:00+02:00'], 'before 1970 by its offset')]
    #[DataSet(['9999-12-31T23:00:01-01:00'], 'after 9999 by its offset')]
    public function timeOutOfRangeIsRefusedAsOutOfRange(string $time): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage("`to` must be a time after the start of 1970 up to the year 9999; got `{$time}`.");

        Time::check($time, 'to');
    }
}
