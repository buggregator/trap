<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Support\Match;

use Buggregator\Trap\Support\Match\FieldValue;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(FieldValue::class)]
#[Test]
final class FieldValueTest
{
    #[DataSet(['error', 'ERROR', true], 'a string in any case')]
    #[DataSet(['err', 'error', false], 'the whole value')]
    #[DataSet(['*@example.com', 'ann@example.com', true], 'a wildcard')]
    #[DataSet(['42', 42, true], 'a number as a string')]
    #[DataSet(['4.5', 4.5, true], 'a float as a string')]
    #[DataSet(['true', true, true], 'true')]
    #[DataSet(['false', false, true], 'false')]
    #[DataSet(['true', false, false], 'false is not true')]
    #[DataSet(['false', true, false], 'true is not false')]
    #[DataSet([200, 200.0, true], 'an equal number')]
    #[DataSet([200, '200', true], 'a numeric string')]
    #[DataSet([200, 201, false], 'another number')]
    #[DataSet([1, true, false], 'not a boolean')]
    #[DataSet([200, 'ok', false], 'not a number')]
    #[DataSet([0, 'ok', false], 'not a number, though zero as a float')]
    public function testChecksAValue(int|float|string $expected, bool|int|float|string $value, bool $passes): void
    {
        Assert::same(FieldValue::check($expected)($value), $passes);
    }
}
