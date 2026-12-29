<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Frontend\LongPoll;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogFilter;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogStream;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Scope;
use Buggregator\Trap\Module\Sentry\Frontend\LogsController;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Nyholm\Psr7\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(LogsController::class)]
#[Covers(LogFilter::class)]
#[Covers(LogLine::class)]
#[Covers(LogStream::class)]
#[Covers(LongPoll::class)]
#[Covers(Scope::class)]
#[Covers(Streams::class)]
#[Test]
final class LogsControllerTest
{
    private const TRACE = '5b8efff798038103d269b633813fc60c';

    private EventStore $events;
    private TelemetryStore $telemetry;
    private LogsController $api;
    private Streams $streams;
    private float $now;

    #[BeforeTest]
    public function createStores(): void
    {
        $this->events = new EventStore();
        $this->telemetry = new TelemetryStore();
        $journal = new LogJournal($this->events, $this->telemetry);
        $this->streams = new Streams($this->events, $this->telemetry, $journal);
        $this->api = new LogsController(new LogStream($this->events, $this->telemetry, $journal), $this->streams);
        $this->now = \microtime(true);
    }

    public function testListsEverySourceNewestFirst(): void
    {
        $this->fill();

        $result = $this->api->logs();

        Assert::same(\array_column($result['data'], 'id'), ['o1', 'm2', 's1', 'm1', 'old']);
        unset($result['meta']['cursor']);
        Assert::same($result['meta'], ['total' => 5, 'page' => 1, 'limit' => 100, 'has_more' => false]);
    }

    public function testLineOfEachSource(): void
    {
        $this->fill();

        $lines = \array_column($this->api->logs()['data'], null, 'id');

        Assert::same($lines['m2'], [
            'source' => 'monolog',
            'id' => 'm2',
            'level' => 'warn',
            'level_name' => 'WARNING',
            'body' => 'Disk almost full',
            'channel' => 'app',
            'service_name' => null,
            'trace_id' => self::TRACE,
            'span_id' => null,
            'timestamp' => $lines['m2']['timestamp'],
            'project' => 'shop',
            'attributes' => ['context' => ['trace_id' => self::TRACE, 'disk' => '/dev/sda1'], 'extra' => ['host' => 'web-1']],
            'time' => $this->now - 100,
        ]);
        Assert::same($lines['s1']['source'], 'sentry');
        Assert::same($lines['s1']['level'], 'fatal');
        Assert::same($lines['s1']['level_name'], 'critical');
        Assert::same($lines['s1']['channel'], null);
        Assert::same($lines['s1']['service_name'], 'checkout');
        Assert::same($lines['s1']['span_id'], 'a1b2c3d4e5f60718');
        Assert::same($lines['o1']['source'], 'otel');
    }

    public function testFiltersBySourceLevelChannelServiceAndTrace(): void
    {
        $this->fill();

        Assert::same($this->ids(source: 'sentry, OTEL'), ['o1', 's1', 'old']);
        Assert::same($this->ids(level: 'warn,fatal'), ['m2', 's1']);
        Assert::same($this->ids(channel: 'app'), ['m2', 'm1']);
        Assert::same($this->ids(service: 'checkout'), ['s1']);
        Assert::same($this->ids(traceId: self::TRACE), ['m2', 's1']);
        Assert::same($this->ids(traceId: \strtoupper(self::TRACE)), ['m2', 's1']);
        Assert::same($this->ids(project: 'billing'), ['o1']);
        Assert::same($this->ids(window: '1h'), ['o1', 'm2', 's1', 'm1']);
    }

    public function testSpanFilterLeavesOutMonolog(): void
    {
        $this->fill();

        // Monolog records carry no span
        Assert::same($this->ids(spanId: 'a1b2c3d4e5f60718'), ['s1']);
        Assert::same($this->ids(source: 'monolog', spanId: 'a1b2c3d4e5f60718'), []);
    }

    #[DataSet(['source', 'syslog', 'source: unknown value syslog'])]
    #[DataSet(['level', 'warning', 'level: unknown value warning'])]
    public function testUnknownSourceOrLevelIsBadRequest(string $param, string $value, string $message): void
    {
        foreach ([
            $this->api->logs(...[$param => $value]),
            $this->api->facets(...[$param => $value]),
            $this->api->histogram(...[$param => $value]),
        ] as $result) {
            Assert::instanceOf($result, Error::class);
            Assert::same($result->code, 400);
            Assert::same($result->message, $message);
        }
    }

    #[DataSet(['disk', ['m2', 'm1']], 'word in the message')]
    #[DataSet(['DISK FULL', ['m2', 'm1']], 'words in any order and case')]
    #[DataSet(['"disk full"', ['m1']], 'a quoted phrase')]
    #[DataSet(['"almost full', ['m2']], 'an unclosed quote runs to the end')]
    #[DataSet(['sda1', ['m2']], 'a value of the context')]
    #[DataSet(['web-1 disk', ['m2']], 'words in the message and the extra')]
    #[DataSet(['4242', ['s1']], 'a number value')]
    #[DataSet(['order.id', []], 'not a key')]
    #[DataSet(['integer', []], 'not the type of a typed attribute')]
    #[DataSet(['DÜSSELDORF', []], 'only Latin letters are folded')]
    #[DataSet(['Düsseldorf', ['o1']], 'other letters as they are')]
    #[DataSet(["invoice\u{00A0}düsseldorf\u{FEFF}sent", ['o1']], 'words part at Unicode spaces')]
    #[DataSet(["\" \u{2003}disk full \"", ['m1']], 'a phrase without its outer spaces')]
    #[DataSet(['891234567', ['o1']], 'every digit of a float')]
    #[DataSet(['0.30000000000000004', ['o1']], 'a float as it reads back')]
    #[DataSet(['100000000000000000000', ['o1']], 'a large float without an exponent')]
    #[DataSet(['0.00001', ['o1']], 'a small float without an exponent')]
    #[DataSet(["invoice\u{0085}sent", []], 'NEL is no space in the UI')]
    #[DataSet(['true', []], 'not a boolean')]
    public function testSearch(string $search, array $ids): void
    {
        $this->fill();

        Assert::same($this->ids(search: $search), $ids);
    }

    #[DataSet(['WARNING', 'warn'])]
    #[DataSet(['Critical', 'fatal'])]
    #[DataSet(['alert', 'fatal'])]
    #[DataSet(['emergency', 'fatal'])]
    #[DataSet(['NOTICE', 'info'])]
    #[DataSet([' error ', 'error'])]
    #[DataSet(['', 'info'])]
    #[DataSet(['verbose', 'verbose'])]
    public function testLevelOfAnySource(string $name, string $level): void
    {
        Assert::same(LogLine::level($name), $level);
    }

    public function testSentryLevelNameFollowsTheVocabulary(): void
    {
        $this->addLogs(new Log('s1', 'shop', 'WARNING', 'Slow query', $this->now, Source::Sentry));

        $line = $this->api->logs(level: 'warn')['data'][0];

        Assert::same([$line['level'], $line['level_name']], ['warn', 'WARNING']);
    }

    public function testPages(): void
    {
        $this->fill();

        $result = $this->api->logs(page: 2, limit: 2);

        Assert::same(\array_column($result['data'], 'id'), ['s1', 'm1']);
        unset($result['meta']['cursor']);
        Assert::same($result['meta'], ['total' => 5, 'page' => 2, 'limit' => 2, 'has_more' => true]);
        Assert::true($this->api->logs(page: 2, limit: 3)['meta']['has_more'] === false);
        Assert::true($this->api->logs(page: 3, limit: 2)['meta']['has_more'] === false);
        Assert::same($this->api->logs(limit: 501)['meta']['limit'], 100);
    }

    public function testFacetsCountUnderTheOtherFilters(): void
    {
        $this->fill();

        $facets = self::arrays($this->api->facets(level: 'warn', window: '1h'));

        Assert::same($facets, [
            // The level facet ignores the level filter, the others take it
            'source' => ['monolog' => 1, 'sentry' => 0, 'otel' => 0],
            'level' => ['trace' => 0, 'debug' => 0, 'info' => 1, 'warn' => 1, 'error' => 1, 'fatal' => 1],
            'channel' => ['app' => 1],
            'service' => [],
        ]);
    }

    public function testFacetsAreObjects(): void
    {
        $facets = $this->api->facets();

        Assert::same(\json_encode($facets), '{"source":{"monolog":0,"sentry":0,"otel":0},'
            . '"level":{"trace":0,"debug":0,"info":0,"warn":0,"error":0,"fatal":0},"channel":{},"service":{}}');
    }

    public function testHistogramCountsLinesAndErrorsPerBucket(): void
    {
        $base = 1_700_000_040.0;
        $this->events->add(self::monolog('m1', 'ERROR', 'x', $base + 5));
        $this->events->add(self::monolog('m2', 'INFO', 'x', $base + 30));
        $this->addLogs(new Log('s1', 'shop', 'fatal', 'x', $base + 125, Source::Sentry));

        $result = $this->api->histogram();

        Assert::same($result, ['bucket' => 60, 'data' => [
            ['t' => 1_700_000_040, 'total' => 2, 'error' => 1],
            ['t' => 1_700_000_160, 'total' => 1, 'error' => 1],
        ]]);
    }

    public function testHistogramWidensBucketsForALongRange(): void
    {
        $base = 1_700_000_000.0;
        $this->events->add(self::monolog('m1', 'INFO', 'x', $base));
        $this->events->add(self::monolog('m2', 'INFO', 'x', $base + 3 * 86400));

        $result = $this->api->histogram(bucket: '60');

        // 3 days over 1440 buckets of a minute
        Assert::same($result['bucket'], 180);
        Assert::same(\count($result['data']), 2);
    }

    public function testHistogramLeavesOutTimesOutOfRange(): void
    {
        $this->addLogs(
            new Log('s1', 'shop', 'info', 'x', 1_700_000_040.0, Source::Sentry),
            new Log('s2', 'shop', 'info', 'x', 1e300, Source::Sentry),
            new Log('s3', 'shop', 'info', 'x', -1e300, Source::Sentry),
        );

        Assert::same($this->api->histogram(), ['bucket' => 60, 'data' => [
            ['t' => 1_700_000_040, 'total' => 1, 'error' => 0],
        ]]);
    }

    public function testHistogramOfNothing(): void
    {
        Assert::same($this->api->histogram(bucket: 300), ['bucket' => 300, 'data' => []]);
    }

    #[DataSet(['0'])]
    #[DataSet(['-60'])]
    #[DataSet(['1m'])]
    #[DataSet(['31622401'])]
    public function testHistogramRefusesABadBucket(string $bucket): void
    {
        $result = $this->api->histogram(bucket: $bucket);

        Assert::instanceOf($result, Error::class);
        Assert::same($result->code, 400);
    }

    public function testListsTheLinesAfterACursorAndAnswersTheNextOne(): void
    {
        $this->fill();
        $cursor = $this->streams->cursor()->encode();
        $this->addLogs(new Log('s2', 'shop', 'info', 'Later', $this->now - 9000, Source::Sentry));
        $this->events->add(new Event('m3', 'monolog', ['message' => 'Later', 'level_name' => 'INFO'], $this->now - 9000, 'shop'));

        Assert::same($this->ids(since: $cursor), ['s2', 'm3']);
        $next = $this->api->logs();
        Assert::true(\is_array($next));
        Assert::same($this->ids(since: $next['meta']['cursor']), []);
        Assert::same($this->api->logs(since: 'soon')->httpCode(), 400);
    }

    public function testWaitAnswersTheLinesAfterTheCursor(): void
    {
        $this->fill();
        $since = 'since=' . \rawurlencode($this->streams->cursor()->encode());

        $answer = $this->waitForLines("{$since}&timeout=10ms");
        Assert::instanceOf($answer, Error::class);
        Assert::same([$answer->httpCode(), $answer->message], [408, 'timeout: 0 of 1 matching log lines after 0.01s']);

        $this->addLogs(new Log('s2', 'shop', 'error', 'Later', $this->now - 5, Source::Sentry));
        Assert::same($this->waitForLines($since)['id'], 's2');
        Assert::same(\array_column($this->waitForLines('count=3')['data'], 'id'), ['m2', 'o1', 's2']);
        Assert::same(\array_column($this->waitForLines('count=2&level=error,fatal')['data'], 'id'), ['s1', 's2']);
        Assert::same(\array_column($this->waitForLines('count=5&window=1h')['data'], 'id'), ['m1', 's1', 'm2', 'o1', 's2']);
        Assert::same(\array_column($this->waitForLines('count=1&from=1000')['data'], 'id'), ['s2']);
        Assert::same(\array_column($this->waitForLines('count=1&window=all')['data'], 'id'), ['s2']);
        Assert::same(\array_column($this->waitForLines('count=1&window=%20ALL%20')['data'], 'id'), ['s2']);
    }

    public function testWaitTakesTheProjectAndTellsWhatCameAtTheTimeout(): void
    {
        $this->fill();

        Assert::same($this->api->logsWait()['id'], 'o1');
        Assert::same(\array_column($this->waitForLines('count=2&project=shop')['data'], 'id'), ['s1', 'm2']);

        $answer = $this->waitForLines('count=3&project=billing');
        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->message, 'timeout: 1 of 3 matching log lines after 15s');
    }

    public function testWaitForLinesSuspendsItsFiberUntilTheLineComes(): void
    {
        $this->fill();
        $fiber = new \Fiber(fn(): mixed => $this->waitForLines('search=Later'));
        $fiber->start();
        Assert::true($fiber->isSuspended());

        $this->addLogs(new Log('s2', 'shop', 'info', 'Later', $this->now - 5, Source::Sentry));
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same($fiber->getReturn()['id'], 's2');
    }

    #[DataSet(['limit=2', 'limit: unknown parameter'])]
    #[DataSet(['level=', 'level: empty, leave it out instead'])]
    #[DataSet(['since=soon', 'since: not a cursor or a time'])]
    #[DataSet(['count=101', 'count: a number from 1 to 100'])]
    #[DataSet(['level=loud', 'level'])]
    #[DataSet(['window=soon', 'window: a period as 15m, 1h or 7d, or all'])]
    #[DataSet(['level=error&level=fatal', 'level: given more than once'])]
    #[DataSet(['level=,', 'level: no value in it'])]
    #[DataSet(['source=+,+', 'source: no value in it'])]
    #[DataSet(['search=%22%22', 'search: no value in it'])]
    #[DataSet(['window=1h&to=1000000000', 'window: leave it out with from or to'])]
    public function testWaitForLinesRefusesWhatItCannotRead(string $query, string $message): void
    {
        $answer = $this->waitForLines($query);

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 400);
        Assert::string($answer->message)->contains($message);
    }

    public function testEachLineHasItsTimeAsAFloatInTheYears1970To9999(): void
    {
        $this->addLogs(
            new Log('none', 'shop', 'info', 'x', null, Source::Sentry),
            new Log('early', 'shop', 'info', 'x', -0.5, Source::Sentry),
            new Log('epoch', 'shop', 'info', 'x', 0.0, Source::Sentry),
            new Log('last', 'shop', 'info', 'x', 253_402_300_799.0, Source::Sentry),
            new Log('late', 'shop', 'info', 'x', 253_402_300_799.5, Source::Sentry),
            new Log('now', 'shop', 'info', 'x', 1_700_000_000.25, Source::Sentry),
        );

        $times = static function (array $lines): array {
            $times = [];
            foreach ($lines as $line) {
                $times[$line['id']] = $line['time'];
            }
            \ksort($times);

            return $times;
        };
        $expected = [
            'early' => null,
            'epoch' => 0.0,
            'last' => 253_402_300_799.0,
            'late' => null,
            'none' => null,
            'now' => 1_700_000_000.25,
        ];

        Assert::same($times($this->list('order=oldest')['data']), $expected);
        Assert::same($times($this->api->logs()['data']), $expected);
        Assert::same($times($this->waitForLines('count=6')['data']), $expected);
        Assert::same($times($this->waitForLines('order=oldest&count=6')['data']), $expected);
        Assert::same($times([$this->waitForLines('level=info&search=x')]), ['late' => null]);
    }

    public function testOldestListsTheLinesInTheOrderTheyWereAdded(): void
    {
        $this->fill();

        $result = $this->list('order=oldest');

        Assert::same(\array_column($result['data'], 'id'), ['old', 'm1', 's1', 'm2', 'o1']);
        $cursor = Cursor::parse($result['meta']['cursor']);
        Assert::same([$cursor->process, $cursor->events, $cursor->traces, $cursor->logs], [
            $this->streams->process,
            $this->events->cursor(),
            $this->telemetry->cursor(),
            5,
        ]);
        unset($result['meta']['cursor']);
        Assert::same($result['meta'], ['total' => 5, 'limit' => 100, 'has_more' => false]);
        Assert::same($this->listed('order=newest'), ['o1', 'm2', 's1', 'm1', 'old']);
        Assert::same($this->listed('order=oldest&level=warn,fatal'), ['s1', 'm2']);
        Assert::same($this->listed('order=oldest&source=sentry&window=1h'), ['s1']);
    }

    public function testOldestGoesOnRightAfterTheLastListedLine(): void
    {
        $this->fill();

        $first = $this->list('order=oldest&limit=2');
        Assert::same(\array_column($first['data'], 'id'), ['old', 'm1']);
        Assert::same($first['meta'], [
            'total' => 5,
            'limit' => 2,
            'cursor' => $this->cursorAfter(2, (float) $this->events->record('m1')?->storedAt),
            'has_more' => true,
        ]);

        $second = $this->list('order=oldest&limit=2&since=' . \rawurlencode($first['meta']['cursor']));
        Assert::same(\array_column($second['data'], 'id'), ['s1', 'm2']);
        Assert::same([$second['meta']['total'], $second['meta']['has_more']], [3, true]);
        Assert::same($second['meta']['cursor'], $this->cursorAfter(4, (float) $this->events->record('m2')?->storedAt));

        $third = $this->list('order=oldest&limit=2&since=' . \rawurlencode($second['meta']['cursor']));
        Assert::same(\array_column($third['data'], 'id'), ['o1']);
        Assert::same([$third['meta']['total'], $third['meta']['has_more']], [1, false]);
        Assert::same(Cursor::parse($third['meta']['cursor'])->logs, 5);
    }

    public function testOldestCursorAfterALogIsAtTheTimeTrapReceivedIt(): void
    {
        $this->fill();

        $result = $this->list('order=oldest&limit=3');

        Assert::same(\array_column($result['data'], 'id'), ['old', 'm1', 's1']);
        Assert::same(
            $result['meta']['cursor'],
            $this->cursorAfter(3, (float) $this->telemetry->received($this->telemetry->logs()[1])),
        );
    }

    public function testOldestOfExactlyTheLimitLeavesNothingOut(): void
    {
        $this->fill();

        $result = $this->list('order=oldest&limit=5');

        Assert::same(\count($result['data']), 5);
        Assert::false($result['meta']['has_more']);
        Assert::same(Cursor::parse($result['meta']['cursor'])->logs, 5);
    }

    public function testOldestListsARecordUpdatedInPlaceAgainAtItsChange(): void
    {
        $this->fill();
        $cursor = $this->streams->cursor()->encode();
        $this->events->add(new Event('m1', 'monolog', ['message' => 'Disk full again', 'level_name' => 'ERROR'], $this->now, 'shop'));

        Assert::same($this->listed('order=oldest'), ['old', 's1', 'm2', 'o1', 'm1']);
        Assert::same($this->listed('order=oldest&since=' . \rawurlencode($cursor)), ['m1']);
    }

    public function testOldestListOfOneSourceLooksPastTheLinesOfOthers(): void
    {
        $this->fill();

        Assert::same($this->listed('order=oldest&source=monolog'), ['m1', 'm2']);
    }

    public function testPageThatReachesTheLastLineHasNoMore(): void
    {
        $this->fill();

        $result = $this->list('limit=5');
        Assert::true(\is_array($result));
        Assert::false($result['meta']['has_more']);
    }

    public function testBlankProjectOfTheListIsNone(): void
    {
        $this->fill();

        Assert::same(\array_column($this->list('project=%20')['data'], 'id'), ['o1', 'm2', 's1', 'm1', 'old']);
    }

    public function testCursorOfAWholeOldestAnswerIsOfNow(): void
    {
        $streams = new Streams(
            $this->events,
            $this->telemetry,
            $journal = new LogJournal($this->events, $this->telemetry),
            static fn(): float => 1_000_000_000.0,
        );
        $api = new LogsController(new LogStream($this->events, $this->telemetry, $journal), $streams);
        $this->fill();
        $now = $streams->cursor()->encode();

        $list = $api->logs(__request: new ServerRequest('GET', '/api/logs?order=oldest'));
        $wait = $api->logsWait(new ServerRequest('GET', '/api/logs/wait?order=oldest&count=5'));

        Assert::true(\is_array($list) && \is_array($wait));
        Assert::same([$list['meta']['cursor'], $list['meta']['has_more']], [$now, false]);
        Assert::same([$wait['meta']['cursor'], $wait['meta']['has_more']], [$now, false]);
    }

    #[DataSet(['order=sideways', 'order: newest or oldest'])]
    #[DataSet(['order=', 'order: newest or oldest'])]
    #[DataSet(['order=oldest&order=oldest', 'order: newest or oldest'])]
    #[DataSet(['order=OLDEST', 'order: newest or oldest'])]
    #[DataSet(['order=oldest&page=1', 'order=oldest goes on by `since` with `meta.cursor`, not by page'])]
    #[DataSet(['order=oldest&offset=5', 'order=oldest goes on by `since` with `meta.cursor`, not by page'])]
    public function testOrderItCannotReadIsRefused(string $query, string $message): void
    {
        $answer = $this->list($query);

        Assert::instanceOf($answer, Error::class);
        Assert::same([$answer->code, $answer->message], [400, $message]);
    }

    #[DataSet(['order=sideways', 'order: newest or oldest'])]
    #[DataSet(['order=oldest&order=oldest', 'order: given more than once'])]
    #[DataSet(['order=oldest&page=1', 'page: unknown parameter'])]
    #[DataSet(['match=a&match=b', 'match: given more than once'])]
    #[DataSet(['match=%20', 'match: empty, leave it out instead'])]
    #[DataSet(['match=(', '`match` is not a valid regular expression'])]
    #[DataSet(['match=a&search=b', 'search, match: give one of them'])]
    #[DataSet(['project=shop&project=', 'project: empty, leave it out instead'])]
    #[DataSet(['project=shop&source=sentry&source=otel', 'source: given more than once'])]
    public function testWaitRefusesTrapsOwnParametersItCannotRead(string $query, string $message): void
    {
        $answer = $this->waitForLines($query);

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 400);
        Assert::string($answer->message)->contains($message);
    }

    #[DataSet(['disk\s+full', ['m1']], 'a pattern')]
    #[DataSet(['^DISK', ['m2', 'm1']], 'in any case')]
    #[DataSet(['^4242$', ['s1']], 'a number value of the attributes')]
    #[DataSet(['order\.id', []], 'not a key')]
    #[DataSet(['düsseldorf', ['o1']], 'UTF-8')]
    public function testMatch(string $pattern, array $ids): void
    {
        $this->fill();
        $match = 'match=' . \rawurlencode($pattern);

        Assert::same($this->listed($match), $ids);
        Assert::same($this->listed("order=oldest&{$match}"), \array_reverse($ids));
        Assert::same($this->listed("search=%20&{$match}"), $ids);
        $ids === [] or Assert::same(
            \array_column($this->waitForLines("{$match}&count=" . \count($ids))['data'], 'id'),
            \array_reverse($ids),
        );
    }

    #[DataSet(['match=a&match=b', 'match: given more than once'])]
    #[DataSet(['match=%20', 'match: empty, leave it out instead'])]
    #[DataSet(['match=(', '`match` is not a valid regular expression'])]
    #[DataSet(['match=a&search=b', 'search, match: give one of them'])]
    public function testMatchItCannotReadIsRefused(string $query, string $message): void
    {
        $answer = $this->list($query);

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->code, 400);
        Assert::string($answer->message)->contains($message);
    }

    public function testMatchThatHitsALimitIsRefused(): void
    {
        $this->addLogs(new Log('long', 'shop', 'info', \str_repeat('a', 40) . 'b', $this->now, Source::Sentry));

        $answers = self::withBacktrackLimit(fn(): array => [
            $this->list('match=(a%2B)%2B$'),
            $this->list('order=oldest&match=(a%2B)%2B$'),
            $this->waitForLines('match=(a%2B)%2B$'),
            $this->waitForLines('order=oldest&match=(a%2B)%2B$'),
        ]);

        foreach ($answers as $answer) {
            Assert::instanceOf($answer, Error::class);
            Assert::same($answer->code, 400);
            Assert::string($answer->message)->contains('Backtrack limit exhausted');
            Assert::same($answer->jsonSerialize()['kind'], 'limit_exceeded');
        }
    }

    public function testRepeatedProjectTakesTheLinesOfAnyOfThem(): void
    {
        $this->fill();

        Assert::same($this->listed('project=billing&project=nope'), ['o1']);
        Assert::same($this->listed('project=billing&project=%20shop%20'), ['o1', 'm2', 's1', 'm1', 'old']);
        Assert::same($this->listed('project=billing&project=shop&window=1h'), ['o1', 'm2', 's1', 'm1']);
        Assert::same($this->listed('project=billing&project=shop&from=' . ($this->now - 250) . '&to=' . ($this->now - 50)), ['m2', 's1']);
        Assert::same($this->listed('project=billing&project='), ['o1']);
        Assert::same($this->listed('order=oldest&project=nope&project=billing'), ['o1']);
        Assert::same(\array_column($this->waitForLines('count=2&project=billing&project=shop&project=billing')['data'], 'id'), ['m2', 'o1']);
        Assert::same(\array_column($this->waitForLines('count=1&project=nope&project=billing')['data'], 'id'), ['o1']);
    }

    public function testChannelAndServiceTakeTheLinesTheMcpToolsTake(): void
    {
        // A Monolog channel named as a service, and a service named as a channel
        $this->events->add(new Event('m-billing', 'monolog', ['message' => 'x', 'level_name' => 'INFO', 'channel' => 'billing'], $this->now, 'shop'));
        $this->addLogs(new Log('s-app', 'shop', 'info', 'x', $this->now, Source::Sentry, service: 'app'));
        $this->fill();

        // `channel` takes only Monolog records, `service` only the other sources
        Assert::same($this->ids(channel: 'billing'), ['m-billing']);
        Assert::same($this->ids(channel: 'app'), ['m2', 'm1']);
        Assert::same($this->ids(service: 'app'), ['s-app']);
        Assert::same($this->ids(service: 'billing'), ['o1']);
    }

    public function testWaitOldestAnswersTheFirstLinesAfterSinceWithTheCursor(): void
    {
        $this->fill();

        $answer = $this->waitForLines('order=oldest&count=2');
        Assert::same(\array_column($answer['data'], 'id'), ['old', 'm1']);
        Assert::same($answer['meta'], [
            'cursor' => $this->cursorAfter(2, (float) $this->events->record('m1')?->storedAt),
            'has_more' => true,
        ]);

        $next = $this->waitForLines('order=oldest&count=3&since=' . \rawurlencode($answer['meta']['cursor']));
        Assert::same(\array_column($next['data'], 'id'), ['s1', 'm2', 'o1']);
        Assert::false($next['meta']['has_more']);
        Assert::same(Cursor::parse($next['meta']['cursor'])->logs, 5);

        $one = $this->waitForLines('order=oldest&level=fatal');
        Assert::same(\array_column($one['data'], 'id'), ['s1']);
        Assert::false($one['meta']['has_more']);
        Assert::same(\array_column($this->waitForLines('order=newest&count=1')['data'], 'id'), ['o1']);
    }

    public function testWaitOldestCarriesTheLinesThatCameInItsTimeout(): void
    {
        $this->fill();

        $answer = $this->waitForLines('order=oldest&count=3&project=billing&timeout=10ms');

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 408);
        $body = $answer->jsonSerialize();
        Assert::same(\array_column($body['data'], 'id'), ['o1']);
        Assert::same(Cursor::parse($body['meta']['cursor'])->logs, 5);
        unset($body['data'], $body['meta']['cursor']);
        Assert::same($body, [
            'message' => 'timeout: 1 of 3 matching log lines after 0.01s',
            'code' => 408,
            'kind' => 'timeout',
            'meta' => ['has_more' => false],
        ]);
    }

    public function testWaitOldestSuspendsItsFiberUntilTheLineComes(): void
    {
        $this->fill();
        $since = \rawurlencode($this->streams->cursor()->encode());
        $fiber = new \Fiber(fn(): mixed => $this->waitForLines("order=oldest&since={$since}"));
        $fiber->start();
        Assert::true($fiber->isSuspended());

        $this->addLogs(new Log('s2', 'shop', 'info', 'Later', $this->now - 5, Source::Sentry));
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same(\array_column($fiber->getReturn()['data'], 'id'), ['s2']);
    }

    public function testWaitOldestLeavesOutALineDeletedWhileItWaits(): void
    {
        $this->fill();
        $since = \rawurlencode($this->streams->cursor()->encode());
        $fiber = new \Fiber(fn(): mixed => $this->waitForLines("order=oldest&count=2&timeout=50ms&since={$since}"));
        $fiber->start();
        $this->events->add(new Event('m3', 'monolog', ['message' => 'Later', 'level_name' => 'INFO'], $this->now, 'shop'));
        $fiber->resume();
        Assert::true($fiber->isSuspended());

        $this->events->delete('m3');
        $fiber->resume();
        \usleep(60_000);
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        $answer = $fiber->getReturn();
        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->jsonSerialize()['data'], []);
    }

    /**
     * @param non-empty-string $uuid
     */
    private static function monolog(string $uuid, string $level, string $message, float $time): Event
    {
        return new Event($uuid, 'monolog', [
            'message' => $message,
            'level_name' => $level,
            'channel' => 'app',
        ], $time, 'shop', facets: [Facets::LEVEL => [\strtolower($level)]]);
    }

    private static function withBacktrackLimit(\Closure $call): mixed
    {
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');
        try {
            return $call();
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }
    }

    private static function arrays(mixed $facets): array
    {
        return \json_decode((string) \json_encode($facets), true);
    }

    /**
     * The list of a query string, as the router gives it: each parameter as the last of its values, and the request.
     */
    private function list(string $query): array|Error
    {
        $args = [];
        foreach (EventQuery::params($query) as $name => $values) {
            $name = ['trace_id' => 'traceId', 'span_id' => 'spanId'][$name] ?? $name;
            if (\in_array($name, ['order', 'match', 'offset'], true)) {
                continue;
            }
            $value = $values[\count($values) - 1];
            $args[$name] = \in_array($name, ['page', 'limit'], true) ? (int) $value : $value;
        }
        $args['__request'] = new ServerRequest('GET', "/api/logs?{$query}");

        return $this->api->logs(...$args);
    }

    /**
     * @return list<string>
     */
    private function listed(string $query): array
    {
        $result = $this->list($query);
        Assert::true(\is_array($result));

        return \array_column($result['data'], 'id');
    }

    /**
     * @param int<0, max> $seq
     */
    private function cursorAfter(int $seq, float $time): string
    {
        return (new Cursor($time, $this->streams->process, $this->events->cursor(), $this->telemetry->cursor(), $seq))->encode();
    }

    /**
     * Monolog records m1, m2, `old` of the Sentry logs, and Sentry s1 and OpenTelemetry o1 logs,
     * from the oldest: old (2 h ago), m1, s1, m2, o1.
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
        $this->addLogs(new Log(
            'o1',
            'billing',
            'info',
            'Invoice sent to Düsseldorf',
            $this->now - 10,
            Source::Otel,
            service: 'billing',
            attributes: [
                'amount' => 1234567.891234567,
                'ratio' => 0.1 + 0.2,
                'paid' => true,
                'bytes' => 1e20,
                'share' => 0.00001,
            ],
        ));
    }

    private function waitForLines(string $query): array|Error
    {
        return $this->api->logsWait(new ServerRequest('GET', "/api/logs/wait?{$query}"));
    }

    private function addLogs(Log ...$logs): void
    {
        foreach ($logs as $log) {
            $batch = new Batch($log->project);
            $batch->logs[] = $log;
            $this->telemetry->add($batch);
        }
    }

    /**
     * @return list<string>
     */
    private function ids(mixed ...$query): array
    {
        $result = $this->api->logs(...$query);
        Assert::true(\is_array($result));

        return \array_column($result['data'], 'id');
    }
}
