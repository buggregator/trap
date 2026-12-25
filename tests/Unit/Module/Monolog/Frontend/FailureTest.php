<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Monolog\Frontend;

use Buggregator\Trap\Module\Monolog\Frontend\Failure;
use Buggregator\Trap\Server\Event\Event;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(Failure::class)]
#[Test]
final class FailureTest
{
    #[DataSet([['level_name' => 'ERROR'], 'app.ERROR: Disk full'])]
    #[DataSet([['level_name' => 'critical'], 'app.CRITICAL: Disk full'], 'a name in any case')]
    #[DataSet([['level' => 400], 'app.ERROR: Disk full'], 'the number of ERROR')]
    #[DataSet([['level' => 550.0], 'app.ERROR: Disk full'], 'a float number')]
    #[DataSet([['level_name' => 'WARNING', 'level' => 500], 'app.WARNING: Disk full'], 'a number over a name')]
    #[DataSet([['level' => 399], null])]
    #[DataSet([['level' => '500'], null], 'a number as a string')]
    #[DataSet([['level_name' => 'WARNING'], null])]
    #[DataSet([[], null], 'no level')]
    public function testTellsRecordsOfErrorLevels(array $level, ?string $failure): void
    {
        $event = new Event('e', 'monolog', $level + ['channel' => 'app', 'message' => 'Disk full'], 1.0);

        Assert::same((new Failure())->failure($event), $failure);
    }

    #[DataSet([42, 'app.ERROR: 42'])]
    #[DataSet([['code' => 7], 'app.ERROR: {"code":7}'], 'as JSON')]
    #[DataSet([true, 'app.ERROR: true'])]
    #[DataSet([['bad' => "\xff"], 'app.ERROR: {"bad":"�"}'], 'a broken byte replaced')]
    #[DataSet([['диск' => 'http://x/y'], 'app.ERROR: {"диск":"http://x/y"}'], 'letters and slashes as they are')]
    public function testShowsAMessageOfAnotherTypeAsJson(mixed $message, string $failure): void
    {
        $event = new Event('e', 'monolog', ['level_name' => 'ERROR', 'channel' => 'app', 'message' => $message], 1.0);

        Assert::same((new Failure())->failure($event), $failure);
    }

    #[DataSet([5, '5.ERROR: x'])]
    #[DataSet([1.5, '1.5.ERROR: x'])]
    #[DataSet([true, 'true.ERROR: x'])]
    #[DataSet([false, 'false.ERROR: x'])]
    #[DataSet([['app'], '.ERROR: x'], 'not a scalar')]
    public function testShowsAChannelOfAnotherTypeAsBuggregatorServer(mixed $channel, string $failure): void
    {
        $event = new Event('e', 'monolog', ['level_name' => 'ERROR', 'channel' => $channel, 'message' => 'x'], 1.0);

        Assert::same((new Failure())->failure($event), $failure);
    }

    public function testTellsOnlyMonologEvents(): void
    {
        Assert::null((new Failure())->failure(new Event('e', 'sentry', ['level_name' => 'ERROR'], 1.0)));
    }
}
