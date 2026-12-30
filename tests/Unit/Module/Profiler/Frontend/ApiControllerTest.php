<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Profiler\Frame\Payload;
use Buggregator\Trap\Module\Profiler\Frame\Type;
use Buggregator\Trap\Module\Profiler\Frontend\ApiController;
use Buggregator\Trap\Module\Profiler\Frontend\Mapper;
use Buggregator\Trap\Module\Profiler\Frontend\Message\Comparison;
use Buggregator\Trap\Module\Profiler\XHProf\ProfileBuilder;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(ApiController::class)]
#[Covers(Comparison::class)]
#[Test]
final class ApiControllerTest
{
    #[DataSet([null, 3], 'the default of 100')]
    #[DataSet(['1', 1], 'one')]
    #[DataSet(['5000', 3], 'more than 1000, read as 1000')]
    public function testComparisonShowsAtMostTheLimitOfFunctions(?string $limit, int $count): void
    {
        $answer = self::api()->profilerCompare('a', 'b', $limit);

        Assert::instanceOf($answer, Comparison::class);
        Assert::count($answer->jsonSerialize()['functions'], $count);
    }

    #[DataSet(['0'])]
    #[DataSet(['-1'])]
    #[DataSet(['ten'])]
    #[DataSet(['1.5'])]
    #[DataSet([''])]
    public function testComparisonRefusesALimitOfNoPositiveInteger(string $limit): void
    {
        $answer = self::api()->profilerCompare('a', 'b', $limit);

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 400);
    }

    public function testComparisonOfAnUnknownProfileIsNotFound(): void
    {
        $answer = self::api()->profilerCompare('a', 'nope');

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 404);
    }

    private static function api(): ApiController
    {
        $events = new EventStore();
        foreach (['a', 'b'] as $uuid) {
            $profile = (new ProfileBuilder())->createProfile(calls: [
                'main()' => ['ct' => 1, 'wt' => 100, 'cpu' => 0, 'mu' => 10, 'pmu' => 0],
                'main()==>foo' => ['ct' => 2, 'wt' => 60, 'cpu' => 0, 'mu' => 5, 'pmu' => 0],
                'foo==>bar' => ['ct' => 3, 'wt' => 20, 'cpu' => 0, 'mu' => 1, 'pmu' => 0],
            ]);
            $events->add(new Event($uuid, 'profiler', Payload::new(Type::XHProf, static fn() => $profile), 0.0));
        }

        return new ApiController(new Mapper(), $events);
    }
}
