<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server;

use Buggregator\Trap\Server\Config\Lifeline;
use Buggregator\Trap\Server\Lifelines;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Lifelines::class)]
final class LifelinesTest
{
    public function anEmptyTokenTurnsLifelinesOff(): void
    {
        $lifelines = self::lifelines('');

        Assert::false($lifelines->enabled());
        Assert::false($lifelines->accepts(''));
    }

    public function acceptsOnlyItsToken(): void
    {
        $lifelines = self::lifelines('f00d');

        Assert::true($lifelines->enabled());
        Assert::true($lifelines->accepts('f00d'));
        Assert::false($lifelines->accepts('f00'));
        Assert::false($lifelines->accepts('f00dd'));
        Assert::false($lifelines->accepts(''));
    }

    public function stopsOnlyWhenTheLastLifelineCloses(): void
    {
        $lifelines = self::lifelines('f00d');
        Assert::null($lifelines->stopReason());

        $lifelines->hold();
        $lifelines->hold();
        $lifelines->release();
        Assert::null($lifelines->stopReason());

        $lifelines->release();
        Assert::same($lifelines->stopReason(), 'The process that started Trap is gone: stopping.');
    }

    public function stopsWhenNoLifelineCameInTime(): void
    {
        $lifelines = self::lifelines('f00d', wait: 0.05);

        \usleep(60_000);

        Assert::same($lifelines->stopReason(), 'No lifeline came within 0.05 s: stopping.');
    }

    /**
     * Ctrl+C closes the lifelines with every other connection: Trap stops the way of the cancel.
     */
    public function aCancelKeepsClosedAndMissedLifelinesFromStoppingTrap(): void
    {
        $held = self::lifelines('f00d');
        $held->hold();
        $missed = self::lifelines('f00d', wait: 0.0);

        $held->cancel();
        $held->release();
        $missed->cancel();

        Assert::null($held->stopReason());
        Assert::null($missed->stopReason());
    }

    public function aLifelineThatCameInTimeKeepsTrapPastTheWait(): void
    {
        $lifelines = self::lifelines('f00d', wait: 0.05);
        $lifelines->hold();

        \usleep(60_000);

        Assert::null($lifelines->stopReason());
    }

    public function waitsForNoLifelineWhenTheyAreOff(): void
    {
        $lifelines = self::lifelines('', wait: 0.0);

        Assert::null($lifelines->stopReason());
    }

    public function refusesAReleaseOfNoLifeline(): never
    {
        Expect::exception(\LogicException::class);

        self::lifelines('f00d')->release();
    }

    private static function lifelines(string $token, float $wait = 60.0): Lifelines
    {
        $config = new Lifeline();
        $config->token = $token;
        $config->wait = $wait;

        return new Lifelines($config);
    }
}
