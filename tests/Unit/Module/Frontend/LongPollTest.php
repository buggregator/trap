<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend;

use Buggregator\Trap\Module\Frontend\LongPoll;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(LongPoll::class)]
#[Test]
final class LongPollTest
{
    #[DataSet([' '])]
    #[DataSet(["\f"], 'a form feed')]
    #[DataSet(["\u{00A0}\u{3000}"], 'spaces of other scripts')]
    #[DataSet(["\0"], 'a NUL byte')]
    public function testRefusesABlankParameter(string $value): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('a: empty, leave it out instead');

        LongPoll::check(['a' => [$value]], ['a']);
    }

    #[DataSet(['checkout'], 'no colon')]
    #[DataSet([':x'], 'no name')]
    #[DataSet(["\0:x"], 'a name of a NUL byte')]
    #[DataSet(["a:\u{00A0}"], 'a value of a space')]
    public function testRefusesATagOfNoNameOrValue(string $value): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('is not name:value');

        LongPoll::check(['tag' => [$value]], [], ['tag']);
    }

    public function testTakesATagOfNameAndValue(): void
    {
        LongPoll::check(['not.tag' => ['feature: checkout', 'url:https://x', 'a::']], [], ['tag']);

        Assert::true(true);
    }

    public function testRefusesAParameterGivenTwice(): void
    {
        LongPoll::once(['a' => ['1'], 'b' => ['2']]);
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('b: given more than once');

        LongPoll::once(['a' => ['1'], 'b' => ['2', '3']]);
    }

    #[DataSet([null, 15.0], 'the default')]
    #[DataSet([' 2s ', 2.0], 'blanks around')]
    #[DataSet(['500ms', 0.5])]
    #[DataSet(['.5', 0.5], 'plain seconds')]
    #[DataSet(['1m', 60.0])]
    #[DataSet(['2h', 60.0], 'at most a minute')]
    public function testReadsTheTimeout(?string $value, float $seconds): void
    {
        Assert::same(LongPoll::timeout($value), $seconds);
    }

    #[DataSet(['in 2s'])]
    #[DataSet(['2s later'])]
    #[DataSet(['0s'])]
    #[DataSet(['1m30s'])]
    public function testRefusesATimeoutItCannotRead(string $value): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('timeout: a duration like');

        LongPoll::timeout($value);
    }

    public function testReadsTheCount(): void
    {
        Assert::null(LongPoll::count(null));
        Assert::same(LongPoll::count('1'), 1);
        Assert::same(LongPoll::count('100'), 100);
    }

    #[DataSet(['0'])]
    #[DataSet(['101'])]
    #[DataSet(['-1'])]
    #[DataSet(['two'])]
    public function testRefusesACountOutOfRange(string $value): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('count: a number from 1 to 100');

        LongPoll::count($value);
    }

    public function testLooksOnceOutsideAFiber(): void
    {
        $looks = 0;
        $found = LongPoll::wait(
            static fn(): string => 'same',
            static function (int $count) use (&$looks): array {
                ++$looks;

                return \array_slice(['a', 'b', 'c'], -$count);
            },
            2,
            10.0,
            null,
        );

        Assert::same([$found, $looks], [['b', 'c'], 1]);
        // Fewer than asked for: all of them
        Assert::same(LongPoll::wait(static fn(): string => '', static fn(int $count): array => ['a', 'b'], 3, 10.0, null), ['a', 'b']);
    }

    public function testLooksAgainOnlyWhenTheStateChanges(): void
    {
        $state = 1;
        $items = [];
        $looks = 0;
        $fiber = new \Fiber(static function () use (&$state, &$items, &$looks): array {
            return LongPoll::wait(
                static function () use (&$state): string {
                    return (string) $state;
                },
                static function (int $count) use (&$items, &$looks): array {
                    ++$looks;

                    return \array_slice($items, -$count);
                },
                1,
                10.0,
                null,
            );
        });

        $fiber->start();
        $fiber->resume();
        Assert::same($looks, 1);

        $items = ['a'];
        $fiber->resume();
        Assert::true($fiber->isSuspended());

        ++$state;
        $fiber->resume();
        Assert::same([$fiber->getReturn(), $looks], [['a'], 2]);
    }

    public function testEndsAtTheDeadlineItself(): void
    {
        $now = 0;
        $fiber = new \Fiber(static function () use (&$now): array {
            return LongPoll::wait(
                static fn(): string => 'same',
                static fn(int $count): array => ['a'],
                2,
                1.0,
                null,
                static function () use (&$now): int {
                    return $now;
                },
            );
        });

        $fiber->start();
        $now = 999_999_999;
        $fiber->resume();
        Assert::true($fiber->isSuspended());

        $now = 1_000_000_000;
        $fiber->resume();
        Assert::true($fiber->isTerminated());
        Assert::same($fiber->getReturn(), ['a']);
    }

    public function testTellsWhatCameAtTheTimeout(): void
    {
        $error = LongPoll::timedOut(1, 2, 0.25, 'traces');

        Assert::same([$error->code, $error->message], [408, 'timeout: 1 of 2 matching traces after 0.25s']);
    }
}
