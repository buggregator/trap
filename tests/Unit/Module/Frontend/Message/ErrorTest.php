<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Message;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\ErrorKind;
use Buggregator\Trap\Support\Match\PatternFailed;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(Error::class)]
#[Covers(ErrorKind::class)]
#[Test]
final class ErrorTest
{
    #[DataSet([400, 'invalid_argument'])]
    #[DataSet([404, 'not_found'])]
    #[DataSet([408, 'timeout'])]
    #[DataSet([409, 'limit_exceeded'])]
    #[DataSet([503, 'internal'])]
    #[DataSet([500, 'internal'])]
    #[DataSet([403, 'internal'], 'a status of no kind of its own')]
    public function testKindIsOfTheStatus(int $status, string $kind): void
    {
        Assert::same((new Error('Failed', $status))->jsonSerialize(), ['message' => 'Failed', 'code' => $status, 'kind' => $kind]);
    }

    public function testGivenKindWinsOverTheStatus(): void
    {
        Assert::same((new Error('Failed', 400, kind: ErrorKind::LimitExceeded))->jsonSerialize()['kind'], 'limit_exceeded');
    }

    public function testRefusalOfAPatternThatHitALimitExceedsTheLimit(): void
    {
        $refused = Error::refused(new PatternFailed('Backtrack limit exhausted'));

        Assert::same($refused->jsonSerialize(), ['message' => 'Backtrack limit exhausted', 'code' => 400, 'kind' => 'limit_exceeded']);
    }

    public function testRefusalOfAnArgumentIsAnInvalidArgument(): void
    {
        $refused = Error::refused(new \InvalidArgumentException('limit: a number'));

        Assert::same($refused->jsonSerialize(), ['message' => 'limit: a number', 'code' => 400, 'kind' => 'invalid_argument']);
        Assert::same($refused->httpCode(), 400);
    }

    public function testBodyWithAMessageGetsTheKindAfterTheCode(): void
    {
        $error = new Error('Timed out', 408, ['message' => 'Timed out', 'code' => 408, 'data' => [], 'meta' => ['has_more' => false]]);

        Assert::same(\json_encode($error), '{"message":"Timed out","code":408,"kind":"timeout","data":[],"meta":{"has_more":false}}');
    }

    public function testBodyOfAnotherShapeIsKept(): void
    {
        $error = Error::withBody(409, ['error' => 'Not paused', 'code' => 'not_paused']);

        Assert::same($error->jsonSerialize(), ['error' => 'Not paused', 'code' => 'not_paused']);
        Assert::same($error->message, 'Not paused');
    }
}
