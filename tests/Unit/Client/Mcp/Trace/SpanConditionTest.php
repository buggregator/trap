<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Trace\SpanCondition;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(SpanCondition::class)]
final class SpanConditionTest
{
    /**
     * @return iterable<string, array{\Closure(): SpanCondition}>
     */
    public static function provideRefusedConditions(): iterable
    {
        yield 'no field' => [static fn(): SpanCondition => new SpanCondition()];
        yield 'empty op' => [static fn(): SpanCondition => new SpanCondition(op: '')];
        yield 'empty list' => [static fn(): SpanCondition => new SpanCondition(description: [])];
        yield 'empty string in a list' => [static fn(): SpanCondition => new SpanCondition(op: ['db', ''])];
        yield 'map as a list' => [static fn(): SpanCondition => new SpanCondition(op: ['a' => 'db'])];
        yield 'unknown source' => [static fn(): SpanCondition => new SpanCondition(source: 'jaeger')];
        yield 'unknown peer type' => [static fn(): SpanCondition => new SpanCondition(peerType: ['db', 'grpc'])];
        yield 'empty attributes' => [static fn(): SpanCondition => new SpanCondition(attributes: [])];
        yield 'empty attribute value' => [static fn(): SpanCondition => new SpanCondition(attributes: ['db.system' => ''])];
        yield 'boolean attribute value' => [static fn(): SpanCondition => new SpanCondition(attributes: ['db.system' => true])];
        yield 'unknown key' => [static fn(): SpanCondition => SpanCondition::fromArray(['name' => 'x'])];
        yield 'empty array' => [static fn(): SpanCondition => SpanCondition::fromArray([])];
        yield 'is_error as a list' => [static fn(): SpanCondition => SpanCondition::fromArray(['is_error' => [true]])];
        yield 'op as a boolean' => [static fn(): SpanCondition => SpanCondition::fromArray(['op' => true])];
        yield 'source as a number' => [static fn(): SpanCondition => SpanCondition::fromArray(['source' => 1])];
        yield 'attributes as a string' => [static fn(): SpanCondition => SpanCondition::fromArray(['attributes' => 'x'])];
    }

    public function sendsTheFieldsByTheKeysOfTheContract(): void
    {
        $condition = new SpanCondition(
            op: 'db.sql.query',
            description: ['SELECT*', 42],
            serviceName: 'shop',
            source: 'Sentry',
            peerType: ['db', 'cache'],
            isError: false,
            attributes: ['db.system' => 'mysql', 'db.port' => [3306, 3307]],
        );

        Assert::same($condition->toArray(), [
            'op' => 'db.sql.query',
            'description' => ['SELECT*', 42],
            'service_name' => 'shop',
            'source' => 'sentry',
            'peer_type' => ['db', 'cache'],
            'is_error' => false,
            'attributes' => ['db.system' => 'mysql', 'db.port' => [3306, 3307]],
        ]);
    }

    public function arrayFormIsCheckedAlike(): void
    {
        $fields = ['op' => 'db*', 'service_name' => 'shop', 'peer_type' => 'db', 'is_error' => true, 'attributes' => ['a' => 1]];

        Assert::same(SpanCondition::fromArray($fields)->toArray(), $fields);
    }

    #[DataProvider('provideRefusedConditions')]
    public function refusesWhatTheServerWould(\Closure $build): never
    {
        Expect::exception(\InvalidArgumentException::class);

        $build();
    }
}
