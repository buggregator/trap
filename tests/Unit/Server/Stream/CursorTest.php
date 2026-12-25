<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Stream;

use Buggregator\Trap\Server\Stream\Cursor;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(Cursor::class)]
#[Test]
final class CursorTest
{
    public function testEncodesTimeProcessAndNumbers(): void
    {
        $cursor = new Cursor(1_000_000_000.5, 'a1b2c3d4', 3, 4, 5);

        Assert::same($cursor->encode(), '2001-09-09T01:46:40.500000Z~a1b2c3d4.3.4.5');
        Assert::same((new Cursor(1_000_000_000.000001))->encode(), '2001-09-09T01:46:40.000001Z');
        Assert::same(Cursor::parse('2001-09-09T01:46:40Z~a1b2c3d4.0.0.0')->events, 0);
    }

    public function testReadsItsOwnEncoding(): void
    {
        $cursor = Cursor::parse('2001-09-09T01:46:40.500000Z~a1b2c3d4.3.4.5');

        Assert::same([$cursor->time, $cursor->process, $cursor->events, $cursor->traces, $cursor->logs], [
            1_000_000_000.5,
            'a1b2c3d4',
            3,
            4,
            5,
        ]);
    }

    #[DataSet(['2001-09-09T01:46:40Z', 1_000_000_000.0], 'RFC 3339')]
    #[DataSet(['2001-09-09T01:46:40.123456789Z', 1_000_000_000.123456789], 'nanoseconds of buggregator/server')]
    #[DataSet(['2001-09-09t04:46:40.5+03:00', 1_000_000_000.5], 'an offset')]
    #[DataSet(['1000000000.25', 1_000_000_000.25], 'Unix seconds')]
    #[DataSet(['1000000000250', 1_000_000_000.25], 'Unix milliseconds')]
    #[DataSet(['1000000000000', 1_000_000_000_000.0], 'Unix seconds up to the first millisecond number')]
    #[DataSet(['2001-09-09 01:46:40z', 1_000_000_000.0], 'a space and a lower case zone')]
    #[DataSet([" 2001-09-09T01:46:40Z\n", 1_000_000_000.0], 'blanks around')]
    public function testReadsPlainTime(string $value, float $time): void
    {
        $cursor = Cursor::parse($value);

        Assert::same($cursor->process, null);
        Assert::true(\abs($cursor->time - $time) < 1e-6, "{$cursor->time} is not {$time}");
    }

    #[DataSet(['soon'])]
    #[DataSet(['0'])]
    #[DataSet(['-5'])]
    #[DataSet(['INF'])]
    #[DataSet(['2001-13-40T00:00:00Z'], 'no such date')]
    #[DataSet(['2001-09-09 01:46:40'], 'no zone')]
    #[DataSet(['2001-02-29T00:00:00Z'], 'a day that does not exist')]
    #[DataSet(['1970-01-01T00:00:00Z'], 'no time after 1970')]
    #[DataSet(['at 2001-09-09T01:46:40Z'], 'text before')]
    #[DataSet(["2001-09-09T01:46:40Z\n~a1b2c3d4.1.2.3"], 'a line break in a cursor')]
    #[DataSet(['2001-09-09T01:46:40Z~a1b2c3d4.1.2.3!'], 'text after a cursor')]
    #[DataSet(['soon~a1b2c3d4.1.2.3'], 'a cursor of no time')]
    #[DataSet(['2001-09-09T01:46:40Z~a1b2c3d4.1.2'], 'a cursor without the logs')]
    #[DataSet(['2001-09-09T01:46:40Z~a1b2c3d4.1234567890123456789.2.3'], 'events above an int')]
    #[DataSet(['2001-09-09T01:46:40Z~a1b2c3d4.1.1234567890123456789.3'], 'traces above an int')]
    #[DataSet(['2001-09-09T01:46:40Z~a1b2c3d4.1.2.1234567890123456789'], 'logs above an int')]
    public function testRefusesWhatIsNoTime(string $value): void
    {
        Expect::exception(\InvalidArgumentException::class);

        Cursor::parse($value);
    }
}
