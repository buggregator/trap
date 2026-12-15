<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Tool\ClearEvents;
use Buggregator\Trap\Module\Mcp\Tool\Scan;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Sentry\Mcp\ListLogs;
use Buggregator\Trap\Module\Sentry\Mcp\LogJournal;
use Buggregator\Trap\Module\Sentry\Mcp\LogLineFilter;
use Buggregator\Trap\Server\Config\Telemetry;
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
#[Covers(LogJournal::class)]
#[Covers(LogLineFilter::class)]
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
        Assert::string($tool->description())->contains('`event_get`')->contains('trace_get')->contains('`logs_wait`');
        Assert::same(\array_keys($tool->inputSchema()['properties']), [
            'since', 'source', 'level', 'channel', 'service', 'trace_id', 'span_id', 'project', 'from', 'to', 'search',
            'regex', 'order', 'limit',
        ]);
    }

    public function testListsEverySourceInTheOrderTheyWereAdded(): void
    {
        $this->fill();

        $result = $this->tool->call([]);

        Assert::same(self::ids($result), ['old', 'm1', 's1', 'm2', 'o1']);
        Assert::same($result['total'], 5);
        Assert::false($result['has_more']);
        Assert::same(JsonSchema::errors($result, (array) $this->tool->outputSchema()), []);
    }

    public function testNewestSortsByTimestampWithLinesWithoutOneLast(): void
    {
        $this->addLogs(new Log('t0', 'shop', 'info', 'Timeless', null, Source::Sentry));
        // A batching exporter: a line made earlier, added later
        $this->addLogs(new Log('late', 'shop', 'info', 'Late', $this->now - 50, Source::Otel));
        $this->addLogs(new Log('t1', 'shop', 'info', 'Timed', $this->now - 10, Source::Sentry));
        $this->addLogs(new Log('t2', 'shop', 'info', 'Early', $this->now - 100, Source::Otel));

        $result = $this->tool->call(['order' => 'newest', 'limit' => 3]);

        Assert::same(self::ids($result), ['t1', 'late', 't2']);
        Assert::true($result['has_more']);
        Assert::same($result['total'], 4);
        Assert::same($result['cursor'], $this->tool->call(['limit' => 0])['cursor']);
        Assert::same(self::ids($this->tool->call(['order' => 'newest'])), ['t1', 'late', 't2', 't0']);
    }

    public function testCursorCoversBothStores(): void
    {
        $this->fill();
        $cursor = $this->tool->call(['limit' => 0])['cursor'];

        $this->addLogs(new Log('o2', 'shop', 'info', 'Later', $this->now, Source::Otel));
        $this->events->add(self::record('m3', 'Later still', $this->now));
        $this->addLogs(new Log('s2', 'shop', 'info', 'Last', $this->now, Source::Sentry));
        $result = $this->tool->call(['since' => $cursor]);

        Assert::string($cursor)->startsWith('l.');
        Assert::same(self::ids($result), ['o2', 'm3', 's2']);
        Assert::same($result['total'], 8);
        Assert::same(self::ids($this->tool->call(['since' => $result['cursor']])), []);
    }

    public function testPagesThroughTheStreamWithTheCursor(): void
    {
        $this->fill();

        $ids = [];
        $since = '';
        $pages = 0;
        do {
            $page = $this->tool->call(['since' => $since, 'limit' => 2]);
            $ids = [...$ids, ...self::ids($page)];
            $since = $page['cursor'];
            ++$pages;
        } while ($page['has_more']);

        Assert::same($ids, ['old', 'm1', 's1', 'm2', 'o1']);
        Assert::same($pages, 3);
    }

    public function testLimitZeroGivesTheCursorOfNowAndTheCountOfTheStream(): void
    {
        $this->fill();

        $result = $this->tool->call(['limit' => 0, 'order' => 'oldest']);

        Assert::same($result['logs'], []);
        Assert::same($result['total'], 5);
        Assert::same($result['cursor'], 'l.' . $this->trap->get(LogJournal::class)->id . ':5');
        Assert::false($result['has_more']);
    }

    public function testLimitZeroTakesNoOtherArgument(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(
            '`limit: 0` returns only the cursor of the latest line and takes no other argument; got `source`.',
        );

        $this->tool->call(['limit' => 0, 'source' => 'otel']);
    }

    public function testRecordReplacedInPlaceIsListedAgainWithTheSameId(): void
    {
        $this->events->add(self::record('m1', 'Health: starting', $this->now - 5, replaceKey: 'health'));
        $this->addLogs(new Log('o1', 'shop', 'info', 'Between', $this->now, Source::Otel));
        $cursor = $this->tool->call([])['cursor'];

        $this->events->add(self::record('m2', 'Health: ok', $this->now, replaceKey: 'health', level: 'WARNING'));
        $result = $this->tool->call(['since' => $cursor]);

        Assert::same(self::ids($result), ['m1']);
        Assert::same([$result['logs'][0]['body'], $result['logs'][0]['level']], ['Health: ok', 'warn']);
        Assert::same(self::ids($this->tool->call([])), ['o1', 'm1']);
    }

    public function testDeletedRecordIsGone(): void
    {
        $this->fill();

        $this->events->delete('m1');

        Assert::same(self::ids($this->tool->call([])), ['old', 's1', 'm2', 'o1']);
        Assert::same($this->tool->call(['limit' => 0])['total'], 4);
    }

    #[DataSet([[]], 'all the events')]
    #[DataSet([['type' => 'monolog']], 'the Monolog records')]
    public function testRecordsRemovedByEventsClearAreGone(array $arguments): void
    {
        $this->fill();
        $cursor = $this->tool->call(['limit' => 0])['cursor'];

        $this->trap->get(ClearEvents::class)->call($arguments);
        $this->events->add(self::record('m3', 'After the clear', $this->now));

        Assert::same(self::ids($this->tool->call([])), ['old', 's1', 'o1', 'm3']);
        Assert::same(self::ids($this->tool->call(['since' => $cursor])), ['m3']);
        Assert::same($this->tool->call(['limit' => 0])['total'], 4);
    }

    public function testLinesClearedWithTheirProjectAreGoneAndNewOnesListed(): void
    {
        $this->fill();
        $cursor = $this->tool->call(['limit' => 0])['cursor'];

        $this->telemetry->clear('shop');
        $this->addLogs(new Log('s2', 'shop', 'info', 'After the clear', $this->now, Source::Sentry));

        Assert::same(self::ids($this->tool->call([])), ['m1', 'm2', 'o1', 's2']);
        Assert::same(self::ids($this->tool->call(['since' => $cursor])), ['s2']);
        Assert::same($this->tool->call(['limit' => 0])['total'], 4);
    }

    public function testLogPushedOutOfTheStoreIsGone(): void
    {
        $trap = new Trap();
        $config = new Telemetry();
        $config->maxLogs = 10;
        $trap->container->set(new TelemetryStore($config));
        $tool = $trap->get(ListLogs::class);
        $store = $trap->get(TelemetryStore::class);

        for ($i = 0; $i < 11; ++$i) {
            $batch = new Batch('shop');
            $batch->logs[] = new Log("l$i", 'shop', 'info', 'Tick', $this->now, Source::Otel);
            $store->add($batch);
        }

        Assert::same(self::ids($tool->call([])), ['l2', 'l3', 'l4', 'l5', 'l6', 'l7', 'l8', 'l9', 'l10']);
    }

    public function testTimeLimitEndsTheCallWithACursorThatGoesOn(): void
    {
        $this->fill();
        $tool = new ListLogs($this->trap->get(LogJournal::class), new Scan(0.0));

        $first = $tool->call(['source' => 'monolog']);
        $next = $tool->call(['source' => 'monolog', 'since' => $first['cursor']]);

        Assert::same(self::ids($first), []);
        Assert::true($first['has_more']);
        Assert::same($first['total'], 0);
        Assert::same($first['cursor'], 'l.' . $this->trap->get(LogJournal::class)->id . ':1');
        Assert::same(self::ids($next), ['m1']);
        Assert::true($next['has_more']);
    }

    #[DataSet([['source' => 'sentry, OTEL'], ['old', 's1', 'o1']], 'source as a comma list in any case')]
    #[DataSet([['source' => ['sentry', 'otel']], ['old', 's1', 'o1']], 'source as a list')]
    #[DataSet([['level' => ['warn', 'FATAL']], ['s1', 'm2']], 'level as a list')]
    #[DataSet([['level' => 'warn,fatal'], ['s1', 'm2']], 'level as a comma list')]
    #[DataSet([['channel' => ' app '], ['m1', 'm2']], 'channel without the spaces at the ends')]
    #[DataSet([['service' => 'checkout'], ['s1']], 'service')]
    #[DataSet([['trace_id' => self::TRACE], ['s1', 'm2']], 'the logs of one request from every source')]
    #[DataSet([['trace_id' => '5B8EFFF798038103D269B633813FC60C'], ['s1', 'm2']], 'trace ID in any case')]
    #[DataSet([['trace_id' => ' ' . self::TRACE], []], 'trace ID as sent, not trimmed')]
    #[DataSet([['span_id' => 'a1b2c3d4e5f60718'], ['s1']], 'span leaves out Monolog')]
    #[DataSet([['span_id' => 'a1b2c3d4e5f60718 '], []], 'span ID as sent, not trimmed')]
    #[DataSet([['project' => 'billing'], ['o1']], 'project')]
    #[DataSet([['project' => ['billing', 'default']], ['o1']], 'project list')]
    #[DataSet([['search' => 'DISK FULL'], ['m1', 'm2']], 'every word in any case')]
    #[DataSet([['search' => '"disk full"'], ['m1']], 'a quoted phrase')]
    #[DataSet([['search' => 'sda1'], ['m2']], 'a value of the context')]
    #[DataSet([['search' => '4242'], ['s1']], 'a number value of the attributes')]
    #[DataSet([['search' => 'order.id'], []], 'not a key')]
    #[DataSet([['search' => '^disk (almost )?full$', 'regex' => true], ['m1', 'm2']], 'a regular expression')]
    #[DataSet([['search' => 'invoice|payment', 'regex' => true], ['s1', 'o1']], 'a regular expression in any case')]
    #[DataSet([['from' => '1h'], ['m1', 's1', 'm2', 'o1']], 'a duration back from now')]
    public function testFilters(array $arguments, array $ids): void
    {
        $this->fill();

        Assert::same(self::ids($this->tool->call($arguments)), $ids);
    }

    public function testTotalCountsTheMatchingLinesWhateverSinceAndLimit(): void
    {
        $this->fill();
        $cursor = $this->tool->call(['limit' => 0])['cursor'];
        $this->addLogs(new Log('o2', 'shop', 'info', 'Disk full again', $this->now, Source::Otel));

        $result = $this->tool->call(['since' => $cursor, 'search' => 'disk', 'limit' => 1]);

        Assert::same(self::ids($result), ['o2']);
        Assert::same($result['total'], 3);
    }

    public function testLineOfAMonologRecord(): void
    {
        $this->fill();

        $line = $this->tool->call(['source' => 'monolog', 'order' => 'newest'])['logs'][0];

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
        Assert::same(self::ids($this->tool->call(['order' => 'newest'])), ['t2', 't1']);
        Assert::same(self::ids($this->tool->call(['to' => '1s'])), ['t2']);
    }

    public function testLimitsToFiftyByDefault(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->addLogs(new Log("l$i", 'shop', 'info', 'Tick', $this->now - 60 + $i, Source::Otel));
        }

        $result = $this->tool->call([]);

        Assert::count($result['logs'], 50);
        Assert::same($result['logs'][0]['id'], 'l0');
        Assert::same($result['total'], 60);
        Assert::true($result['has_more']);
    }

    public function testTimestampInUnixSecondsAsEveryToolListsIt(): void
    {
        $this->addLogs(new Log('t1', 'shop', 'info', 'x', 1_700_000_000.123456, Source::Otel));

        $result = $this->tool->call([]);

        Assert::same($result['logs'][0]['timestamp'], 1_700_000_000.123456);
        Assert::string(\json_encode($result, \JSON_THROW_ON_ERROR))->contains('"timestamp":1700000000.123456');
    }

    public function testLineWithoutTimeIsOutOfAnyTimeRange(): void
    {
        $this->addLogs(new Log('t0', 'shop', 'info', 'Timeless', null, Source::Sentry));
        $this->addLogs(new Log('t1', 'shop', 'info', 'Timed', $this->now - 10, Source::Sentry));

        Assert::same(\array_column($this->tool->call([])['logs'], 'timestamp', 'id')['t0'], null);
        Assert::same(self::ids($this->tool->call(['from' => '1w'])), ['t1']);
    }

    public function testCursorOfAnotherStoreListsEveryLine(): void
    {
        $this->fill();

        Assert::same(self::ids($this->tool->call(['since' => 'l.00000000:3'])), ['old', 'm1', 's1', 'm2', 'o1']);
    }

    #[DataSet(['e.00000000:1', 'the events'], 'events')]
    #[DataSet(['t.00000000:1', 'the traces'], 'traces')]
    public function testCursorOfAnotherStreamFails(string $since, string $stream): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining("`since` is a cursor of $stream");

        $this->tool->call(['since' => $since]);
    }

    #[DataSet([['source' => 'syslog'], '`source` must name one or more of: monolog, sentry, otel; got `syslog`.'], 'unknown source')]
    #[DataSet([['level' => ['warn', 'warning']], '`level` must name one or more of: trace, debug, info, warn, error, fatal; got `warning`.'], 'unknown level')]
    #[DataSet([['source' => ' , '], '`source` must name one or more of: monolog, sentry, otel.'], 'no source')]
    #[DataSet([['source' => ''], '`source` has an empty string, which takes nothing: leave the argument out to take any.'], 'empty source')]
    #[DataSet([['source' => ['sentry', '']], '`source` has an empty string, which takes nothing: leave the argument out to take any.'], 'list with an empty item')]
    #[DataSet([['level' => []],'`level` must be a string or a non-empty list of strings.'], 'empty level list')]
    #[DataSet([['channel' => ['app']], '`channel` must be a string.'], 'channel not a string')]
    #[DataSet([['channel' => ''], '`channel` is an empty string, which takes nothing: leave the argument out to take any.'], 'empty channel')]
    #[DataSet([['service' => '  '], '`service` is an empty string, which takes nothing: leave the argument out to take any.'], 'blank service')]
    #[DataSet([['trace_id' => ''], '`trace_id` is an empty string, which takes nothing: leave the argument out to take any.'], 'empty trace')]
    #[DataSet([['span_id' => ''], '`span_id` is an empty string, which takes nothing: leave the argument out to take any.'], 'empty span')]
    #[DataSet([['project' => ''], '`project` has an empty string, which takes nothing: leave the argument out to take any.'], 'empty project')]
    #[DataSet([['project' => []], '`project` must be a string or a non-empty list of strings.'], 'empty project list')]
    #[DataSet([['search' => ''], '`search` must be a non-empty string.'], 'empty search')]
    #[DataSet([['regex' => true], '`regex` needs `search`, the pattern to match.'], 'regex without search')]
    #[DataSet([['search' => '(', 'regex' => true], '`search` is not a valid regular expression: Compilation failed: missing closing parenthesis at offset 1.'], 'invalid pattern')]
    #[DataSet([['order' => 'latest'], '`order` must be one of: oldest, newest.'], 'unknown order')]
    #[DataSet([['limit' => 201], '`limit` must be an integer from 0 to 200.'], 'limit over the maximum')]
    #[DataSet([['from' => '1h', 'to' => '2h'], '`from` is later than `to`.'], 'from later than to')]
    public function testRejectsInvalidArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        $this->tool->call($arguments);
    }

    /**
     * @return list<string>
     */
    private static function ids(array $result): array
    {
        return \array_column($result['logs'], 'id');
    }

    /**
     * @param non-empty-string $uuid
     */
    private static function record(
        string $uuid,
        string $message,
        float $time,
        ?string $replaceKey = null,
        string $level = 'INFO',
    ): Event {
        return new Event($uuid, 'monolog', [
            'message' => $message,
            'level_name' => $level,
            'channel' => 'app',
            'context' => [],
            'extra' => [],
        ], $time, 'shop', facets: [Facets::LEVEL => [\strtolower($level)]], replaceKey: $replaceKey);
    }

    /**
     * Added in this order: Sentry `old` (2 h ago), Monolog m1, Sentry s1, Monolog m2, OpenTelemetry o1; made in the
     * same order.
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
