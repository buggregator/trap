<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Profile;

use Buggregator\Trap\Module\Profiler\Frame as ProfilerFrame;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Bootstrap;
use Buggregator\Trap\Server\Profile\ProfileReceivers;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(ProfileReceivers::class)]
#[Test]
final class ProfileReceiversTest
{
    public function testReceivesTheFormatsTheModulesBuild(): void
    {
        $receivers = self::receivers();
        $item = [
            'transaction' => ['id' => 'tx'],
            'profile' => [
                'frames' => [['function' => 'main']],
                'stacks' => [[0]],
                'samples' => [
                    ['stack_id' => 0, 'elapsed_since_start_ns' => 0],
                    ['stack_id' => 0, 'elapsed_since_start_ns' => 1000],
                ],
            ],
        ];

        Assert::true($receivers->accepts(ProfileReceivers::SENTRY));
        Assert::instanceOf($receivers->receive(ProfileReceivers::SENTRY, $item, new \DateTimeImmutable()), ProfilerFrame::class);
    }

    public function testDropsAnUnknownFormat(): void
    {
        $receivers = self::receivers();

        Assert::false($receivers->accepts('otlp'));
        Assert::null($receivers->receive('otlp', [], new \DateTimeImmutable()));
    }

    public function testNoModuleNoReceiver(): void
    {
        $container = Bootstrap::init()->finish();
        $receivers = new ProfileReceivers(new Modules($container, []), $container);

        Assert::false($receivers->accepts(ProfileReceivers::SENTRY));
    }

    private static function receivers(): ProfileReceivers
    {
        $container = Bootstrap::init()->finish();
        $container->set(new Modules($container));

        return $container->get(ProfileReceivers::class);
    }
}
