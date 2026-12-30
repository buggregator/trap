<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Frontend\LongPoll;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Sentry\Frontend\Api\ErrorEvent;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Json;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Scope;
use Buggregator\Trap\Module\Sentry\Frontend\Api\TraceSummary;
use Buggregator\Trap\Module\Sentry\Frontend\Api\TraceView;
use Buggregator\Trap\Module\Sentry\Frontend\ApiController;
use Buggregator\Trap\Module\Sentry\Frontend\ClearController;
use Buggregator\Trap\Module\Tracing\Frontend\TelemetryMapper;
use Buggregator\Trap\Module\Tracing\Http\OtlpTrap\JsonTracesDecoder;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Feedback;
use Buggregator\Trap\Server\Telemetry\Insight\TraceInsights;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Peer;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(ApiController::class)]
#[Covers(LongPoll::class)]
#[Covers(ClearController::class)]
#[Covers(TraceView::class)]
#[Covers(TraceSummary::class)]
#[Covers(LogLine::class)]
#[Covers(ErrorEvent::class)]
#[Covers(Scope::class)]
#[Covers(Json::class)]
#[Test]
final class ApiControllerTest
{
    private const T1 = '5b8efff798038103d269b633813fc60c';
    private const T2 = '0102030405060708090a0b0c0d0e0f10';
    private const T3 = 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3';

    private EventStore $events;
    private TelemetryStore $telemetry;
    private ApiController $api;
    private Streams $streams;
    private float $now;

    #[BeforeTest]
    public function createStores(): void
    {
        $this->events = new EventStore();
        $this->telemetry = new TelemetryStore();
        $this->streams = new Streams($this->events, $this->telemetry, new LogJournal($this->events, $this->telemetry));
        $container = new ObjectContainer();
        $container->set($this->events);
        $container->set($this->telemetry);
        $this->api = new ApiController($this->events, $this->telemetry, new TraceInsights(), $container->get(TraceEvents::class), $this->streams);
        $this->now = \microtime(true);
    }

    public function testCountsFollowProjectAndPeriod(): void
    {
        $this->fill();

        Assert::same($this->totals(), ['exceptions' => 3, 'traces' => 2, 'logs' => 3, 'metrics' => 2, 'feedback' => 0]);
        Assert::same($this->totals(project: 'shop'), ['exceptions' => 2, 'traces' => 1, 'logs' => 2, 'metrics' => 1, 'feedback' => 0]);
        Assert::same($this->totals(window: '1h'), ['exceptions' => 2, 'traces' => 1, 'logs' => 2, 'metrics' => 1, 'feedback' => 0]);
        Assert::same($this->api->counts(window: 'all'), $this->api->counts());
    }

    public function testCountsTracesAndLogsBySource(): void
    {
        $this->fill();

        Assert::same($this->api->counts()['by_source'], [
            'exceptions' => ['sentry' => 3, 'otel' => 0],
            'traces' => ['sentry' => 2, 'otel' => 1],
            'logs' => ['sentry' => 2, 'otel' => 1],
        ]);
        Assert::same($this->api->counts(project: 'other')['by_source']['traces'], ['sentry' => 1, 'otel' => 0]);
    }

    public function testGroupsExceptionsByFingerprint(): void
    {
        $this->fill();

        $result = $this->api->exceptions(grouped: 'true');

        Assert::same($result['meta'], ['total' => 2, 'page' => 1, 'limit' => 50]);
        [$first, $second] = $result['data'];
        Assert::same(
            [$first['exception_type'], $first['exception_value'], $first['count'], $first['handled'], $first['sample_event_id']],
            ['RuntimeException', 'Boom', 2, false, 'e2'],
        );
        Assert::same($first['first_seen'], Json::time($this->now - 7200));
        Assert::same($first['last_seen'], Json::time($this->now - 60));
        Assert::string($first['fingerprint'])->matchesRegex('/^[0-9a-f]{16}$/');
        Assert::same([$second['exception_type'], $second['exception_value'], $second['level']], ['', 'Hello', 'info']);
        Assert::same([$first['message'], $second['message']], [null, 'Hello']);
    }

    public function testTitlesAChainByTheThrownExceptionNotItsRootCause(): void
    {
        $chain = static fn(string $thrown): array => [
            'exception' => ['values' => [
                ['type' => 'PDOException', 'value' => 'Deadlock'],
                ['type' => $thrown, 'value' => 'Card declined', 'stacktrace' => ['frames' => [
                    ['filename' => 'app/Payments.php', 'lineno' => 12, 'in_app' => true],
                ]]],
            ]],
            'message' => 'Payment failed',
            'contexts' => ['trace' => ['trace_id' => self::T1]],
        ];
        $this->events->add(new Event('c1', 'sentry', $chain('PaymentDeclined'), $this->now - 30, 'shop'));
        $this->events->add(new Event('c2', 'sentry', $chain('PaymentDeclined'), $this->now - 20, 'shop'));
        $this->events->add(new Event('c3', 'sentry', $chain('OrderFailed'), $this->now - 10, 'shop'));

        $groups = $this->api->exceptions(grouped: 'true')['data'];
        $related = $this->api->related(self::T1)['exceptions'][0];

        Assert::same(
            \array_map(static fn(array $group): array => [$group['exception_type'], $group['count']], $groups),
            [['PaymentDeclined', 2], ['OrderFailed', 1]],
        );
        Assert::same(
            [$groups[0]['exception_value'], $groups[0]['message']],
            ['Card declined', 'Payment failed'],
        );
        Assert::same(
            [$related['exception_type'], $related['message'], $related['frame']['file']],
            ['OrderFailed', 'Payment failed', 'app/Payments.php'],
        );
    }

    public function testFiltersExceptions(): void
    {
        $this->fill();

        Assert::same($this->api->exceptions(grouped: 'true', level: 'info')['meta']['total'], 1);
        Assert::same($this->api->exceptions(grouped: 'true', handled: 'true')['meta']['total'], 1);
        Assert::same($this->api->exceptions(grouped: 'true', handled: 'false')['meta']['total'], 1);
        Assert::same($this->api->exceptions(grouped: 'true', project: 'shop', window: '1h')['meta']['total'], 2);
        Assert::same($this->api->exceptions(grouped: 'true', project: 'other', window: '1h')['meta']['total'], 0);
    }

    public function testListsExceptionsNewestFirst(): void
    {
        $this->fill();

        $result = $this->api->exceptions(limit: 2, page: 2);

        Assert::same($result['meta'], ['total' => 3, 'page' => 2, 'limit' => 2]);
        Assert::same($result['data'][0]['id'], 'e1');
        Assert::same($result['data'][0]['occurrence_count'], 2);
        Assert::same($result['data'][0]['trace_id'], self::T1);
    }

    public function testListsTheTracesChangedAfterACursorAndAnswersTheNextOne(): void
    {
        $this->fill();
        $cursor = $this->streams->cursor()->encode();
        $batch = new Batch('other');
        $batch->transactions = [
            new Transaction('late', 'other', self::T2, 'l1', 'o', 'late job', 'queue.task', 'ok', $this->now - 7100, $this->now - 7099, Source::Sentry, 'worker'),
        ];
        $this->telemetry->add($batch);

        $result = $this->api->traces(since: $cursor);
        Assert::true(\is_array($result));
        Assert::same(\array_column($result['data'], 'trace_id'), [self::T2]);
        Assert::same($this->api->traces(since: $result['meta']['cursor'])['data'], []);
        Assert::same($this->api->traces(since: '')->httpCode(), 400);
    }

    public function testWaitAnswersTheTracesThatGotSpansAfterTheCursor(): void
    {
        $this->fill();
        $since = 'since=' . \rawurlencode($this->streams->cursor()->encode());

        $answer = $this->waitForTraces("{$since}&timeout=10ms");
        Assert::instanceOf($answer, Error::class);
        Assert::same([$answer->httpCode(), $answer->message], [408, 'timeout: 0 of 1 matching traces after 0.01s']);

        $this->addLateJob();
        Assert::same($this->waitForTraces($since)['trace_id'], self::T2);
        Assert::same(\array_column($this->waitForTraces('count=2')['data'], 'trace_id'), [self::T1, self::T2]);
        Assert::same(\array_column($this->waitForTraces('count=1&project=shop')['data'], 'trace_id'), [self::T1]);
    }

    public function testWaitAnswersTheNewestTracesByTheirChangesErrorsIncluded(): void
    {
        $this->fill();
        // An error of T1 makes it the latest change, as a span would
        $this->telemetry->countsChanged(self::T1);

        Assert::same(\array_column($this->waitForTraces('count=2')['data'], 'trace_id'), [self::T2, self::T1]);
        Assert::same($this->api->tracesWait()['trace_id'], self::T1);

        $answer = $this->waitForTraces('count=2&project=shop');
        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->message, 'timeout: 1 of 2 matching traces after 15s');
    }

    public function testListsTheTraceThatGotAnErrorAfterACursor(): void
    {
        $this->fill();
        $cursor = $this->streams->cursor()->encode();
        $this->events->add(new Event('e9', 'sentry', [
            'exception' => ['values' => [['type' => 'LogicException', 'value' => 'Late']]],
            'contexts' => ['trace' => ['trace_id' => self::T2]],
        ], $this->now, 'other'));

        $result = $this->api->traces(since: $cursor);
        Assert::true(\is_array($result));
        Assert::same(\array_column($result['data'], 'trace_id'), [self::T2]);
        Assert::same($result['data'][0]['exceptions'], 1);
    }

    public function testWaitForTracesWakesOnAnErrorOfTheTrace(): void
    {
        $this->fill();
        $fiber = new \Fiber(fn(): mixed => $this->waitForTraces('project=other&has_errors=true'));
        $fiber->start();
        Assert::true($fiber->isSuspended());

        $this->events->add(new Event('e9', 'sentry', [
            'exception' => ['values' => [['type' => 'LogicException', 'value' => 'Late']]],
            'contexts' => ['trace' => ['trace_id' => self::T2]],
        ], $this->now, 'other'));
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same($fiber->getReturn()['trace_id'], self::T2);
    }

    public function testSelectsTracesByEachFilter(): void
    {
        $this->fill();
        $this->telemetry->countsChanged(self::T1);
        $batch = new Batch('shop');
        $batch->transactions = [
            new Transaction('pay', 'shop', self::T3, null, null, 'Оплата ЗАКАЗА', 'http.server', 'ok', $this->now - 10, null, Source::Sentry, 'shop-api'),
        ];
        $this->telemetry->add($batch);
        $ids = fn(mixed ...$query): array => \array_column($this->api->traces(...$query)['data'], 'trace_id');

        Assert::same($this->api->traces(limit: 0)['meta']['limit'], 50);
        Assert::same($ids(), [self::T3, self::T1, self::T2]);
        Assert::same($ids(sort: 'duration'), [self::T1, self::T2, self::T3]);
        Assert::same($ids(name: ' orders'), [self::T1]);
        Assert::same($ids(name: 'заказа'), [self::T3]);
        Assert::same($ids(service: ' worker'), [self::T2]);
        Assert::same($ids(source: 'otel'), [self::T1]);
        Assert::same($ids(source: 'otel', service: 'worker'), []);
        Assert::same($ids(minDuration: '0'), [self::T1, self::T2]);
        Assert::same($ids(hasErrors: '1'), [self::T1]);
        Assert::same($ids(hasErrors: '0'), [self::T3, self::T1, self::T2]);
    }

    public function testWaitForTracesSuspendsItsFiberUntilTheTraceComes(): void
    {
        $this->fill();
        $since = 'since=' . \rawurlencode($this->streams->cursor()->encode());
        $fiber = new \Fiber(fn(): mixed => $this->waitForTraces($since));
        $fiber->start();
        Assert::true($fiber->isSuspended());

        $this->addLateJob();
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same($fiber->getReturn()['trace_id'], self::T2);
    }

    #[DataSet(['page=2', 'page: unknown parameter'])]
    #[DataSet(['name=', 'name: empty, leave it out instead'])]
    #[DataSet(['since=soon', 'since: not a cursor or a time'])]
    #[DataSet(['count=0', 'count: a number from 1 to 100'])]
    #[DataSet(['timeout=soon', 'timeout: a duration like "15s" or "500ms"'])]
    #[DataSet(['source=jaeger', 'source must be sentry or otel'])]
    #[DataSet(['to=soon', 'to: Unix seconds or an ISO 8601 date'])]
    #[DataSet(['from=-5', 'from: Unix seconds or an ISO 8601 date'])]
    #[DataSet(['window=24hours', 'window: a period as 15m, 1h or 7d, or all'])]
    #[DataSet(['name=a&name=b', 'name: given more than once'])]
    public function testWaitForTracesRefusesWhatItCannotRead(string $query, string $message): void
    {
        $answer = $this->waitForTraces($query);

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 400);
        Assert::string($answer->message)->contains($message);
    }

    public function testListsOneRowPerTraceForItsRoot(): void
    {
        $this->fill();

        $result = $this->api->traces();

        Assert::same($result['meta']['total'], 2);
        $row = $result['data'][0];
        Assert::same([$row['trace_id'], $row['transaction_id'], $row['transaction_name']], [self::T1, 'root', 'GET /orders']);
        // Spans `http` and `db`, transactions `root` and `pay-txn`; span `http`, exceptions e1 and e2, log l3
        Assert::same([$row['duration_ms'], $row['span_count'], $row['error_count']], [1000, 4, 4]);
        Assert::same([$row['failed_spans'], $row['exceptions'], $row['error_logs']], [1, 2, 1]);
        Assert::same([$row['status'], $row['root_status']], ['error', 'ok']);
        Assert::same($row['sources'], ['sentry', 'otel']);
        Assert::same($row['services'], ['shop-api', 'billing']);
        Assert::same(\array_column($row['preview_spans'], 'span_id'), ['http', 'db']);
        Assert::same($row['preview_spans'][0]['start_offset_ms'], 200);
        Assert::same($result['data'][1]['trace_id'], self::T2);
    }

    public function testListedTraceLastsUntilItsLatestSpanEnds(): void
    {
        $now = $this->now;
        $api = new Batch('shop');
        $api->transactions = [new Transaction('root', 'shop', self::T1, 'r', null, 'POST /checkout', 'http.server', 'ok', $now - 10, $now - 9.8, Source::Sentry, 'shop-api')];
        $api->spans = [new Span('shop', self::T1, 'q', 'r', 'root', 'queue.publish', 'order', 'ok', $now - 9.9, $now - 9.89, Source::Sentry, 'shop-api')];
        $this->telemetry->add($api);
        $worker = new Batch('worker');
        $worker->transactions = [new Transaction('job', 'worker', self::T1, 'w', 'q', 'order', 'queue.process', 'ok', $now - 9.6, $now - 9.47, Source::Sentry, 'shop-worker')];
        $worker->spans = [
            new Span('worker', self::T1, 'db', 'w', 'job', 'db.sql.query', 'INSERT', 'internal_error', $now - 9.48, $now - 9.472, Source::Sentry, 'shop-worker'),
        ];
        $this->telemetry->add($worker);

        $row = $this->api->traces()['data'][0];
        $shop = $this->api->traces(project: 'shop')['data'][0];

        Assert::same([$row['duration_ms'], $row['span_count'], $row['error_count']], [530, 4, 1]);
        $db = \array_column($row['preview_spans'], null, 'span_id')['db'];
        Assert::same($db['start_offset_ms'] + $db['duration_ms'], 528);
        Assert::same([$shop['duration_ms'], $shop['span_count'], $shop['error_count'], $shop['status']], [200, 2, 0, 'ok']);
    }

    public function testFiltersTraces(): void
    {
        $this->fill();

        Assert::same(\array_column($this->api->traces(source: 'otel')['data'], 'trace_id'), [self::T1]);
        Assert::same(\array_column($this->api->traces(service: 'billing')['data'], 'trace_id'), [self::T1]);
        Assert::same(\array_column($this->api->traces(project: 'other')['data'], 'trace_id'), [self::T2]);
        Assert::same(\array_column($this->api->traces(window: '1h')['data'], 'trace_id'), [self::T1]);
        $error = $this->api->traces(source: 'zipkin');
        Assert::instanceOf($error, Error::class);
        Assert::same($error->httpCode(), 400);
    }

    public function testFiltersAndSortsTracesByTheRoot(): void
    {
        $this->fill();
        $ids = static fn(array|Error $result): array => \array_column($result['data'], 'trace_id');

        Assert::same($ids($this->api->traces(name: 'ORDERS')), [self::T1]);
        Assert::same($ids($this->api->traces(minDuration: '1000')), [self::T1, self::T2]);
        Assert::same($ids($this->api->traces(minDuration: '1001')), []);
        Assert::same($ids($this->api->traces(hasErrors: '1')), [self::T1]);
        Assert::same($ids($this->api->traces(hasErrors: 'false')), [self::T1, self::T2]);

        $this->telemetry->add(self::batch('other', new Transaction('long', 'other', 'aa', null, null, 'cron', 'task', '', $this->now - 9000, $this->now - 8000, Source::Sentry, null)));
        Assert::same($ids($this->api->traces(sort: 'duration')), ['aa', self::T1, self::T2]);
        Assert::same($this->api->traces(sort: 'duration')['data'][0]['status'], 'ok');

        foreach ([['minDuration' => '1.5'], ['minDuration' => '-1'], ['hasErrors' => 'yes'], ['sort' => 'name']] as $query) {
            $error = $this->api->traces(...$query);
            Assert::instanceOf($error, Error::class);
            Assert::same($error->httpCode(), 400);
        }
    }

    public function testCountsATransactionStoredAsASpanToo(): void
    {
        $now = $this->now;
        $batch = self::batch(
            'shop',
            new Transaction('root', 'shop', self::T1, 'r', null, 'GET /', 'http.server', 'ok', $now - 2, $now - 1, Source::Otel, 'api'),
            new Transaction('job', 'shop', self::T1, 'j', 'r', 'job', 'queue.process', 'internal_error', $now - 2, $now - 1, Source::Otel, 'worker'),
        );
        // The span of `job` is stored as a span too, failed
        $batch->spans = [new Span('shop', self::T1, 'j', 'r', 'job', 'queue.process', 'job', 'error', $now - 2, $now - 1, Source::Otel, 'worker')];
        $this->telemetry->add($batch);

        $row = $this->api->traces()['data'][0];

        Assert::same([$row['span_count'], $row['failed_spans'], $row['status']], [2, 1, 'error']);
    }

    public function testFrameFallsBackToTheLastFrameAndItsPath(): void
    {
        $this->fill();
        $this->events->add(new Event('e4', 'sentry', [
            'exception' => ['values' => [[
                'type' => 'Error',
                'stacktrace' => ['frames' => [
                    ['filename' => 'vendor/a.php', 'in_app' => false],
                    ['abs_path' => '/app/vendor/b.php', 'lineno' => 0, 'in_app' => false],
                ]],
            ]]],
            'contexts' => ['trace' => ['trace_id' => self::T1]],
        ], $this->now - 20, 'shop'));

        Assert::same(
            $this->api->related(self::T1)['exceptions'][0]['frame'],
            ['file' => '/app/vendor/b.php', 'line' => null, 'function' => null],
        );
    }

    public function testHasErrorsCountsExceptionsAndErrorLogsOfTheProject(): void
    {
        $this->fill();
        // In T2 of project `other`: a Monolog error, and an exception of project `shop`
        $this->events->add(self::monolog('m1', 'ERROR', self::T2, $this->now - 50, 'other'));
        $this->events->add(new Event('e4', 'sentry', ['contexts' => ['trace' => ['trace_id' => self::T2]]], $this->now - 40, 'shop'));

        $row = $this->api->traces(project: 'other')['data'][0];

        Assert::same([$row['trace_id'], $row['exceptions'], $row['error_logs'], $row['status']], [self::T2, 0, 1, 'error']);
        Assert::same(\array_column($this->api->traces(hasErrors: '1')['data'], 'trace_id'), [self::T1, self::T2]);
        // A Monolog error of project `shop` is not an error of the part of T2 in `other`
        $this->events->delete('m1');
        $this->events->add(self::monolog('m2', 'CRITICAL', self::T2, $this->now - 30, 'shop'));
        Assert::same($this->api->traces(project: 'other')['data'][0]['error_logs'], 0);
        Assert::same($this->api->traces(project: 'other', hasErrors: '1')['data'], []);
    }

    public function testRelatedListsAtMost200Lines(): void
    {
        $this->fill();
        $batch = new Batch('shop');
        foreach (\range(1, 201) as $i) {
            $batch->logs[] = new Log("x$i", 'shop', 'info', "line $i", $this->now - 1000 + $i, Source::Sentry, self::T2);
        }
        $this->telemetry->add($batch);

        $related = $this->api->related(self::T2);

        Assert::same([\count($related['logs']), $related['logs_total']], [200, 201]);
        Assert::same($related['logs'][0]['id'], 'x201');
    }

    public function testFiltersByTheRootNotTheWholeTrace(): void
    {
        $now = $this->now;
        // Root `r` of 200 ms; the trace lasts 530 ms with a job of another transaction
        $this->telemetry->add(self::batch(
            'shop',
            new Transaction('root', 'shop', self::T1, 'r', null, 'POST /checkout', 'http.server', 'ok', $now - 10, $now - 9.8, Source::Sentry, 'api'),
            new Transaction('job', 'shop', self::T1, 'w', 'r', 'order job', 'queue.process', 'ok', $now - 9.6, $now - 9.47, Source::Sentry, 'worker'),
        ));
        $this->telemetry->add(self::batch(
            'shop',
            new Transaction('o', 'shop', self::T2, null, null, 'GET /', 'http.server', 'ok', $now - 20, $now - 19.7, Source::Sentry, 'api'),
        ));
        $ids = static fn(array|Error $result): array => \array_column($result['data'], 'trace_id');

        Assert::same($this->api->traces()['data'][0]['duration_ms'], 530);
        Assert::same($ids($this->api->traces(minDuration: '300')), [self::T2]);
        Assert::same($ids($this->api->traces(sort: 'duration')), [self::T2, self::T1]);
        Assert::same($ids($this->api->traces(name: 'job')), []);
    }

    public function testHasErrorsKeepsATraceWhoseOnlyErrorIsASpan(): void
    {
        $this->fill();

        // T2 of `other`: no exception or log of it, only a failed span
        $spans = new Batch('other');
        $spans->spans = [new Span('other', self::T2, 'f', null, 'o', 'db', 'SELECT', 'internal_error', $this->now - 7200, $this->now - 7199.5, Source::Sentry, 'worker')];
        $this->telemetry->add($spans);
        $row = $this->api->traces(project: 'other', hasErrors: '1')['data'][0];

        Assert::same([$row['trace_id'], $row['failed_spans'], $row['error_count'], $row['status']], [self::T2, 1, 1, 'error']);
        $detail = $this->api->trace(self::T2, project: 'other')['summary'];
        Assert::same($detail, \array_intersect_key($row, $detail));
        $shop = $this->api->trace(self::T1, project: 'shop')['summary'];
        Assert::same($shop, \array_intersect_key($this->api->traces(project: 'shop')['data'][0], $shop));
    }

    public function testTellsWhichTracesAreStored(): void
    {
        $this->fill();

        Assert::same($this->api->known(ids: self::T1 . ', unknown,' . self::T2 . ',' . self::T1), ['known' => [self::T1, self::T2]]);
        Assert::same($this->api->known(ids: self::T1 . ',' . self::T2, project: 'other'), ['known' => [self::T2]]);
        Assert::same($this->api->known(), ['known' => []]);
        // A trace of spans only has no page
        $spans = new Batch('shop');
        $spans->spans = [new Span('shop', 'bb', 's', null, null, 'db', 'SELECT', 'ok', $this->now, $this->now, Source::Otel, null)];
        $this->telemetry->add($spans);
        Assert::same($this->api->known(ids: 'bb'), ['known' => []]);

        $error = $this->api->known(ids: \implode(',', \range(1, 201)));
        Assert::instanceOf($error, Error::class);
        Assert::same($error->httpCode(), 400);
    }

    public function testTraceHasSummaryAndErrorsWithSpanAndFrame(): void
    {
        $this->fill();
        $this->events->add(new Event('e4', 'sentry', [
            'exception' => ['values' => [[
                'type' => 'LogicException',
                'value' => 'Nope',
                'stacktrace' => ['frames' => [
                    ['filename' => 'app/Http/Kernel.php', 'lineno' => 10, 'function' => 'handle', 'in_app' => true],
                    ['filename' => 'app/Orders.php', 'lineno' => 42, 'function' => 'list', 'in_app' => true],
                    ['abs_path' => '/app/vendor/lib/Db.php', 'lineno' => 7, 'in_app' => false],
                ]],
            ]]],
            'contexts' => ['trace' => ['trace_id' => self::T1, 'span_id' => 'db']],
            'timestamp' => $this->now - 21.25,
        ], $this->now - 20, 'shop'));
        $this->events->add(self::monolog('m1', 'ERROR', self::T1, $this->now - 50));

        $result = $this->api->trace(self::T1);
        $row = $this->api->traces()['data'][0];

        $summary = \array_intersect_key($row, $result['summary']);
        Assert::same($result['summary'], $summary);
        Assert::same([$result['summary']['exceptions'], $result['summary']['error_logs']], [3, 2]);
        // Of the Sentry and OTel logs that the tab it names lists
        Assert::same($result['related_log_count'], 2);
        Assert::same(\array_column($result['related_errors'], 'id'), ['e4', 'e2', 'e1']);
        Assert::same($result['related_errors'][0], [
            'id' => 'e4',
            'span_id' => 'db',
            'exception_type' => 'LogicException',
            'exception_value' => 'Nope',
            'message' => null,
            'frame' => ['file' => 'app/Orders.php', 'line' => 42, 'function' => 'list'],
            'received_at' => Json::time($this->now - 20),
            'event_ts' => Json::time($this->now - 21.25),
        ]);
        Assert::same([$result['related_errors'][1]['span_id'], $result['related_errors'][1]['frame']], [null, null]);
        // Without its own `timestamp` an event is of the time Trap received it
        Assert::same($result['related_errors'][1]['event_ts'], $result['related_errors'][1]['received_at']);
        Assert::same($this->api->trace(self::T1, project: 'shop')['summary']['exceptions'], 2);
    }

    public function testRelatedListsExceptionsAndLogsOfEverySource(): void
    {
        $this->fill();
        $this->events->add(self::monolog('m1', 'CRITICAL', self::T1, $this->now - 50));
        $this->events->add(self::monolog('m2', 'INFO', self::T2, $this->now - 40));

        $related = $this->api->related(self::T1);

        Assert::same($related['trace_id'], self::T1);
        Assert::same(\array_column($related['exceptions'], 'id'), ['e2', 'e1']);
        Assert::same(\array_column($related['logs'], 'id'), ['l3', 'm1', 'l2']);
        Assert::same($related['logs_total'], 3);
        Assert::same($related['logs'][1], [
            'source' => 'monolog',
            'id' => 'm1',
            'level' => 'fatal',
            'level_name' => 'CRITICAL',
            'body' => 'Disk full',
            'channel' => 'app',
            'service_name' => null,
            'trace_id' => self::T1,
            'span_id' => null,
            'timestamp' => Json::time($this->now - 50),
            'project' => 'shop',
            'attributes' => ['context' => ['trace_id' => self::T1], 'extra' => []],
        ]);
        Assert::same(
            [$related['logs'][2]['source'], $related['logs'][2]['service_name'], $related['logs'][2]['attributes']],
            ['otel', 'billing', null],
        );
        Assert::same(\array_column($this->api->related(self::T1, project: 'other')['exceptions'], 'id'), ['e1']);
        Assert::same($this->api->related(self::T1, project: 'other')['logs'], []);
        Assert::same($this->api->related('unknown'), ['trace_id' => 'unknown', 'exceptions' => [], 'logs' => [], 'logs_total' => 0]);
    }

    public function testShowsTraceWithEntrySpansOfOtherServices(): void
    {
        $this->fill();

        $result = $this->api->trace(self::T1);

        Assert::same($result['transaction']['id'], 'root');
        Assert::same($result['transaction']['span_id'], 'r1');
        Assert::same($result['transaction']['sources'], ['sentry', 'otel']);
        Assert::same(\array_column($result['spans'], 'span_id'), ['http', 'pay', 'db']);
        Assert::true($result['spans'][1]['is_transaction']);
        Assert::same($result['spans'][1]['transaction_id'], 'pay-txn');
        Assert::same($result['spans'][1]['attributes'], ['otel.kind' => 'server']);
        Assert::same($result['spans'][2]['peer_address'], 'pg');
        Assert::null($result['spans'][0]['attributes']);
        Assert::same(\array_column($result['related_errors'], 'id'), ['e2', 'e1']);
        Assert::same($result['related_log_count'], 2);
    }

    public function testTraceLinksTheLatestProfileOfItsTransaction(): void
    {
        $this->fill();
        $tagged = static fn(string $id): array => [Facets::TAG_PREFIX . 'sentry.transaction_id' => [$id]];
        Assert::null($this->api->trace(self::T1)['transaction']['profile_uuid']);

        $this->events->add(new Event('p1', 'profiler', [], $this->now - 2, facets: $tagged('root')));
        $this->events->add(new Event('p2', 'profiler', [], $this->now - 1, facets: $tagged('root')));
        $this->events->add(new Event('p3', 'profiler', [], $this->now, facets: $tagged('pay-txn')));
        $this->events->add(new Event('s', 'sentry', [], $this->now, facets: $tagged('root')));

        Assert::same($this->api->trace(self::T1)['transaction']['profile_uuid'], 'p2');
        $this->events->delete('p2');
        Assert::same($this->api->trace(self::T1)['transaction']['profile_uuid'], 'p1');
    }

    public function testTraceTellsRepeatedQueries(): void
    {
        $now = $this->now;
        $shop = new Batch('shop');
        $shop->transactions = [
            new Transaction('root', 'shop', self::T1, 'r1', null, 'GET /orders', 'http.server', 'ok', $now - 1, $now, Source::Sentry, 'shop-api'),
        ];
        for ($i = 1; $i <= 5; ++$i) {
            $data = $i === 4 ? ['code.filepath' => 'app/Orders.php', 'code.lineno' => 7] : [];
            $shop->spans[] = new Span('shop', self::T1, "q$i", 'r1', 'root', 'db.sql.query', "select * from items where order_id = $i", 'ok', $now - 0.5, $now - 0.499, Source::Sentry, 'shop-api', new Peer('db'), $data);
        }
        $billing = new Batch('billing');
        $billing->transactions = [
            new Transaction('pay', 'billing', self::T1, 'p1', 'r1', 'POST /pay', 'http.server', 'ok', $now - 1, $now, Source::Sentry, 'billing'),
        ];
        $this->telemetry->add($shop);
        $this->telemetry->add($billing);

        $all = $this->api->trace(self::T1);
        $other = $this->api->trace(self::T1, 'billing');

        Assert::count($all['n_plus_one'], 1);
        Assert::same(\array_diff_key($all['n_plus_one'][0], ['total_ms' => true]), [
            'transaction_id' => 'root',
            'query' => 'SELECT * FROM items WHERE order_id = ?',
            'count' => 5,
            'origin' => 'app/Orders.php:7',
            'span_ids' => ['q1', 'q2', 'q3', 'q4', 'q5'],
        ]);
        Assert::numeric($all['n_plus_one'][0]['total_ms'])->between(4.99, 5.01);
        Assert::same($other['n_plus_one'], []);
    }

    /**
     * A real OTel trace of a page that loads the posts of each author and the comments of each post, five levels
     * under a second server span nested in the root one.
     */
    #[DataSet([false], 'in one batch')]
    #[DataSet([true], 'server spans in the last batch')]
    public function testTraceTellsRepeatedQueriesOfOpenTelemetryRequest(bool $serverSpansLast): void
    {
        $mapper = new TelemetryMapper($this->telemetry);
        $json = (string) \file_get_contents(Info::TRAP_ROOT . '/tests/Stub/otlp-n-plus-one.json');
        foreach (self::otlpBatches($json, $serverSpansLast) as $batch) {
            $mapper->map((new JsonTracesDecoder())->decode($batch, new \DateTimeImmutable()));
        }

        $result = $this->api->trace('62dd1091b3b27f6bcad15ac76059212d');

        Assert::same(\array_map(
            static fn(array $finding): array => [$finding['count'], $finding['total_ms']],
            $result['n_plus_one'],
        ), [[20, 7.879], [5, 1.761]]);
        Assert::same(\array_unique(\array_column($result['n_plus_one'], 'transaction_id')), [$result['transaction']['id']]);
        Assert::same(\array_column($result['n_plus_one'], 'query'), [
            'SELECT "comment"."id" AS "c0", "comment"."author" AS "c1", "comment"."body" AS "c2", "comment"."post_id" AS "c3" FROM "comments" AS "comment" WHERE "comment"."post_id" = ? ORDER BY "comment"."id" ASC',
            'SELECT "post"."id" AS "c0", "post"."title" AS "c1", "post"."author_id" AS "c2" FROM "posts" AS "post" WHERE "post"."author_id" = ?',
        ]);
        Assert::same($result['n_plus_one'][1]['span_ids'], [
            '83579d2dd81d364a', '038790f14ff51076', 'f7f1a9cc8692a6cf', 'e740ecfaeb30a69a', '44a8b7a250b809e1',
        ]);
    }

    public function testUnknownTraceIsNotFound(): void
    {
        $this->fill();

        $result = $this->api->trace('ffffffffffffffffffffffffffffffff');

        Assert::instanceOf($result, Error::class);
        Assert::same($result->httpCode(), 404);
        Assert::same($result->jsonSerialize(), ['message' => 'trace not found', 'code' => 404, 'kind' => 'not_found']);
    }

    public function testFiltersLogs(): void
    {
        $this->fill();

        $all = $this->api->logs();
        $errors = $this->api->logs(level: 'warn, error');
        $related = $this->api->logs(traceId: self::T1);

        Assert::same(\array_column($all['data'], 'body'), ['newest', 'trace log', 'old']);
        Assert::same(\array_column($errors['data'], 'body'), ['newest', 'old']);
        Assert::same(\array_column($related['data'], 'trace_exists'), [true, true]);
        Assert::same(\array_column($this->api->logs(source: 'otel')['data'], 'body'), ['trace log']);
        Assert::same(\array_column($this->api->logs(spanId: 'http')['data'], 'body'), ['newest']);
        Assert::same($all['data'][1]['service_name'], 'billing');
        Assert::instanceOf($this->api->logs(source: 'x'), Error::class);
    }

    public function testFiltersMetrics(): void
    {
        $this->fill();

        Assert::same(\array_column($this->api->metrics()['data'], 'name'), ['http.requests', 'queue.depth']);
        Assert::same(\array_column($this->api->metrics(search: 'HTTP')['data'], 'name'), ['http.requests']);
        Assert::same(\array_column($this->api->metrics(type: 'gauge')['data'], 'name'), ['queue.depth']);
        Assert::same(\array_column($this->api->metrics(name: 'queue.depth', traceId: self::T1)['data'], 'name'), []);
        Assert::same($this->api->metrics()['data'][0]['value'], 3.0);
    }

    public function testFiltersMetricsBySourceUnitAndService(): void
    {
        $this->fill();
        $this->telemetry->add(self::otelMetrics('shop', new Metric('m3', 'shop', 'http.requests', 'counter', 4, $this->now - 4, Source::Otel, 'ms', service: 'api')));

        Assert::same(\array_column($this->api->metrics(source: 'otel')['data'], 'id'), ['m3']);
        Assert::same(\array_column($this->api->metrics(unit: 'ms')['data'], 'id'), ['m3']);
        Assert::same(\array_column($this->api->metrics(service: 'api')['data'], 'id'), ['m3']);
        $refused = $this->api->metrics(source: 'statsd');
        Assert::instanceOf($refused, Error::class);
        Assert::same($refused->httpCode(), 400);
    }

    public function testMetricNamesOfThePeriod(): void
    {
        $this->fill();

        $lastHour = $this->api->metricNames(self::request('names', ''));
        $all = $this->api->metricNames(self::request('names', 'window=all'));
        $other = $this->api->metricNames(self::request('names', 'window=all&project=other'));

        Assert::same(\array_column($lastHour['data'], 'name'), ['http.requests'], 'The last 60 minutes by default.');
        Assert::same(\array_column($all['data'], 'name'), ['http.requests', 'queue.depth']);
        Assert::same(\array_column($other['data'], 'name'), ['queue.depth']);
        Assert::same([$all['data'][0]['points'], $all['data'][0]['has_traces'], $all['data'][0]['source']], [1, true, 'sentry']);
    }

    public function testMetricSeriesOfNamedMetrics(): void
    {
        $this->fill();
        // Whole steps of 60 s: the grid starts at a multiple of its step
        $to = \intdiv((int) \floor($this->now), 60) * 60 + 60;
        $from = $to - 600;

        $result = $this->api->metricSeries(self::request('series', "name=http.requests&name=absent&from=$from&to=$to&step=60&by=service"));
        $all = $this->api->metricSeries(self::request('series', 'name=http.requests&name=queue.depth&window=all'));

        Assert::count($result['metrics'], 1, 'A metric without points is left out.');
        $chart = $result['metrics'][0];
        Assert::same([$chart['name'], $chart['type'], $chart['step'], $chart['steps'], $chart['by']], ['http.requests', 'counter', 60, 10, 'service']);
        Assert::same(\array_sum(\array_filter($chart['series'][0]['increase'])), 3.0);
        Assert::same($chart['exemplars'][0]['trace_id'], self::T1);
        Assert::same(\array_column($all['metrics'], 'name'), ['http.requests', 'queue.depth'], 'window=all reaches the oldest point.');
    }

    #[DataSet([''], 'no name')]
    #[DataSet(['name='], 'an empty name')]
    #[DataSet(['name=m&step=0'], 'a zero step')]
    #[DataSet(['name=m&limit=51'], 'too many lines')]
    #[DataSet(['name=m&buckets=x'], 'buckets not a boolean')]
    #[DataSet(['name=m&source=x'], 'an unknown source')]
    #[DataSet(['name=m&attr.=1'], 'an attribute without a key')]
    #[DataSet(['name=m&attr.a%22b=1'], 'a quote in an attribute key')]
    public function testMetricSeriesRefusesABadQuery(string $query): void
    {
        $result = $this->api->metricSeries(self::request('series', $query));

        Assert::instanceOf($result, Error::class);
        Assert::same($result->httpCode(), 400);
    }

    public function testMetricNamesTakeWholeSecondsOfThePeriod(): void
    {
        $t = 1_800_000_000;
        $this->telemetry->add(self::otelMetrics(
            'shop',
            self::counter('before', $t - 0.5),
            self::counter('first', (float) $t),
            self::counter('last', $t + 10.9),
            self::counter('after', $t + 11.0),
            new Metric('untimed', 'shop', 'untimed', 'counter', 1, null, Source::Sentry),
        ));

        $names = $this->api->metricNames(self::request('names', \sprintf('from=%s&to=%s', $t + 0.4, $t + 10.2)));
        $all = $this->api->metricNames(self::request('names', 'window=all'));

        Assert::same(\array_column($names['data'], 'name'), ['first', 'last']);
        Assert::same(\array_column($all['data'], 'name'), ['after', 'before', 'first', 'last'], 'A point without a time is in no period.');
    }

    public function testMetricSeriesTakesTheStepAndLimitAsked(): void
    {
        $t = 1_800_000_000;
        $this->telemetry->add(self::otelMetrics(
            'shop',
            self::counter('c', $t + 1.0, 'a'),
            self::counter('c', $t + 2.0, 'b'),
            self::counter('c', $t + 3.0, 'b'),
        ));
        $period = \sprintf('name=c&from=%d&to=%d', $t, $t + 60);

        $stepped = $this->api->metricSeries(self::request('series', "$period&step=7"))['metrics'][0];
        $limited = $this->api->metricSeries(self::request('series', "$period&by=service&limit=1"))['metrics'][0];
        $default = $this->api->metricSeries(self::request('series', "$period&by=service"))['metrics'][0];

        Assert::same($stepped['step'], 7);
        Assert::same(\array_column($limited['series'], 'label'), ['b', ''], 'The biggest line, then the rest summed up.');
        Assert::same(\array_column($default['series'], 'label'), ['b', 'a']);
    }

    #[DataSet(['step=1', true])]
    #[DataSet(['step=31622400', true])]
    #[DataSet(['step=31622401', false])]
    #[DataSet(['step=a5', false])]
    #[DataSet(['step=5a', false])]
    #[DataSet(['limit=1', true])]
    #[DataSet(['limit=50', true])]
    #[DataSet(['limit=a5', false])]
    #[DataSet(['limit=5a', false])]
    public function testMetricSeriesStepAndLimitBounds(string $query, bool $accepted): void
    {
        $result = $this->api->metricSeries(self::request('series', "name=c&window=all&$query"));

        Assert::same(\is_array($result), $accepted);
    }

    #[DataSet(['1', true])]
    #[DataSet(['t', true])]
    #[DataSet(['T', true])]
    #[DataSet(['true', true])]
    #[DataSet(['TRUE', true])]
    #[DataSet(['True', true])]
    #[DataSet(['', false])]
    #[DataSet(['0', false])]
    #[DataSet(['f', false])]
    #[DataSet(['F', false])]
    #[DataSet(['false', false])]
    #[DataSet(['FALSE', false])]
    #[DataSet(['False', false])]
    public function testMetricSeriesBucketsTakeTheBooleansOfGo(string $value, bool $buckets): void
    {
        $t = 1_800_000_000;
        $this->telemetry->add(self::otelMetrics('shop', new Metric('d', 'shop', 'd', 'distribution', 5, $t + 1.0, Source::Sentry)));

        $chart = $this->api->metricSeries(self::request('series', \sprintf('name=d&from=%d&to=%d&buckets=%s', $t, $t + 60, $value)))['metrics'][0];

        Assert::same(isset($chart['series'][0]['buckets']), $buckets);
    }

    public function testMetricSeriesOfAnEmptyPeriodIsOneMinute(): void
    {
        $t = 1_800_000_000;
        $this->telemetry->add(self::otelMetrics('shop', self::counter('c', $t + 30.0)));

        $chart = $this->api->metricSeries(self::request('series', \sprintf('name=c&from=%d&to=%d', $t + 30, $t + 30)))['metrics'][0];

        Assert::same([$chart['from'], $chart['step'], $chart['steps']], [$t + 30, 1, 60]);
    }

    public function testMetricSeriesWithoutAStartBeginsAtTheEarliestPointOrAnHourBeforeItsEnd(): void
    {
        $t = 1_800_000_000;
        $this->telemetry->add(self::otelMetrics('shop', self::counter('c', $t + 90.0)));

        $fromPoint = $this->api->metricSeries(self::request('series', \sprintf('name=c&to=%d', $t + 220)))['metrics'][0];
        $hourBack = $this->api->metricSeries(self::request('series', \sprintf('name=c&to=%d', $t + 90)))['metrics'][0];

        Assert::same([$fromPoint['from'], $fromPoint['step']], [$t + 90, 2]);
        Assert::same([$hourBack['from'], $hourBack['step']], [$t + 90 - 3600, 30], 'A point at the end leaves no period before it.');
    }

    #[DataSet([200, 2.0], 'a clock up to 5 minutes ahead stretches the chart')]
    #[DataSet([400, 1.0], 'a point beyond that stretches nothing and is left out')]
    public function testMetricSeriesReachesAPointOfTheNearFutureOnly(int $ahead, float $increase): void
    {
        $now = \microtime(true);
        $this->telemetry->add(self::otelMetrics('shop', self::counter('c', $now - 100), self::counter('c', $now + $ahead)));

        $chart = $this->api->metricSeries(self::request('series', 'name=c&window=all'))['metrics'][0];

        Assert::same(\array_sum(\array_filter($chart['series'][0]['increase'], static fn(?float $v): bool => $v !== null)), $increase);
    }

    public function testMetricRequestsNameAtMost100Metrics(): void
    {
        $query = \implode('&', \array_map(static fn(int $i): string => "name=m$i", \range(0, 100)));

        $names = $this->api->metricNames(self::request('names', $query));
        $series = $this->api->metricSeries(self::request('series', $query));

        Assert::instanceOf($names, Error::class);
        Assert::instanceOf($series, Error::class);
    }

    public function testMatchesTraceIdsInAnyCase(): void
    {
        $this->fill();

        Assert::same(\array_column($this->api->logs(traceId: \strtoupper(self::T1))['data'], 'body'), ['newest', 'trace log']);
        Assert::same(\array_column($this->api->metrics(traceId: \strtoupper(self::T1))['data'], 'name'), ['http.requests']);
    }

    public function testClearsOneProject(): void
    {
        $this->fill();

        $this->clear()->clear(project: 'shop');

        Assert::same($this->totals(), ['exceptions' => 1, 'traces' => 1, 'logs' => 1, 'metrics' => 1, 'feedback' => 0]);
        Assert::notBlank($this->events->get('other'));
    }

    public function testClearsWhatTrapReceivedUntilAMoment(): void
    {
        $now = 100.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $events = new EventStore(clock: $clock);
        $telemetry = new TelemetryStore(clock: $clock);
        $clear = new ClearController(new Logger(), $events, $telemetry);
        $events->add(new Event('old', 'sentry', ['exception' => ['values' => [['type' => 'E']]]], 1.0));
        $old = new Batch('default');
        $old->logs = [new Log('l1', 'default', 'error', 'old', 1.0, Source::Sentry)];
        $telemetry->add($old);
        $now = 200.0;
        $events->add(new Event('new', 'sentry', ['exception' => ['values' => [['type' => 'E']]]], 1.0));
        $new = new Batch('default');
        $new->logs = [new Log('l2', 'default', 'error', 'new', 1.0, Source::Sentry)];
        $telemetry->add($new);

        $answer = $clear->clear(until: '150');
        $refused = $clear->clear(until: 'soon');

        Assert::same([$answer->httpCode(), $refused->httpCode()], [200, 400]);
        Assert::same(\array_keys(\iterator_to_array($events)), ['new']);
        Assert::same(\array_map(static fn(Log $log): string => $log->id, $telemetry->logs()), ['l2']);
    }

    public function testClearsEverything(): void
    {
        $this->fill();

        $this->clear()->clear();

        Assert::same($this->totals(), ['exceptions' => 0, 'traces' => 0, 'logs' => 0, 'metrics' => 0, 'feedback' => 0]);
        Assert::notBlank($this->events->get('other'));
    }

    public function testServiceMapDrawsServicesCallsAndExternals(): void
    {
        $this->fill();

        $map = $this->api->serviceMap();

        Assert::same($map['window_minutes'], 60);
        Assert::same($map['bucket_seconds'], 60);
        Assert::same(
            \array_map(static fn(array $node): array => [$node['id'], $node['label'], $node['kind'], $node['request_count']], $map['nodes']),
            [['billing', 'billing', 'service', 1], ['shop-api', 'shop-api', 'service', 1], ['pg', 'DB: pg', 'external', 1]],
        );
        Assert::same(
            \array_map(static fn(array $edge): array => [$edge['source'], $edge['target'], $edge['op_type'], $edge['error_count']], $map['edges']),
            [['billing', 'pg', 'db', 0], ['shop-api', 'billing', 'http', 1]],
        );
        $edge = $map['edges'][1];
        Assert::same([$edge['avg_duration_ms'], $edge['p95_duration_ms'], $edge['error_rate'], $edge['trace_count']], [700, 700, 1.0, 1]);
        Assert::same($edge['traces'][0]['trace_id'], self::T1);
        Assert::same(\array_sum(\array_column($edge['buckets'], 'count')), 1);
    }

    public function testServiceMapPeriodAndProject(): void
    {
        $this->fill();

        Assert::count($this->api->serviceMap(window: 'all')['nodes'], 4);
        Assert::same(\array_column($this->api->serviceMap(project: 'other', window: 'all')['nodes'], 'id'), ['worker']);
        Assert::same($this->api->serviceMap(window: '30')['window_minutes'], 30);
        // Past the microseconds an integer holds: compared as they are, not wrapped round
        $edges = static fn(array $map): array => \array_map(
            static fn(array $edge): array => [$edge['source'], $edge['target'], $edge['request_count']],
            $map['edges'],
        );
        Assert::same($edges($this->api->serviceMap(from: '1', to: '1e20')), $edges($this->api->serviceMap(window: 'all')));
        Assert::same($this->api->serviceMap(from: '1e20')['edges'], []);
    }

    public function testServiceMapEdgeListsTraces(): void
    {
        $this->fill();

        $result = $this->api->serviceMapEdge(source: 'shop-api', target: 'billing', opType: 'http');

        Assert::same($result['total'], 1);
        Assert::same([$result['traces'][0]['trace_id'], $result['traces'][0]['duration_ms'], $result['traces'][0]['is_error']], [self::T1, 700, true]);
        Assert::same($this->api->serviceMapEdge(source: 'shop-api', target: 'billing', opType: 'queue')['total'], 0);
        Assert::same($this->api->serviceMapEdge(source: 'shop-api', target: 'billing', offset: 1)['traces'], []);
        Assert::instanceOf($this->api->serviceMapEdge(source: 'shop-api'), Error::class);
    }

    public function testSequenceListsCallsInTimeOrder(): void
    {
        $this->fill();

        $result = $this->api->sequence(self::T1);

        Assert::same($result['services'], ['shop-api', 'billing']);
        [$http, $db] = $result['calls'];
        Assert::same([$http['from'], $http['to'], $http['op_type'], $http['is_error']], ['shop-api', 'billing', 'http', true]);
        Assert::same($http['callee']['transaction_id'], 'pay-txn');
        Assert::same($http['late_ms'], -100);
        Assert::same([$db['from'], $db['to'], $db['callee'], $db['late_ms']], ['billing', 'pg', null, null]);
        Assert::instanceOf($this->api->sequence('ffffffffffffffffffffffffffffffff'), Error::class);
    }

    public function testCalleeOfSpansOnlyAndOfTransactionSpans(): void
    {
        $now = $this->now;
        $batch = new Batch('default');
        $batch->transactions = [
            new Transaction('root', 'default', self::T1, 'r', null, 'GET /', 'http.server', 'ok', $now - 10, $now - 9, Source::Sentry, 'web'),
            // A transaction without a service name, whose span names the service
            new Transaction('anon', 'default', self::T1, 'a', 'c2', 'job', 'task', 'ok', $now - 9.5, $now - 9.4, Source::Sentry, null),
        ];
        $batch->spans = [
            new Span('default', self::T1, 'c1', 'r', 'root', 'http.client', 'GET http://api/', 'ok', $now - 9.9, $now - 9.8, Source::Sentry, 'web', new Peer('http', 'api')),
            // A v2 / OTel span of another service, no transaction
            new Span('default', self::T1, 'api1', 'c1', null, 'http.server', 'GET /', 'error', $now - 9.89, $now - 9.79, Source::Otel, 'api'),
            new Span('default', self::T1, 'c2', 'r', 'root', 'http.client', 'POST http://jobs/', 'ok', $now - 9.6, $now - 9.3, Source::Sentry, 'web', new Peer('http', 'jobs')),
            new Span('default', self::T1, 'j1', 'a', 'anon', 'task', 'run', 'ok', $now - 9.5, $now - 9.4, Source::Sentry, 'jobs-worker'),
        ];
        $this->telemetry->add($batch);

        $sequence = $this->api->sequence(self::T1);
        $map = $this->api->serviceMap();

        Assert::same(\array_column($sequence['calls'], 'to'), ['api', 'jobs']);
        Assert::same($sequence['calls'][0]['callee']['transaction_id'], null);
        Assert::true($sequence['calls'][0]['callee']['is_error']);
        Assert::same($sequence['calls'][0]['late_ms'], 10);
        Assert::same(\array_column($map['edges'], 'target'), ['api', 'jobs-worker']);
    }

    public function testEdgeStatsAndTraceOrder(): void
    {
        $now = $this->now;
        $batch = new Batch('default');
        $traces = ['a' => [-30.0, true], 'b' => [-10.0, false], 'c' => [-20.0, false]];
        foreach ($traces as $id => [$start, $error]) {
            $traceId = \str_repeat($id, 32);
            $batch->transactions[] = new Transaction("t$id", 'default', $traceId, "r$id", null, 'GET /', 'http.server', 'ok', $now + $start, $now + $start + 1, Source::Sentry, 'web');
            $batch->spans[] = new Span('default', $traceId, "s$id", "r$id", "t$id", 'db', 'SELECT', $error ? 'internal_error' : 'ok', $now + $start, $now + $start + 0.005, Source::Sentry, 'web', new Peer('db', 'pg'));
        }
        // Durations 1..17 ms in one more trace: with the three 5 ms ones, the nearest-rank p95 of 20 is the 19th
        for ($i = 1; $i <= 17; ++$i) {
            $batch->spans[] = new Span('default', \str_repeat('d', 32), "d$i", null, null, 'db', 'SELECT', 'ok', $now - 5, $now - 5 + $i / 1000, Source::Sentry, 'web', new Peer('db', 'pg'));
        }
        $this->telemetry->add($batch);

        $edge = $this->api->serviceMap()['edges'][0];
        $traces = $this->api->serviceMapEdge(source: 'web', target: 'pg');

        Assert::same([$edge['request_count'], $edge['error_count'], $edge['avg_duration_ms'], $edge['p95_duration_ms']], [20, 1, 8, 16]);
        Assert::same(\array_column($traces['traces'], 'trace_id'), [\str_repeat('a', 32), \str_repeat('d', 32), \str_repeat('b', 32), \str_repeat('c', 32)]);
    }

    public function testServiceMapSurvivesFarApartTimes(): void
    {
        $batch = new Batch('default');
        for ($i = 0; $i < 2; ++$i) {
            $batch->spans[] = new Span('default', self::T1, "c$i", null, null, 'db', 'SELECT', 'ok', -9e15, $this->now - 1, Source::Sentry, 'web', new Peer('db', 'pg'));
        }
        $this->telemetry->add($batch);

        $edge = $this->api->serviceMap(window: 'all')['edges'][0];

        Assert::same([$edge['avg_duration_ms'], $edge['p95_duration_ms']], [Span::MAX_DURATION_MS, Span::MAX_DURATION_MS]);
    }

    public function testLargeTraceIsMappedFast(): void
    {
        $now = $this->now;
        $batch = new Batch('default');
        for ($i = 0; $i < 5_000; ++$i) {
            $batch->spans[] = new Span('default', self::T1, "c$i", 'r', null, 'http.client', 'GET http://api/', 'ok', $now - 9, $now - 8, Source::Sentry, 'web', new Peer('http', 'api'));
            $batch->spans[] = new Span('default', self::T1, "s$i", "c$i", null, 'http.server', 'GET /', 'ok', $now - 9, $now - 8, Source::Otel, 'api');
        }
        $this->telemetry->add($batch);
        $started = \microtime(true);

        $map = $this->api->serviceMap();
        $sequence = $this->api->sequence(self::T1);

        Assert::numeric(\microtime(true) - $started)->lessThan(2.0);
        Assert::same($map['edges'][0]['request_count'], 5_000);
        Assert::count($sequence['calls'], 5_000);
    }

    public function testScopeReadsTheQuery(): void
    {
        Assert::same(Scope::fromQuery(window: '2h', now: 10000.0)->from, 2800.0);
        Assert::same(Scope::fromQuery(window: '15m', from: '100', now: 10000.0)->from, 100.0);
        Assert::same(Scope::fromQuery(to: '1970-01-01T00:01:00Z')->to, 60.0);
        Assert::null(Scope::fromQuery(window: 'all')->from);
        Assert::null(Scope::fromQuery(project: ' ')->project);
        Assert::same(Scope::parseWindow('99999999999999999999h'), 3_600_000_000);
        Assert::same(Json::pageNumber(\PHP_INT_MAX), 1_000_000);
        Assert::false((new Scope(from: 1.0))->contains('default', null));
        Assert::true((new Scope())->contains('default', null));
    }

    public function testListsFeedbackNewestFirstByProjectPeriodAndError(): void
    {
        $this->fillFeedback();

        $all = $this->api->feedback();
        Assert::same($all['meta'], ['total' => 3, 'page' => 1, 'limit' => 100]);
        Assert::same(\array_column($all['data'], 'message'), ['Later', 'Billing', 'Broken']);
        Assert::same(\array_keys($all['data'][2]), [
            'id', 'project', 'event_id', 'feedback_id', 'name', 'email', 'message', 'url', 'source', 'received_at', 'payload',
        ]);
        Assert::same($all['data'][2]['received_at'], Json::time($this->now - 7200));

        Assert::same(\array_column($this->api->feedback(project: 'shop')['data'], 'message'), ['Later', 'Broken']);
        Assert::same(\array_column($this->api->feedback(window: '1h')['data'], 'message'), ['Later', 'Billing']);
        Assert::same(
            \array_column($this->api->feedback(eventId: '5A9D3B2C-1E4F-4A6B-8C7D-0E1F2A3B4C5D')['data'], 'message'),
            ['Broken'],
        );
        Assert::same($this->api->feedback(limit: 1, page: 2)['data'][0]['message'], 'Billing');
        Assert::same($this->api->counts(project: 'shop')['feedback'], 2);
        Assert::same($this->api->counts(window: '1h')['feedback'], 2);
    }

    public function testClearDeletesFeedbackOfProjectButOnPinnedErrors(): void
    {
        $this->fillFeedback();
        $this->events->add(new Event('e9', 'sentry', ['event_id' => '5a9d3b2c1e4f4a6b8c7d0e1f2a3b4c5d'], $this->now, 'shop'));
        $this->events->pin('e9');

        $this->clear()->clear(project: 'shop', keep_pinned: '1');
        Assert::same(\array_column($this->api->feedback()['data'], 'message'), ['Billing', 'Broken']);

        $this->clear()->clear(project: 'shop');
        Assert::same(\array_column($this->api->feedback()['data'], 'message'), ['Billing']);

        $this->clear()->clear();
        Assert::same($this->api->feedback()['data'], []);
    }

    /**
     * @return list<string> The OTLP JSON documents to send, in order.
     */
    private static function otlpBatches(string $json, bool $serverSpansLast): array
    {
        if (!$serverSpansLast) {
            return [$json];
        }

        /** @var array{resourceSpans: list<array{scopeSpans: list<array{spans: list<array{kind: int}>}>}>} $doc */
        $doc = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $spans = $doc['resourceSpans'][0]['scopeSpans'][0]['spans'];
        $batches = [];
        foreach ([false, true] as $server) {
            $doc['resourceSpans'][0]['scopeSpans'][0]['spans'] = \array_values(\array_filter(
                $spans,
                static fn(array $span): bool => ($span['kind'] === 2) === $server,
            ));
            $batches[] = \json_encode($doc, \JSON_THROW_ON_ERROR);
        }

        return $batches;
    }

    /**
     * @param non-empty-string $project
     */
    private static function batch(string $project, Transaction ...$transactions): Batch
    {
        $batch = new Batch($project);
        $batch->transactions = \array_values($transactions);

        return $batch;
    }

    /**
     * A Monolog record of the feed, as the Monolog module stores it.
     *
     * @param non-empty-string $uuid
     * @param non-empty-string $trace
     */
    private static function monolog(string $uuid, string $level, string $trace, float $time, string $project = 'shop'): Event
    {
        return new Event($uuid, 'monolog', [
            'message' => 'Disk full',
            'level_name' => $level,
            'channel' => 'app',
            'context' => ['trace_id' => $trace],
            'extra' => [],
        ], $time, $project, facets: [Facets::TRACE => [$trace], Facets::LEVEL => [\strtolower($level)]]);
    }

    private static function request(string $endpoint, string $query): ServerRequest
    {
        return new ServerRequest('GET', "http://127.0.0.1/api/sentry/metrics/$endpoint" . ($query === '' ? '' : "?$query"));
    }

    private static function counter(string $name, float $time, string $service = 'api'): Metric
    {
        static $id = 0;

        return new Metric('c' . ++$id, 'shop', $name, 'counter', 1, $time, Source::Sentry, service: $service);
    }

    private static function otelMetrics(string $project, Metric ...$metrics): Batch
    {
        $batch = new Batch($project);
        $batch->metrics = $metrics;

        return $batch;
    }

    private function fillFeedback(): void
    {
        $add = function (string $project, string $eventId, string $message, float $time): void {
            $batch = new Batch($project);
            $batch->feedback[] = new Feedback(
                "f-$message",
                $project,
                $eventId,
                '',
                'Ann',
                'ann@example.com',
                $message,
                'http://shop.test/',
                Feedback::SOURCE_FEEDBACK,
                $time,
            );
            $this->telemetry->add($batch);
        };
        $add('shop', '5a9d3b2c1e4f4a6b8c7d0e1f2a3b4c5d', 'Broken', $this->now - 7200);
        $add('billing', '', 'Billing', $this->now - 120);
        $add('shop', '', 'Later', $this->now - 60);
    }

    /**
     * The counts without `by_source`.
     */
    private function totals(?string $project = null, ?string $window = null): array
    {
        $counts = $this->api->counts(project: $project, window: $window);
        unset($counts['by_source']);

        return $counts;
    }

    private function clear(): ClearController
    {
        return new ClearController(new Logger(), $this->events, $this->telemetry);
    }

    /**
     * Shop: trace T1 (Sentry root, OTel service), errors, logs, metric in the last hour.
     * Other: trace T2, an error and a log two hours old. Plus a non-Sentry event.
     */
    private function waitForTraces(string $query): array|Error
    {
        return $this->api->tracesWait(new ServerRequest('GET', "/api/traces/wait?{$query}"));
    }

    /**
     * A transaction of the trace T2 of `other`, after {@see self::fill()}.
     */
    private function addLateJob(): void
    {
        $batch = new Batch('other');
        $batch->transactions = [
            new Transaction('late', 'other', self::T2, 'l1', 'o', 'late job', 'queue.task', 'ok', $this->now - 7100, $this->now - 7099, Source::Sentry, 'worker'),
        ];
        $this->telemetry->add($batch);
    }

    private function fill(): void
    {
        $now = $this->now;
        $exception = static fn(bool $handled): array => [
            'exception' => ['values' => [['type' => 'RuntimeException', 'value' => 'Boom', 'mechanism' => ['handled' => $handled]]]],
            'contexts' => ['trace' => ['trace_id' => self::T1]],
        ];
        $this->events->add(new Event('e1', 'sentry', $exception(true), $now - 7200, 'other'));
        $this->events->add(new Event('e2', 'sentry', $exception(false) + ['level' => 'fatal'], $now - 60, 'shop'));
        $this->events->add(new Event('e3', 'sentry', ['message' => ['formatted' => 'Hello'], 'level' => 'info'], $now - 30, 'shop'));
        $this->events->add(new Event('f', 'sentry', ['type' => 'feedback', 'contexts' => ['feedback' => ['message' => 'Hi']]], $now - 30, 'shop'));
        $this->events->add(new Event('t', 'sentry', ['type' => 'transaction', 'spans' => []], $now - 30, 'shop'));
        $this->events->add(new Event('other', 'var-dump', ['x' => 1], $now - 30, 'shop'));

        $shop = new Batch('shop');
        $shop->transactions = [
            new Transaction('pay-txn', 'shop', self::T1, 'pay', 'http', 'POST /pay', 'http.server', 'ok', $now - 99.7, $now - 99.2, Source::Otel, 'billing', ['otel.kind' => 'server']),
            new Transaction('root', 'shop', self::T1, 'r1', null, 'GET /orders', 'http.server', 'ok', $now - 100, $now - 99, Source::Sentry, 'shop-api'),
        ];
        $shop->spans = [
            new Span('shop', self::T1, 'http', 'r1', 'root', 'http.client', 'POST http://billing/pay', 'internal_error', $now - 99.8, $now - 99.1, Source::Sentry, 'shop-api', new Peer('http', 'billing')),
            new Span('shop', self::T1, 'db', 'pay', null, 'db', 'INSERT', 'ok', $now - 99.6, $now - 99.5, Source::Otel, 'billing', new Peer('db', 'pg')),
        ];
        $shop->logs = [
            new Log('l2', 'shop', 'info', 'trace log', $now - 99, Source::Otel, self::T1, service: 'billing'),
            new Log('l3', 'shop', 'error', 'newest', $now - 10, Source::Sentry, self::T1, 'http'),
        ];
        $shop->metrics = [new Metric('m1', 'shop', 'http.requests', 'counter', 3, $now - 5, Source::Sentry, traceId: self::T1)];
        $this->telemetry->add($shop);

        $other = new Batch('other');
        $other->transactions = [
            new Transaction('o', 'other', self::T2, null, null, 'job', 'queue.task', 'ok', $now - 7200, $now - 7199, Source::Sentry, 'worker'),
        ];
        $other->logs = [new Log('l1', 'other', 'warn', 'old', $now - 7200, Source::Sentry)];
        $other->metrics = [new Metric('m2', 'other', 'queue.depth', 'gauge', 1, $now - 7200, Source::Sentry)];
        $this->telemetry->add($other);
    }
}
