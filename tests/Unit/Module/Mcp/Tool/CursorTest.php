<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool\Cursor;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Cursor::class)]
final class CursorTest
{
    private const STORE = 'a1b2';

    public function testEncodedCursorReadsBack(): void
    {
        $cursor = Cursor::encode(Cursor::EVENTS, self::STORE, 7);

        Assert::same($cursor, 'e.a1b2:7');
        Assert::same(Cursor::since(['since' => $cursor], Cursor::EVENTS, self::STORE, 10), 7);
    }

    public function testCursorOfTracesIsMarked(): void
    {
        Assert::same(Cursor::encode(Cursor::TRACES, self::STORE, 3), 't.a1b2:3');
    }

    #[DataSet(['e.a1b2:0', 0], 'zero')]
    #[DataSet(['e.a1b2:10', 10], 'last')]
    #[DataSet(['e.a1b2:11', 0], 'ahead of the store')]
    #[DataSet(['e.ffff:5', 0], 'other process')]
    #[DataSet(['a1b2:5', 0], 'no stream mark')]
    #[DataSet(['x.a1b2:5', 0], 'unknown stream mark')]
    #[DataSet(['e.a1b2', 0], 'no sequence')]
    #[DataSet(['e.a1b2:', 0], 'empty sequence')]
    #[DataSet(['e.a1b2:-1', 0], 'negative')]
    #[DataSet(['e.a1b2:5:6', 0], 'extra part')]
    #[DataSet(['', 0], 'empty')]
    public function testSince(string $since, int $expected): void
    {
        Assert::same(Cursor::since(['since' => $since], Cursor::EVENTS, self::STORE, 10), $expected);
    }

    public function testMissingIsEverything(): void
    {
        Assert::same(Cursor::since([], Cursor::EVENTS, self::STORE, 10), 0);
    }

    public function testRejectsNotString(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('`since` must be a string.');

        Cursor::since(['since' => 5], Cursor::EVENTS, self::STORE, 10);
    }

    #[DataSet(['t.a1b2:5', 'the traces, of `traces_list` or `traces_wait`'], 'of traces, this store')]
    #[DataSet(['t.ffff:5', 'the traces, of `traces_list` or `traces_wait`'], 'of traces, another store')]
    #[DataSet(['l.a1b2:5', 'the log lines, of `logs_list` or `logs_wait`'], 'of log lines')]
    public function testSinceRejectsCursorOfAnotherStream(string $since, string $stream): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(
            "`since` is a cursor of $stream; pass a cursor of the events, of `events_list`, `events_wait` or `events_clear`.",
        );

        Cursor::since(['since' => $since], Cursor::EVENTS, self::STORE, 10);
    }

    public function testTracesRejectCursorOfEvents(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('is a cursor of the events');

        Cursor::since(['since' => 'e.a1b2:1'], Cursor::TRACES, self::STORE, 10);
    }

    #[DataSet(['e.a1b2:7', 7], 'latest change')]
    #[DataSet(['e.a1b2:8', null], 'ahead of the store')]
    #[DataSet(['e.ffff:7', null], 'other process')]
    #[DataSet(['a1b2:7', null], 'no stream mark')]
    #[DataSet([7, null], 'not a string')]
    public function testExact(mixed $since, ?int $expected): void
    {
        Assert::same(Cursor::exact($since, Cursor::EVENTS, self::STORE, 7), $expected);
    }

    public function testExactRejectsCursorOfAnotherStream(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('is a cursor of the traces');

        Cursor::exact('t.a1b2:1', Cursor::EVENTS, self::STORE, 7);
    }
}
