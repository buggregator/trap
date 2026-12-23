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

    public function isCutOnlyWhenTheLastLifelineCloses(): void
    {
        $lifelines = self::lifelines('f00d');
        Assert::false($lifelines->isCut());

        $lifelines->hold();
        $lifelines->hold();
        $lifelines->release();
        Assert::false($lifelines->isCut());

        $lifelines->release();
        Assert::true($lifelines->isCut());
    }

    public function refusesAReleaseOfNoLifeline(): never
    {
        Expect::exception(\LogicException::class);

        self::lifelines('f00d')->release();
    }

    private static function lifelines(string $token): Lifelines
    {
        $config = new Lifeline();
        $config->token = $token;

        return new Lifelines($config);
    }
}
