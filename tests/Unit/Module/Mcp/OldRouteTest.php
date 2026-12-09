<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(OldRoute::class)]
final class OldRouteTest
{
    public function testInputSchemaTakesTheOldArgumentNames(): void
    {
        $route = new OldRoute('delete_event', ['id' => 'uuid', 'ids' => 'uuids']);
        $schema = [
            'type' => 'object',
            'properties' => [
                'uuid' => ['type' => 'string'],
                'uuids' => ['type' => 'array'],
                'max_length' => ['type' => 'integer'],
            ],
            'required' => ['uuid', 'max_length'],
            'additionalProperties' => false,
        ];

        $old = $route->inputSchema($schema);

        Assert::same($old, [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string'],
                'ids' => ['type' => 'array'],
                'max_length' => ['type' => 'integer'],
            ],
            'required' => ['id', 'max_length'],
            'additionalProperties' => false,
        ]);
    }

    public function testInputSchemaWithoutPropertiesIsKept(): void
    {
        $schema = ['type' => 'object', 'properties' => new \stdClass()];

        Assert::same((new OldRoute('old', ['id' => 'uuid']))->inputSchema($schema), $schema);
    }

    public function testArgumentsTakeTheNewNames(): void
    {
        $route = new OldRoute('get_event', ['id' => 'uuid']);

        $arguments = $route->arguments(['id' => 'abc', 'max_length' => 100, 0 => 'x']);

        Assert::same($arguments, ['uuid' => 'abc', 'max_length' => 100, 0 => 'x']);
    }

    public function testArgumentsOfARouteWithoutRenamesAreKept(): void
    {
        Assert::same((new OldRoute('clear_events'))->arguments(['type' => 'monolog']), ['type' => 'monolog']);
    }

    public function testResultIsMapped(): void
    {
        $route = new OldRoute('pin_event', result: static fn(array $result): array => ['id' => $result['uuid']]);

        Assert::same($route->result(['uuid' => 'abc', 'is_pinned' => true]), ['id' => 'abc']);
    }

    public function testTextResultPassesThrough(): void
    {
        $route = new OldRoute('get_event', result: static fn(array $result): array => []);

        Assert::same($route->result('text'), 'text');
    }

    public function testResultWithoutMapperIsKept(): void
    {
        Assert::same((new OldRoute('clear_events'))->result(['deleted' => 2]), ['deleted' => 2]);
    }

    public function testMessageNamesTheOldArguments(): void
    {
        $route = new OldRoute('delete_event', ['id' => 'uuid', 'ids' => 'uuids']);

        Assert::same(
            $route->message('Pass either `uuid`, the UUID of one event, or `uuids`, a list of them.'),
            'Pass either `id`, the UUID of one event, or `ids`, a list of them.',
        );
    }

    public function testMessageOfARouteWithoutRenamesIsKept(): void
    {
        Assert::same((new OldRoute('clear_events'))->message('`since` must be a `cursor`.'), '`since` must be a `cursor`.');
    }
}
