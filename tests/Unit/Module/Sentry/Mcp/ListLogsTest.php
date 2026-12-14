<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Sentry\Mcp\ListLogs;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(ListLogs::class)]
#[Test]
final class ListLogsTest
{
    private const TRACE = '5b8efff798038103d269b633813fc60c';

    private Trap $trap;
    private EventStore $events;
    private TelemetryStore $telemetry;
    private ListLogs $tool;
    private float $now;

    #[BeforeTest]
    public function createTrap(): void
    {
        $this->trap = new Trap();
        $this->events = $this->trap->get(EventStore::class);
        $this->telemetry = $this->trap->get(TelemetryStore::class);
        $this->tool = $this->trap->get(ListLogs::class);
        // A whole millisecond, so that the listed times are exact
        $this->now = \floor(\microtime(true) * 1000) / 1000;
    }

    public function testIsReadOnlyToolOfTheSentryModule(): void
    {
        $tool = $this->trap->get(Tools::class)->get('logs_list');

        Assert::instanceOf($tool, ListLogs::class);
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
        Assert::string($tool->description())->contains('`event_get`')->notContains('get_event')->contains('trace_get');
        Assert::same(\array_keys($tool->inputSchema()['properties']), [
            'source', 'level', 'channel', 'service', 'trace_id', 'span_id', 'search', 'project', 'from', 'to', 'limit',
            'offset',
        ]);
    }

    public function testListsEverySourceNewestFirst(): void
    {
        $this->fill();

        $result = $this->tool->call([]);

        Assert::same(\array_column($result['logs'], 'id'), ['o1', 'm2', 's1', 'm1', 'old']);
        Assert::same($result['total'], 5);
        Assert::same(JsonSchema::errors($result, (array) $this->tool->outputSchema()), []);
    }

    public function testLineOfAMonologRecord(): void
    {
        $this->fill();

        $line = $this->tool->call(['source' => 'monolog'])['logs'][0];

        Assert::same($line, [
            'source' => 'monolog',
            'id' => 'm2',
            'level' => 'warn',
            'level_name' => 'WARNING',
            'body' => 'Disk almost full',
            'channel' => 'app',
            'service_name' => null,
            'trace_id' => self::TRACE,
            'span_id' => null,
            'timestamp' => $this->now - 100,
            'project' => 'shop',
            'attributes' => ['context' => ['trace_id' => self::TRACE, 'disk' => '/dev/sda1'], 'extra' => ['host' => 'web-1']],
        ]);
    }

    public function testLineOfASentryLog(): void
    {
        $this->fill();

        $line = $this->tool->call(['source' => 'sentry', 'level' => 'fatal'])['logs'][0];

        Assert::same(
            [$line['id'], $line['level'], $line['level_name'], $line['channel'], $line['service_name'], $line['span_id']],
            ['s1', 'fatal', 'critical', null, 'checkout', 'a1b2c3d4e5f60718'],
        );
        Assert::same($line['attributes'], ['order.id' => ['type' => 'integer', 'value' => 4242]]);
    }

    #[DataSet([['source' => 'sentry, OTEL'], ['o1', 's1', 'old']], 'source as a comma list')]
    #[DataSet([['source' => ['sentry', 'otel']], ['o1', 's1', 'old']], 'source as a list')]
    #[DataSet([['level' => ['warn', 'fatal']], ['m2', 's1']], 'level as a list')]
    #[DataSet([['level' => 'warn,fatal'], ['m2', 's1']], 'level as a comma list')]
    #[DataSet([['channel' => 'app'], ['m2', 'm1']], 'channel')]
    #[DataSet([['service' => 'checkout'], ['s1']], 'service')]
    #[DataSet([['trace_id' => self::TRACE], ['m2', 's1']], 'the logs of one request from every source')]
    #[DataSet([['span_id' => 'a1b2c3d4e5f60718'], ['s1']], 'span leaves out Monolog')]
    #[DataSet([['project' => 'billing'], ['o1']], 'project')]
    #[DataSet([['search' => 'DISK FULL'], ['m2', 'm1']], 'every word in any case')]
    #[DataSet([['search' => '"disk full"'], ['m1']], 'a quoted phrase')]
    #[DataSet([['search' => 'sda1'], ['m2']], 'a value of the context')]
    #[DataSet([['search' => '4242'], ['s1']], 'a number value of the attributes')]
    #[DataSet([['search' => 'order.id'], []], 'not a key')]
    #[DataSet([['from' => '1h'], ['o1', 'm2', 's1', 'm1']], 'a duration back from now')]
    #[DataSet([['channel' => '', 'search' => ' '], ['o1', 'm2', 's1', 'm1', 'old']], 'empty strings filter nothing')]
    public function testFilters(array $arguments, array $ids): void
    {
        $this->fill();

        Assert::same(\array_column($this->tool->call($arguments)['logs'], 'id'), $ids);
    }

    public function testPagesWithOffsetUnderTheTimeOfTheFirstLine(): void
    {
        $this->fill();
        $page = $this->tool->call(['limit' => 2]);
        $this->addLogs(new Log('new', 'shop', 'info', 'Later', $this->now, Source::Otel));

        $next = $this->tool->call(['limit' => 2, 'offset' => 2, 'to' => $page['logs'][0]['timestamp']]);

        Assert::same(\array_column($page['logs'], 'id'), ['o1', 'm2']);
        Assert::same(\array_column($next['logs'], 'id'), ['s1', 'm1']);
        Assert::same($next['total'], 5);
    }

    public function testPagesThroughLinesOfOneMillisecond(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->addLogs(new Log("s$i", 'shop', 'info', 'Batch', 1_700_000_000.5, Source::Sentry));
        }

        $ids = [];
        foreach ([0, 2, 4] as $offset) {
            $ids = [...$ids, ...\array_column($this->tool->call(['limit' => 2, 'offset' => $offset])['logs'], 'id')];
        }

        Assert::same($ids, ['s4', 's3', 's2', 's1', 's0']);
    }

    #[DataSet([1_700_000_000.1239994], 'at the end of its millisecond')]
    #[DataSet([1_700_000_000.2229996], 'at the start of its millisecond')]
    #[DataSet([1_700_000_000.0], 'a whole second')]
    #[DataSet([0.0], 'the start of 1970')]
    #[DataSet([253_402_300_799.0], 'the last second of the year 9999')]
    public function testListedTimeAsFromOrToTakesItsLine(float $time): void
    {
        $this->addLogs(new Log('t1', 'shop', 'info', 'x', $time, Source::Otel));
        // As a client gets it and sends it back: through JSON
        $json = \json_encode($this->tool->call([]), \JSON_THROW_ON_ERROR);
        $listed = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['logs'][0]['timestamp'];

        Assert::same($this->tool->call(['from' => $listed, 'to' => $listed])['total'], 1);
    }

    #[DataSet([-1.5])]
    #[DataSet([253_402_300_799.5])]
    #[DataSet([1e20])]
    #[DataSet([1e300])]
    public function testTimeOutOfTheDateRangeIsNone(float $time): void
    {
        $this->addLogs(new Log('t1', 'shop', 'info', 'x', $time, Source::Otel));

        $this->addLogs(new Log('t2', 'shop', 'info', 'y', $this->now - 10, Source::Otel));

        Assert::same(\array_column($this->tool->call([])['logs'], 'timestamp', 'id')['t1'], null);
        Assert::same(\array_column($this->tool->call([])['logs'], 'id'), ['t2', 't1']);
        Assert::same(\array_column($this->tool->call(['to' => '1s'])['logs'], 'id'), ['t2']);
    }

    public function testLimitsToFiftyByDefault(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->addLogs(new Log("l$i", 'shop', 'info', 'Tick', $this->now - 60 + $i, Source::Otel));
        }

        $result = $this->tool->call([]);

        Assert::count($result['logs'], 50);
        Assert::same($result['logs'][0]['id'], 'l59');
        Assert::same($result['total'], 60);
    }

    public function testTimestampInUnixSecondsAsEveryToolListsIt(): void
    {
        $this->addLogs(new Log('t1', 'shop', 'info', 'x', 1_700_000_000.123456, Source::Otel));

        $result = $this->tool->call([]);

        Assert::same($result['logs'][0]['timestamp'], 1_700_000_000.123456);
        Assert::string(\json_encode($result, \JSON_THROW_ON_ERROR))->contains('"timestamp":1700000000.123456');
    }

    public function testLineWithoutTimeComesLastAndIsOutOfAnyTimeRange(): void
    {
        $this->addLogs(new Log('t0', 'shop', 'info', 'Timeless', null, Source::Sentry));
        $this->addLogs(new Log('t1', 'shop', 'info', 'Timed', $this->now - 10, Source::Sentry));

        Assert::same(\array_column($this->tool->call([])['logs'], 'timestamp', 'id')['t0'], null);
        Assert::same(\array_column($this->tool->call([])['logs'], 'id'), ['t1', 't0']);
        Assert::same(\array_column($this->tool->call(['from' => '1w'])['logs'], 'id'), ['t1']);
    }

    #[DataSet([['source' => 'syslog'], '`source` must name one or more of: monolog, sentry, otel; got `syslog`.'], 'unknown source')]
    #[DataSet([['level' => ['warn', 'warning']], '`level` must name one or more of: trace, debug, info, warn, error, fatal; got `warning`.'], 'unknown level')]
    #[DataSet([['source' => ' , '], '`source` must name one or more of: monolog, sentry, otel.'], 'no source')]
    #[DataSet([['offset' => -1], '`offset` must be an integer from 0 to ' . \PHP_INT_MAX . '.'], 'negative offset')]
    #[DataSet([['level' => []], '`level` must be a string or a non-empty list of strings.'], 'empty level list')]
    #[DataSet([['channel' => ['app']], '`channel` must be a string.'], 'channel not a string')]
    #[DataSet([['limit' => 201], '`limit` must be an integer from 1 to 200.'], 'limit over the maximum')]
    #[DataSet([['limit' => 0], '`limit` must be an integer from 1 to 200.'], 'limit of zero')]
    #[DataSet([['from' => '1h', 'to' => '2h'], '`from` is later than `to`.'], 'from later than to')]
    public function testRejectsInvalidArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        $this->tool->call($arguments);
    }

    /**
     * Monolog records m1, m2, and Sentry `old`, s1 and OpenTelemetry o1 logs, from the oldest:
     * old (2 h ago), m1, s1, m2, o1.
     */
    private function fill(): void
    {
        $this->addLogs(new Log('old', 'shop', 'info', 'Started', $this->now - 7200, Source::Sentry));
        $this->events->add(new Event('m1', 'monolog', [
            'message' => 'Disk full',
            'level_name' => 'ERROR',
            'channel' => 'app',
            'context' => [],
            'extra' => [],
        ], $this->now - 300, 'shop', facets: [Facets::LEVEL => ['error']]));
        $this->addLogs(new Log(
            's1',
            'shop',
            'critical',
            'Payment failed',
            $this->now - 200,
            Source::Sentry,
            self::TRACE,
            'a1b2c3d4e5f60718',
            service: 'checkout',
            attributes: ['order.id' => ['type' => 'integer', 'value' => 4242]],
        ));
        $this->events->add(new Event('m2', 'monolog', [
            'message' => 'Disk almost full',
            'level_name' => 'WARNING',
            'channel' => 'app',
            'context' => ['trace_id' => self::TRACE, 'disk' => '/dev/sda1'],
            'extra' => ['host' => 'web-1'],
        ], $this->now - 100, 'shop', facets: [Facets::TRACE => [self::TRACE], Facets::LEVEL => ['warning']]));
        $this->addLogs(new Log('o1', 'billing', 'info', 'Invoice sent', $this->now - 10, Source::Otel, service: 'billing'));
    }

    private function addLogs(Log ...$logs): void
    {
        foreach ($logs as $log) {
            $batch = new Batch($log->project);
            $batch->logs[] = $log;
            $this->telemetry->add($batch);
        }
    }
}
