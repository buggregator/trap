<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Sentry\Mcp\GetServiceMap;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Peer;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(GetServiceMap::class)]
#[Test]
final class GetServiceMapTest
{
    private const T1 = '5b8efff798038103d269b633813fc60c';

    public function testDrawsServicesTheirCallsAndExampleTraces(): void
    {
        $now = \microtime(true);
        $store = new TelemetryStore();
        $store->add(self::shop($now - 100));

        $map = (new GetServiceMap($store))->call([]);

        Assert::same(
            \array_map(static fn(array $node): array => [$node['id'], $node['label'], $node['kind'], $node['request_count']], $map['nodes']),
            [['billing', 'billing', 'service', 1], ['shop-api', 'shop-api', 'service', 1], ['pg', 'DB: pg', 'external', 1]],
        );
        Assert::same(
            \array_map(static fn(array $edge): array => [$edge['source'], $edge['target'], $edge['op_type'], $edge['error_count']], $map['edges']),
            [['billing', 'pg', 'db', 0], ['shop-api', 'billing', 'http', 1]],
        );
        Assert::same($map['edges'][1], [
            'source' => 'shop-api',
            'target' => 'billing',
            'op_type' => 'http',
            'request_count' => 1,
            'error_count' => 1,
            'error_rate' => 1.0,
            'rpm' => \round(1 / 60, 3),
            'avg_duration_ms' => 700.0,
            'p95_duration_ms' => 700.0,
            'trace_count' => 1,
            'traces' => [['trace_id' => self::T1, 'timestamp' => $now - 99.8, 'duration_ms' => 700.0, 'is_error' => true]],
        ]);
        Assert::false(isset($map['nodes'][0]['buckets']), 'No time buckets for an agent.');
        Assert::true(\abs($map['from_timestamp'] - ($now - 3600.0)) < 1.0);
        Assert::true($map['to_timestamp'] >= $now);
    }

    public function testDrawsAnEmptyMapWithoutCalls(): void
    {
        $map = (new GetServiceMap(new TelemetryStore()))->call([]);

        Assert::same([$map['nodes'], $map['edges']], [[], []]);
        Assert::true(\abs($map['to_timestamp'] - $map['from_timestamp'] - 3600.0) < 1.0, 'The last hour up to now.');
    }

    public function testListsAFewTracesOfAnEdgeTheFailedFirst(): void
    {
        $now = \microtime(true);
        $store = new TelemetryStore();
        $batch = new Batch('shop');
        foreach (\range(1, 5) as $i) {
            $batch->spans[] = new Span('shop', "trace$i", "s$i", null, null, 'db', 'SELECT', $i % 2 === 0 ? 'internal_error' : 'ok', $now - 100 + $i, $now - 99 + $i, Source::Sentry, 'shop-api', new Peer('db', 'pg'));
        }
        $store->add($batch);

        $edge = (new GetServiceMap($store))->call([])['edges'][0];

        Assert::same($edge['trace_count'], 5);
        Assert::same(\array_column($edge['traces'], 'trace_id'), ['trace4', 'trace2', 'trace5']);
        Assert::same(\array_column($edge['traces'], 'is_error'), [true, true, false]);
    }

    public function testTakesTheProjectsAndThePeriodAsked(): void
    {
        $now = \microtime(true);
        $store = new TelemetryStore();
        $store->add(self::shop($now - 7200, trace: 'old'));
        $store->add(self::shop($now - 100, 'admin', 'admin-api', 'new'));
        $tool = new GetServiceMap($store);
        $sources = static function (array $arguments) use ($tool): array {
            $sources = \array_values(\array_unique(\array_column($tool->call($arguments)['edges'], 'source')));
            \sort($sources);
            return $sources;
        };

        Assert::same($sources([]), ['admin-api', 'billing'], 'The last hour by default.');
        Assert::same($sources(['from' => '3h']), ['admin-api', 'billing', 'shop-api']);
        Assert::same($sources(['from' => '3h', 'project' => 'shop']), ['billing', 'shop-api']);
        Assert::same($sources(['from' => '3h', 'project' => ['shop', 'admin']]), ['admin-api', 'billing', 'shop-api']);
        Assert::same($sources(['to' => $now - 3600.0]), ['billing', 'shop-api'], 'Only `to`: no start of the period.');
        // `from: 0` has no start: the period the rates are of starts at the earliest request
        $all = $tool->call(['from' => 0]);
        Assert::true(\abs($all['from_timestamp'] - ($now - 7200)) < 0.001);
        Assert::true($all['edges'][0]['rpm'] > 0.0);
    }

    public function testTakesInATraceWhoseOwnTimestampIsPassedBack(): void
    {
        $store = new TelemetryStore();
        // Unix seconds a float may not hold as the microseconds it was rounded to
        $start = 1766600000.123456789;
        $batch = new Batch('shop');
        $batch->spans[] = new Span('shop', self::T1, 's1', null, null, 'db', 'SELECT', 'ok', $start, $start + 0.4125, Source::Sentry, 'shop-api', new Peer('db', 'pg'));
        $store->add($batch);
        $tool = new GetServiceMap($store);

        $edge = $tool->call(['from' => 0])['edges'][0];
        $timestamp = $edge['traces'][0]['timestamp'];

        // Durations to a microsecond, as the contract has them
        Assert::same([$edge['avg_duration_ms'], $edge['p95_duration_ms'], $edge['traces'][0]['duration_ms']], [412.5, 412.5, 412.5]);

        Assert::count($tool->call(['from' => $timestamp])['edges'], 1);
        Assert::count($tool->call(['to' => $timestamp])['edges'], 1);
        // A microsecond before the call: it is left out
        Assert::count($tool->call(['to' => $timestamp - 0.000001])['edges'], 0);
        Assert::same($tool->call(['from' => 0, 'to' => 1766600001.5])['to_timestamp'], 1766600001.5);
    }

    public function testCapsAnAbsurdDurationAtAYear(): void
    {
        $store = new TelemetryStore();
        $batch = new Batch('shop');
        $batch->spans[] = new Span('shop', self::T1, 's1', null, null, 'db', 'SELECT', 'ok', 1.0, 1e306, Source::Sentry, 'shop-api', new Peer('db', 'pg'));
        $store->add($batch);

        $edge = (new GetServiceMap($store))->call(['from' => 0])['edges'][0];

        Assert::same([$edge['avg_duration_ms'], $edge['traces'][0]['duration_ms']], [(float) Span::MAX_DURATION_MS, (float) Span::MAX_DURATION_MS]);
        Assert::string(\json_encode($edge, \JSON_THROW_ON_ERROR))->contains('"duration_ms"');
    }

    public function testOutputSchemaIsThatOfTheContract(): void
    {
        $spec = \json_decode(
            (string) \file_get_contents(\dirname(__DIR__, 5) . '/spec/mcp/schemas/service_map_get.output.json'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        unset($spec['$schema'], $spec['$id'], $spec['title']);

        Assert::same((new GetServiceMap(new TelemetryStore()))->outputSchema(), $spec);
    }

    public function testOutputFitsItsSchema(): void
    {
        $now = \microtime(true);
        $store = new TelemetryStore();
        $store->add(self::shop($now - 100));
        $tool = new GetServiceMap($store);

        Assert::same(JsonSchema::errors($tool->call([]), (array) $tool->outputSchema()), []);
        Assert::same(JsonSchema::errors((new GetServiceMap(new TelemetryStore()))->call([]), (array) $tool->outputSchema()), []);
    }

    public function testOutputSchemaDescribesItsTimes(): void
    {
        $schema = (new GetServiceMap(new TelemetryStore()))->outputSchema();
        $trace = $schema['properties']['edges']['items']['properties']['traces']['items']['properties'];

        Assert::string($schema['properties']['from_timestamp']['description'])->contains('starts');
        Assert::string($trace['timestamp']['description'])->contains('earliest call');
    }

    #[DataSet([['project' => []], '`project` must be a string or a non-empty list'])]
    #[DataSet([['project' => ''], '`project` has an empty string'])]
    #[DataSet([['from' => 'soon'], '`from` must be a timestamp'])]
    #[DataSet([['from' => '1h', 'to' => '2h'], '`from` is later than `to`'])]
    public function testRefusesBadArguments(array $arguments, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        (new GetServiceMap(new TelemetryStore()))->call($arguments);
    }

    /**
     * A request of `<service>` calling `billing` over HTTP, the call failed; billing writes to `pg`.
     */
    private static function shop(float $start, string $project = 'shop', string $service = 'shop-api', string $trace = self::T1): Batch
    {
        $batch = new Batch($project);
        $batch->transactions = [
            new Transaction('pay-txn', $project, $trace, 'pay', 'http', 'POST /pay', 'http.server', 'ok', $start + 0.3, $start + 0.8, Source::Otel, 'billing', ['otel.kind' => 'server']),
            new Transaction('root', $project, $trace, 'r1', null, 'GET /orders', 'http.server', 'ok', $start, $start + 1, Source::Sentry, $service),
        ];
        $batch->spans = [
            new Span($project, $trace, 'http', 'r1', 'root', 'http.client', 'POST http://billing/pay', 'internal_error', $start + 0.2, $start + 0.9, Source::Sentry, $service, new Peer('http', 'billing')),
            new Span($project, $trace, 'db', 'pay', null, 'db', 'INSERT', 'ok', $start + 0.4, $start + 0.5, Source::Otel, 'billing', new Peer('db', 'pg')),
        ];

        return $batch;
    }
}
