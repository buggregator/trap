<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\Protocol\McpServer;
use Buggregator\Trap\Module\Mcp\Tool\ClearEvents;
use Buggregator\Trap\Module\Mcp\Tool\DeleteEvent;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Sentry\Frame\EnvelopeItem;
use Buggregator\Trap\Module\Sentry\Frame\SentryEnvelope;
use Buggregator\Trap\Module\Sentry\Frontend\EnvelopeMapper;
use Buggregator\Trap\Module\Tracing\Frame\OtlpTraces;
use Buggregator\Trap\Module\Tracing\Frame\Trace\ResourceSpans;
use Buggregator\Trap\Module\Tracing\Frame\Trace\ScopeSpans;
use Buggregator\Trap\Module\Tracing\Frame\Trace\Span;
use Buggregator\Trap\Module\Tracing\Frame\Trace\SpanEvent;
use Buggregator\Trap\Module\Tracing\Frame\Trace\SpanKind;
use Buggregator\Trap\Module\Tracing\Frame\Trace\SpanStatus;
use Buggregator\Trap\Module\Tracing\Frame\Trace\StatusCode;
use Buggregator\Trap\Module\Tracing\Frontend\TelemetryMapper;
use Buggregator\Trap\Module\Tracing\Mcp\ListTraces;
use Buggregator\Trap\Module\Tracing\Mcp\TraceFilterArguments;
use Buggregator\Trap\Server\Config\Events as EventsConfig;
use Buggregator\Trap\Server\Config\Telemetry as TelemetryConfig;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\Peer;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span as TelemetrySpan;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\SpanCondition;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Buggregator\Trap\Server\Telemetry\View\TraceFilter;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ListTraces::class)]
#[Covers(TraceFilter::class)]
#[Covers(TraceSummary::class)]
#[Covers(SpanCondition::class)]
#[Covers(TraceEvents::class)]
final class ListTracesTest
{
    /** Unix nanoseconds of the start of the traces: 0 is an unset time in OTLP */
    private const BASE = 1_700_000_000_000_000_000;

    public function testListsOldestChangeFirstWithTheFieldsOfTheWebUi(): void
    {
        $trap = new Trap();
        $store = $trap->get(TelemetryStore::class);
        self::receive($trap, self::frame('shop', self::span('a', 1, null, 'GET /cart', 0, 2_500_000)));
        self::receive($trap, self::frame('shop', self::span('b', 2, null, 'GET /orders', 0, 1)));
        self::receive($trap, self::frame('db', self::span('a', 3, 1, 'query', 1_000_000, 4_000_000, StatusCode::Error)));

        $result = $trap->get(ListTraces::class)->call([]);

        Assert::same(self::ids($result), [self::traceId('b'), self::traceId('a')]);
        Assert::same(\array_diff_key($result['traces'][1], ['updated_timestamp' => true]), [
            'trace_id' => self::traceId('a'),
            'transaction_id' => self::traceId('a') . '-0000000000000001',
            'transaction_name' => 'GET /cart',
            'op' => 'internal',
            'status' => 'error',
            'root_status' => 'ok',
            'timestamp' => 1_700_000_000.0,
            'duration_ms' => 4.0,
            'services' => ['shop', 'db'],
            'sources' => ['otel'],
            'projects' => ['default'],
            'span_count' => 2,
            'error_count' => 1,
            'failed_spans' => 1,
            'exceptions' => 0,
            'error_logs' => 0,
            'n_plus_one_count' => 0,
        ]);
        Assert::true(\is_float($result['traces'][1]['updated_timestamp']));
        Assert::same($result['traces'][0]['status'], 'ok');
        Assert::same($result['cursor'], 't.' . $store->id . ':3');
        Assert::false($result['has_more']);
    }

    public function testCursorGivesOnlyChangedTraces(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        self::receive($trap, self::frame('app', self::span('b', 2)));
        $cursor = $tool->call(['limit' => 0])['cursor'];
        self::receive($trap, self::frame('app', self::span('c', 3)));
        self::receive($trap, self::frame('app', self::span('a', 4, 1)));

        $result = $tool->call(['since' => $cursor]);

        Assert::same(self::ids($result), [self::traceId('c'), self::traceId('a')]);
        Assert::same($tool->call(['since' => $result['cursor']])['traces'], []);
    }

    #[DataSet(['t.0123abcd:1'], 'of another process')]
    #[DataSet(['garbage'], 'no sequence number')]
    #[DataSet([''], 'empty')]
    public function testForeignCursorListsEverything(string $since): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('app', self::span('a', 1)));

        $result = $trap->get(ListTraces::class)->call(['since' => $since]);

        Assert::same(self::ids($result), [self::traceId('a')]);
    }

    public function testCursorOfAnotherStreamFails(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(
            '`since` is a cursor of the events, of `events_list`, `events_wait` or `events_clear`; pass a cursor of '
            . 'the traces, of `traces_list` or `traces_wait`.',
        );

        (new Trap())->get(ListTraces::class)->call(['since' => 'e.0123abcd:1']);
    }

    public function testLimitPagesThroughTraces(): void
    {
        $trap = new Trap();
        $store = $trap->get(TelemetryStore::class);
        $tool = $trap->get(ListTraces::class);
        foreach (['a', 'b', 'c'] as $i => $char) {
            self::receive($trap, self::frame('app', self::span($char, $i + 1)));
        }

        $first = $tool->call(['limit' => 2]);
        self::receive($trap, self::frame('app', self::span('a', 4, 1)));
        $second = $tool->call(['limit' => 2, 'since' => $first['cursor']]);

        Assert::same(self::ids($first), [self::traceId('a'), self::traceId('b')]);
        Assert::true($first['has_more']);
        Assert::same($first['cursor'], 't.' . $store->id . ':2', 'The change of the last listed trace.');
        Assert::same(self::ids($second), [self::traceId('c'), self::traceId('a')], 'The changed trace comes again.');
        Assert::false($second['has_more']);
        Assert::same($second['cursor'], 't.' . $store->id . ':4');
    }

    public function testNewestGivesTheLatestChangesFirst(): void
    {
        $trap = new Trap();
        $store = $trap->get(TelemetryStore::class);
        foreach (['a', 'b', 'c'] as $i => $char) {
            self::receive($trap, self::frame('app', self::span($char, $i + 1)));
        }

        $result = $trap->get(ListTraces::class)->call(['order' => 'newest', 'limit' => 2]);

        Assert::same(self::ids($result), [self::traceId('c'), self::traceId('b')]);
        Assert::true($result['has_more']);
        Assert::same($result['cursor'], 't.' . $store->id . ':3', 'The latest change: the older ones never come.');
    }

    public function testZeroLimitGivesTheCursorOfNow(): void
    {
        $trap = new Trap();
        $store = $trap->get(TelemetryStore::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));

        $result = $trap->get(ListTraces::class)->call(['limit' => 0, 'order' => 'oldest', 'has_errors' => false]);

        Assert::same($result, ['traces' => [], 'cursor' => 't.' . $store->id . ':1', 'has_more' => false]);
    }

    public function testZeroLimitTakesNoOtherArgument(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(
            '`limit: 0` returns only the cursor of the latest change and takes no other argument; got `has_root`.',
        );

        (new Trap())->get(ListTraces::class)->call(['limit' => 0, 'has_root' => true]);
    }

    #[DataSet([['service' => 'shop'], ['a', 'c']], 'service')]
    #[DataSet([['service' => ['SHOP', 'd*']], ['a', 'b', 'c']], 'services with a wildcard')]
    #[DataSet([['service' => 'none'], []], 'unknown service')]
    #[DataSet([['name' => 'get /api/*'], ['a', 'b']], 'name wildcard')]
    #[DataSet([['name' => 'GET /api/orders'], ['a']], 'whole name')]
    #[DataSet([['min_duration_ms' => 2], ['a', 'c']], 'minimum duration')]
    #[DataSet([['min_duration_ms' => 2.5], ['c']], 'fractional minimum duration')]
    #[DataSet([['min_spans' => 2], ['c']], 'minimum span count')]
    #[DataSet([['trace_id' => 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB'], ['b']], 'trace ID in any case')]
    #[DataSet([['trace_id' => ['cccccccccccccccccccccccccccccccc', 'ffff']], ['c']], 'trace IDs')]
    #[DataSet([['search' => 'SELECT'], ['b']], 'search in attributes')]
    #[DataSet([['search' => 'charge'], ['c']], 'search in child span names')]
    #[DataSet([['search' => 'CHARGE POST'], ['c']], 'search by words of several spans')]
    #[DataSet([['search' => 'db\.statement=select', 'regex' => true], ['b']], 'regex over attributes')]
    #[DataSet([['from' => '1h'], ['a', 'b', 'c']], 'changed in the last hour')]
    #[DataSet([['to' => '2001-01-01T00:00:00Z'], []], 'changed long ago')]
    #[DataSet([['service' => 'shop', 'min_duration_ms' => 3, 'search' => 'charge'], ['c']], 'all together')]
    public function testFilters(array $arguments, array $expected): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('shop', self::span('a', 1, null, 'GET /api/orders', 0, 2_000_000)));
        self::receive($trap, self::frame('db', new Span(
            traceId: self::traceId('b'),
            spanId: \sprintf('%016x', 2),
            parentSpanId: null,
            name: 'GET /api/users',
            kind: SpanKind::Client,
            startTimeUnixNano: self::BASE,
            endTimeUnixNano: self::BASE + 1_000_000,
            attributes: ['db.statement' => 'SELECT * FROM users', 'db.rows' => 3],
        )));
        self::receive($trap, self::frame('shop', self::span('c', 3, null, 'POST /checkout', 0, 1_000_000)));
        self::receive($trap, self::frame('shop', self::span('c', 4, 3, 'charge card', 0, 3_000_000)));

        $result = $trap->get(ListTraces::class)->call($arguments);

        Assert::same(self::ids($result), \array_map(self::traceId(...), $expected));
    }

    #[DataSet(['SQLSTATE[HY000]', ['a']], 'exception message of a span event')]
    #[DataSet(['exception', ['a']], 'span event name')]
    #[DataSet(['card declined', ['b']], 'status message')]
    #[DataSet(['eu-west-1', ['b']], 'resource attribute')]
    #[DataSet(['service.name=shop', ['a']], 'service name of the resource')]
    public function testSearchCoversEventsStatusAndResources(string $search, array $expected): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('shop', new Span(
            traceId: self::traceId('a'),
            spanId: \sprintf('%016x', 1),
            parentSpanId: null,
            name: 'GET /orders',
            kind: SpanKind::Server,
            startTimeUnixNano: self::BASE,
            endTimeUnixNano: self::BASE + 1,
            events: [new SpanEvent(0, 'exception', ['exception.message' => 'SQLSTATE[HY000] gone away'])],
        )));
        self::receive($trap, new OtlpTraces([new ResourceSpans(
            [new ScopeSpans([self::span('b', 2, status: StatusCode::Error, message: 'card declined')])],
            ['service.name' => 'billing', 'cloud.region' => 'eu-west-1'],
        )]));

        $result = $trap->get(ListTraces::class)->call(['search' => $search]);

        Assert::same(self::ids($result), \array_map(self::traceId(...), $expected));
    }

    #[DataSet([['spans' => ['op' => 'http.server', 'description' => 'post /CHECKOUT']], ['b', 'c']], 'the root transaction')]
    #[DataSet([['spans' => ['op' => 'db*', 'attributes' => ['db.system' => 'mysql']]], ['b']], 'an attribute')]
    #[DataSet([['spans' => ['attributes' => ['db.rows' => 3]]], ['b']], 'a number attribute')]
    #[DataSet([['spans' => ['attributes' => ['tags' => 'eu']]], ['b']], 'a list attribute')]
    #[DataSet([['spans' => ['peer_type' => 'http', 'is_error' => true]], ['b', 'c']], 'a failed call')]
    #[DataSet([['spans' => ['peer_type' => ['cache', 'queue']]], []], 'a peer type of a list')]
    #[DataSet([['spans' => ['source' => 'otel']], ['a']], 'the source')]
    #[DataSet([['spans' => ['service_name' => 'gate*']], ['a']], 'the service')]
    #[DataSet([['spans' => ['is_error' => false, 'description' => 'GET /orders']], ['a']], 'not failed')]
    #[DataSet([['spans' => [['op' => 'db.query'], ['op' => 'http.client']]], ['b', 'c']], 'each of a list')]
    #[DataSet([['spans' => [['op' => 'db.query'], ['description' => 'GET /orders']]], []], 'each met by a span of the trace')]
    #[DataSet([['spans' => ['op' => 'db.query'], 'project' => 'billing'], ['c']], 'in the part of the project')]
    public function testSpanConditions(array $arguments, array $expected): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 1, null, 'GET /orders', 0, 2_000_000)));
        self::sentry($trap, 'b', 'shop', ['db.system' => 'mysql', 'db.rows' => 3, 'tags' => ['web', 'eu']]);
        self::sentry($trap, 'c', 'billing');

        $result = $trap->get(ListTraces::class)->call($arguments);

        Assert::same(self::ids($result), \array_map(self::traceId(...), $expected));
    }

    public function testOpConditionTakesNoSpanWithoutAnOp(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->spans[] = new TelemetrySpan('default', self::traceId('a'), 's1', null, null, '', 'work', 'ok', 1.0, 2.0, Source::Sentry, 'api');
        $batch->spans[] = new TelemetrySpan('default', self::traceId('b'), 's2', null, null, 'db', 'SELECT 1', 'ok', 1.0, 2.0, Source::Sentry, 'api');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(ListTraces::class)->call(['spans' => ['op' => '*']]);

        Assert::same(self::ids($result), [self::traceId('b')]);
    }

    #[DataSet([true, ['b', 'c']], 'arrived')]
    #[DataSet([false, ['a']], 'not yet')]
    public function testHasRoot(bool $hasRoot, array $expected): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 2, 1, 'SELECT 1', 0, 2_000_000)));
        self::sentry($trap, 'b', 'shop');
        self::receive($trap, self::frame('gateway', self::span('c', 3, null, 'GET /orders')));

        $result = $trap->get(ListTraces::class)->call(['has_root' => $hasRoot]);

        Assert::same(self::ids($result), \array_map(self::traceId(...), $expected));
    }

    public function testRootSpanWhileNoTransactionHasArrived(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 3, 2, 'SELECT 1', 1_000_000, 2_000_000), self::span('a', 2, 1, 'charge', 0, 3_000_000)));

        $row = $trap->get(ListTraces::class)->call([])['traces'][0];

        Assert::same(
            [$row['transaction_id'], $row['transaction_name'], $row['op'], $row['timestamp']],
            [null, 'charge', 'internal', 1_700_000_000.0],
            'The earliest span whose parent has not arrived.',
        );
    }

    public function testCountsTheErrorsOfEverySource(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => \strtoupper(self::traceId('a'))]]]));
        $trap->add(Trap::log('declined', 'CRITICAL', ['trace_id' => self::traceId('a')]));
        $trap->add(Trap::log('charged', 'INFO', ['trace_id' => self::traceId('a')]));
        self::logs($trap, 'a', 'error', 'warn');

        $row = $trap->get(ListTraces::class)->call([])['traces'][0];

        Assert::same(
            [$row['status'], $row['error_count'], $row['failed_spans'], $row['exceptions'], $row['error_logs']],
            ['error', 3, 0, 1, 2],
        );
    }

    #[DataSet([['has_errors' => true], ['a', 'b', 'd', 'c']], 'every kind of error, the log of Sentry the latest change')]
    #[DataSet([['has_errors' => true, 'trace_id' => ['cccccccccccccccccccccccccccccccc', 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee']], ['c']], 'an error of a log of another project')]
    #[DataSet([['n_plus_one' => true], []], 'no repeated queries')]
    public function testHasErrors(array $arguments, array $expected): void
    {
        $trap = new Trap();
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $char) {
            self::receive($trap, self::frame('app', self::span($char, $i + 1, status: $char === 'a' ? StatusCode::Error : StatusCode::Ok)));
        }
        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('b')]]]));
        self::projectLogs($trap, 'shop', 'c', 'error');
        $trap->add(Trap::log('declined', 'ERROR', ['trace_id' => self::traceId('d')]));
        $trap->add(Trap::log('charged', 'INFO', ['trace_id' => self::traceId('e')]));

        $result = $trap->get(ListTraces::class)->call($arguments);

        Assert::same(self::ids($result), \array_map(self::traceId(...), $expected));
    }

    public function testErrorAfterTheSpansListsTheTraceAgain(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        self::receive($trap, self::frame('app', self::span('b', 2)));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $result = $tool->call(['since' => $cursor, 'has_errors' => true]);

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::same($result['traces'][0]['exceptions'], 1);
    }

    #[DataSet(['ERROR', 'INFO', true], 'out of the error levels')]
    #[DataSet(['INFO', 'EMERGENCY', true], 'into the error levels')]
    #[DataSet(['ERROR', 'CRITICAL', false], 'within the error levels')]
    #[DataSet(['INFO', 'DEBUG', false], 'outside the error levels')]
    public function testReplacedLogRecordChangesTheTraceAcrossTheErrorLevels(string $from, string $to, bool $changed): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $trap->add(Trap::log('first', $from, ['trace_id' => self::traceId('a'), 'replace_key' => 'k']));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->add(Trap::log('second', $to, ['trace_id' => self::traceId('a'), 'replace_key' => 'k']));

        Assert::same(self::ids($tool->call(['since' => $cursor])), $changed ? [self::traceId('a')] : []);
    }

    public function testDeletedErrorEventChangesTheTrace(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $error = $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $trap->add(Trap::log('charged', 'INFO', ['trace_id' => self::traceId('a')]));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->store->delete($error->event->uuid);
        $result = $tool->call(['since' => $cursor]);

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::same($result['traces'][0]['exceptions'], 0);
    }

    public function testClearedErrorEventsChangeTheCountsNotTheTrace(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        self::receive($trap, self::frame('app', self::span('b', 2)));
        $trap->add(Trap::log('declined', 'ERROR', ['trace_id' => self::traceId('b')]));
        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->store->clear();
        $result = $tool->call(['since' => $cursor]);
        $rows = $tool->call([])['traces'];

        Assert::same(self::ids($result), []);
        Assert::same(\array_map(static fn(array $row): array => [$row['exceptions'], $row['error_logs']], $rows), [[0, 0], [0, 0]]);
    }

    public function testEventsClearChangesTheCountsNotTheTrace(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $trap->add(Trap::log('declined', 'ERROR', ['trace_id' => self::traceId('a')]));
        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->get(ClearEvents::class)->call(['type' => ['monolog', 'sentry']]);
        $result = $tool->call(['since' => $cursor]);
        $row = $tool->call(['trace_id' => self::traceId('a')])['traces'][0];

        Assert::same(self::ids($result), []);
        Assert::same([$row['exceptions'], $row['error_logs']], [0, 0]);
    }

    public function testErrorEventsPushedOutByTheLimitChangeTheCountsNotTheTrace(): void
    {
        $trap = new Trap();
        $trap->get(EventsConfig::class)->maxEvents = 2;
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $trap->add(Trap::log('declined', 'ERROR', ['trace_id' => self::traceId('a')]));
        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        // Caught later than both, so that the limit pushes those out
        $trap->add(Trap::log('one', 'INFO'));
        $trap->add(Trap::log('two', 'INFO'));
        $result = $tool->call(['since' => $cursor]);
        $row = $tool->call(['trace_id' => self::traceId('a')])['traces'][0];

        Assert::same(self::ids($result), []);
        Assert::same([$row['exceptions'], $row['error_logs']], [0, 0]);
    }

    public function testDeletedErrorLogRecordChangesTheTrace(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $log = $trap->add(Trap::log('declined', 'ERROR', ['trace_id' => self::traceId('a')]));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->get(DeleteEvent::class)->call(['uuid' => $log->event->uuid]);
        $result = $tool->call(['since' => $cursor]);

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::same($result['traces'][0]['error_logs'], 0);
    }

    public function testTraceSentInCapitalsIsListedAgainOnItsError(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        $store = $trap->get(TelemetryStore::class);
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', \strtoupper(self::traceId('a')), 's0', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'app');
        $store->add($batch);
        $cursor = $tool->call(['limit' => 0])['cursor'];
        $spanSeq = $store->trace(self::traceId('a'))?->spanSeq;

        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $result = $tool->call(['since' => $cursor, 'has_errors' => true]);

        Assert::same(self::ids($result), [self::traceId('a')], 'Stored and listed in lower case.');
        Assert::same($result['traces'][0]['exceptions'], 1);
        Assert::same($store->trace(self::traceId('a'))?->spanSeq, $spanSeq, 'The spans did not change.');
    }

    public function testErrorLogsPushedOutByTheLimitChangeTheCountsNotTheTrace(): void
    {
        $trap = new Trap();
        $config = new TelemetryConfig();
        $config->maxLogs = 2;
        $trap->container->set(new TelemetryStore($config));
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        self::logs($trap, 'a', 'error');
        $cursor = $tool->call(['limit' => 0])['cursor'];

        self::logs($trap, 'b', 'info', 'info');
        $result = $tool->call(['since' => $cursor]);
        $row = $tool->call(['trace_id' => self::traceId('a')])['traces'][0];

        Assert::same(self::ids($result), []);
        Assert::same([$row['error_logs'], $row['status']], [0, 'ok']);
    }

    public function testErrorLogsClearedWithTheirProjectChangeTheCountsNotTheTrace(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        self::projectLogs($trap, 'shop', 'a', 'error');
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->get(TelemetryStore::class)->clear('shop');
        $result = $tool->call(['since' => $cursor]);

        Assert::same(self::ids($result), []);
        Assert::same($tool->call(['trace_id' => self::traceId('a')])['traces'][0]['error_logs'], 0);
    }

    public function testOtherLogLinesChangeNothing(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        $trap->add(Trap::log('charged', 'INFO', ['trace_id' => self::traceId('a')]));
        self::logs($trap, 'a', 'warn');

        Assert::same($tool->call(['since' => $cursor])['traces'], []);
    }

    public function testErrorLogOfSentryChangesTheTrace(): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $cursor = $tool->call(['limit' => 0])['cursor'];

        self::logs($trap, 'a', 'error');

        Assert::same(self::ids($tool->call(['since' => $cursor])), [self::traceId('a')]);
    }

    #[DataSet([['search' => 'tags=["web","eu"]']], 'list as JSON')]
    #[DataSet([['search' => '(?m)^ratio=$', 'regex' => true]], 'no value for what JSON cannot encode')]
    public function testSearchCoversStructuredAttributes(array $arguments): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('app', new Span(
            traceId: self::traceId('a'),
            spanId: \sprintf('%016x', 1),
            parentSpanId: null,
            name: 'GET /',
            kind: SpanKind::Server,
            startTimeUnixNano: self::BASE,
            endTimeUnixNano: self::BASE + 1,
            attributes: ['tags' => ['web', 'eu'], 'ratio' => [\NAN]],
        )));

        $result = $trap->get(ListTraces::class)->call($arguments);

        Assert::same(self::ids($result), [self::traceId('a')]);
    }

    public function testListedChangeTimeTakesItsTraceBack(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('app', self::span('a', 1)));
        $tool = $trap->get(ListTraces::class);
        $updated = $tool->call([])['traces'][0]['updated_timestamp'];

        $result = $tool->call(['from' => $updated, 'to' => $updated]);

        Assert::same(self::ids($result), [self::traceId('a')]);
    }

    #[DataSet([[]], 'some traces')]
    #[DataSet([['has_errors' => true]], 'no traces')]
    #[DataSet([['limit' => 1]], 'more to come')]
    public function testResultConformsToOutputSchema(array $arguments): void
    {
        $trap = new Trap();
        $tool = $trap->get(ListTraces::class);
        self::receive($trap, self::frame(null, self::span('a', 1, 9)));
        self::sentry($trap, 'b', 'shop');

        $result = $tool->call($arguments);

        Assert::same(JsonSchema::errors($result, $tool->outputSchema()), []);
    }

    public function testListsSentryTracesWithOpenTelemetryOnes(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 1, null, 'GET /orders', 0, 2_000_000)));
        self::sentry($trap, 'b', 'shop');

        $result = $trap->get(ListTraces::class)->call([]);

        Assert::same(self::ids($result), [self::traceId('a'), self::traceId('b')]);
        Assert::same(\array_diff_key($result['traces'][1], ['updated_timestamp' => true]), [
            'trace_id' => self::traceId('b'),
            'transaction_id' => 'b1',
            'transaction_name' => 'POST /checkout',
            'op' => 'http.server',
            'status' => 'error',
            'root_status' => '',
            'timestamp' => 1_700_000_000.0,
            'duration_ms' => 250.0,
            'services' => ['checkout-api'],
            'sources' => ['sentry'],
            'projects' => ['shop'],
            'span_count' => 3,
            'error_count' => 1,
            'failed_spans' => 1,
            'exceptions' => 0,
            'error_logs' => 0,
            'n_plus_one_count' => 0,
        ]);
    }

    #[DataSet([['source' => 'sentry'], ['b', 'c']], 'Sentry')]
    #[DataSet([['source' => 'otel'], ['a']], 'OpenTelemetry')]
    #[DataSet([['project' => 'shop'], ['b']], 'project')]
    #[DataSet([['project' => ['default', 'billing']], ['a', 'c']], 'projects')]
    #[DataSet([['project' => 'none'], []], 'unknown project')]
    #[DataSet([['service' => 'checkout-*'], ['b', 'c']], 'service of Sentry')]
    #[DataSet([['search' => 'db.query: SELECT'], ['b', 'c']], 'op and description of a Sentry span')]
    #[DataSet([['has_errors' => true, 'project' => 'shop'], ['b']], 'Sentry failure')]
    public function testFiltersSentryAndOpenTelemetryTraces(array $arguments, array $expected): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 1, null, 'GET /orders', 0, 2_000_000)));
        self::sentry($trap, 'b', 'shop');
        self::sentry($trap, 'c', 'billing');

        $result = $trap->get(ListTraces::class)->call($arguments);

        Assert::same(self::ids($result), \array_map(self::traceId(...), $expected));
    }

    public function testAnyServiceTakesTraceWithoutService(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame(null, self::span('a', 1)));

        $result = $trap->get(ListTraces::class)->call(['service' => '*']);

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::same($result['traces'][0]['services'], []);
    }

    public function testServicesInTheOrderTheyStarted(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('late', self::span('a', 2, 1, 'charge', 5_000_000, 6_000_000)));
        self::receive($trap, self::frame('early', self::span('a', 1, null, 'GET /', 0, 7_000_000)));

        $row = $trap->get(ListTraces::class)->call([])['traces'][0];

        Assert::same($row['services'], ['early', 'late']);
    }

    public function testRootTransactionWinsOverASpanAndTheUnknownDurationIsNull(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->spans[] = new TelemetrySpan('default', self::traceId('a'), 's1', 's0', null, 'db', 'SELECT 1', 'ok', null, null, Source::Sentry, 'db-api');
        $batch->transactions[] = new Transaction('t1', 'default', self::traceId('a'), 's0', null, 'GET /', 'http.server', 'cancelled', null, null, Source::Sentry, '');
        $trap->get(TelemetryStore::class)->add($batch);

        $row = $trap->get(ListTraces::class)->call([])['traces'][0];

        Assert::same(
            [$row['transaction_id'], $row['transaction_name'], $row['op'], $row['status'], $row['timestamp'], $row['duration_ms']],
            ['t1', 'GET /', 'http.server', 'cancelled', null, null],
        );
    }

    public function testCountsRepeatedQueriesOfTheListedProjects(): void
    {
        $trap = new Trap();
        $batch = new Batch('shop');
        $batch->transactions[] = new Transaction('t1', 'shop', self::traceId('a'), 's0', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, '');
        for ($i = 1; $i <= 5; ++$i) {
            $batch->spans[] = new TelemetrySpan('shop', self::traceId('a'), "s$i", 's0', 't1', 'db', "SELECT * FROM t WHERE id = $i", 'ok', 1.0, 1.1, Source::Sentry, 'api', new Peer('db'));
        }
        $trap->get(TelemetryStore::class)->add($batch);
        $other = new Batch('billing');
        $other->transactions[] = new Transaction('t2', 'billing', self::traceId('a'), 'b0', 's0', 'POST /pay', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, '');
        $trap->get(TelemetryStore::class)->add($other);
        $list = $trap->get(ListTraces::class);

        Assert::same($list->call([])['traces'][0]['n_plus_one_count'], 1);
        Assert::same(self::ids($list->call(['n_plus_one' => true])), [self::traceId('a')]);
        Assert::same($list->call(['project' => 'billing'])['traces'][0]['n_plus_one_count'], 0);
    }

    public function testProjectScopesTheRow(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 1, null, 'GET /orders', 0, 2_000_000)));
        $trap->get(TelemetryMapper::class)->map((new OtlpTraces([new ResourceSpans(
            [new ScopeSpans([self::span('a', 2, 1, 'charge', 0, 5_000_000)])],
            ['service.name' => 'billing'],
        )]))->withProject('billing'));

        $all = $trap->get(ListTraces::class)->call([])['traces'][0];
        $billing = $trap->get(ListTraces::class)->call(['project' => 'billing'])['traces'][0];

        Assert::same(
            [$all['span_count'], $all['projects'], $all['services']],
            [2, ['default', 'billing'], ['billing', 'gateway']],
            'Services of one start by their name.',
        );
        Assert::same(
            [$billing['transaction_name'], $billing['span_count'], $billing['projects'], $billing['duration_ms']],
            ['charge', 1, ['billing'], 5.0],
        );
    }

    #[DataSet([['since' => 1], '`since` must be a string.'], 'cursor not a string')]
    #[DataSet([['limit' => 101], '`limit` must be an integer from 0 to 100.'], 'limit above maximum')]
    #[DataSet([['has_errors' => 'yes'], '`has_errors` must be a boolean.'], 'flag not a boolean')]
    #[DataSet([['has_root' => 1], '`has_root` must be a boolean.'], 'has_root not a boolean')]
    #[DataSet([['order' => 'random'], '`order` must be one of: oldest, newest.'], 'unknown order')]
    #[DataSet([['name' => 1], '`name` must be a non-empty string.'], 'name not a string')]
    #[DataSet([['name' => ''], '`name` must be a non-empty string.'], 'empty name')]
    #[DataSet([['min_spans' => 0], '`min_spans` must be an integer from 1 to 9223372036854775807.'], 'no spans')]
    #[DataSet([['service' => [1]], '`service` must be a string or a non-empty list of strings.'], 'service not a string')]
    #[DataSet([['service' => []], '`service` must be a string or a non-empty list of strings.'], 'no services')]
    #[DataSet([['service' => ''], '`service` has an empty string, which takes nothing: leave the argument out to take any.'], 'empty service')]
    #[DataSet([['trace_id' => ['']], '`trace_id` has an empty string, which takes nothing: leave the argument out to take any.'], 'empty trace ID')]
    #[DataSet([['project' => ''], '`project` has an empty string, which takes nothing: leave the argument out to take any.'], 'empty project')]
    #[DataSet([['regex' => true], '`regex` needs `search`, the pattern to match.'], 'regex without search')]
    #[DataSet([['min_duration_ms' => -1], '`min_duration_ms` must be a number of at least 0.'], 'negative duration')]
    #[DataSet([['min_duration_ms' => '5'], '`min_duration_ms` must be a number of at least 0.'], 'duration string')]
    #[DataSet([['from' => '5m', 'to' => '1h'], '`from` is later than `to`.'], 'time range')]
    #[DataSet([['source' => 'zipkin'], '`source` must be one of: sentry, otel.'], 'unknown source')]
    #[DataSet([['project' => 1], '`project` must be a string or a non-empty list of strings.'], 'project not a string')]
    #[DataSet([['search' => '[', 'regex' => true], '`search` is not a valid regular expression: Compilation failed: missing terminating ] for character class at offset 1.'], 'regex')]
    public function testRejectsInvalidArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        (new Trap())->get(ListTraces::class)->call($arguments);
    }

    #[DataSet([[], '`spans` must be a condition, an object of span fields such as `{"op": "db*"}`, or a non-empty list of them.'], 'no condition')]
    #[DataSet(['db', '`spans` must be a condition, an object of span fields such as `{"op": "db*"}`, or a non-empty list of them.'], 'a string')]
    #[DataSet([[[]], '`spans` must be a condition, an object of span fields such as `{"op": "db*"}`, or a non-empty list of them.'], 'a condition without fields')]
    #[DataSet([['kind' => 'client'], 'Unknown field `kind` in `spans`; a condition takes: `op`, `description`, `service_name`, `source`, `peer_type`, `is_error`, `attributes`.'], 'unknown field')]
    #[DataSet([['op' => ''], '`spans.op` has an empty string, which takes nothing: match any value with `*`.'], 'empty string')]
    #[DataSet([['op' => []], '`spans.op` must be a string, a number or a non-empty list of them.'], 'empty list')]
    #[DataSet([['op' => true], '`spans.op` must be a string, a number or a non-empty list of them.'], 'a boolean')]
    #[DataSet([['source' => 'zipkin'], '`spans.source` must be one of sentry, otel, or a non-empty list of them.'], 'unknown source')]
    #[DataSet([['peer_type' => ['db', 'grpc']], '`spans.peer_type` must be one of db, http, cache, queue, unknown, or a non-empty list of them.'], 'unknown peer type')]
    #[DataSet([['is_error' => 'yes'], '`spans.is_error` must be a boolean.'], 'is_error not a boolean')]
    #[DataSet([['attributes' => []], '`spans.attributes` must be an object of at least one attribute name and value, such as `{"db.system": "mysql"}`.'], 'no attributes')]
    #[DataSet([['attributes' => ['db.system' => '']], '`spans.attributes.db.system` has an empty string, which takes nothing: match any value with `*`.'], 'empty attribute value')]
    public function testRejectsInvalidSpanConditions(mixed $spans, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        (new Trap())->get(ListTraces::class)->call(['spans' => $spans]);
    }

    public function testIsReadOnlyToolOfTheTracingModule(): void
    {
        $tool = (new Trap())->get(Tools::class)->get('traces_list');

        Assert::instanceOf($tool, ListTraces::class);
        Assert::same($tool->title(), 'List traces');
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
        Assert::string($tool->description())->contains('trace_get')->contains('traces_wait');
        Assert::same($tool->inputSchema()['type'], 'object');
        Assert::same(
            \array_keys($tool->inputSchema()['properties']),
            ['since', ...TraceFilterArguments::ARGUMENTS, 'order', 'limit'],
        );
    }

    public function testOldRouteTakesItsArgumentsOfBeforeAndGivesTheOldRows(): void
    {
        $trap = new Trap();
        self::receive($trap, self::frame('gateway', self::span('a', 1, null, 'GET /orders', 0, 2_000_000)));
        self::sentry($trap, 'b', 'shop');
        self::receive($trap, self::frame('app', self::span('c', 3)));
        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('c')]]]));
        $server = new McpServer($trap->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'list_traces', 'arguments' => ['errors_only' => true]]);

        Assert::false($result['isError']);
        Assert::same($result['_meta'], [McpServer::DEPRECATED => 'renamed to traces_list']);
        $rows = $result['structuredContent']['traces'];
        Assert::same(\array_column($rows, 'id'), [self::traceId('b')], 'A Sentry error is no failed span.');
        Assert::same(\array_diff_key($rows[0], ['updated' => true]), [
            'id' => self::traceId('b'),
            'name' => 'POST /checkout',
            'service' => 'checkout-api',
            'services' => ['checkout-api'],
            'sources' => ['sentry'],
            'projects' => ['shop'],
            'spans' => 3,
            'duration_ms' => 250.0,
            'error' => true,
            'findings' => 0,
        ]);
        Assert::string($rows[0]['updated'])->matchesRegex('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}\+00:00$/');
    }

    public function testOldRouteTakesItsFlagAtTheDefaultWithZeroLimit(): void
    {
        $trap = new Trap();
        $server = new McpServer($trap->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'list_traces', 'arguments' => ['limit' => 0, 'errors_only' => false]]);

        Assert::false($result['isError']);
        Assert::same($result['structuredContent']['traces'], []);
    }

    #[DataSet([['has_errors' => true], 'Unknown argument `has_errors`'], 'the new name of `errors_only`')]
    #[DataSet([['trace_id' => 'a'], 'Unknown argument `trace_id`'], 'an argument added since')]
    #[DataSet([['order' => 'newest'], 'Unknown argument `order`'], 'order')]
    public function testOldRouteRefusesTheNewArguments(array $arguments, string $message): void
    {
        $server = new McpServer((new Trap())->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'list_traces', 'arguments' => $arguments]);

        Assert::true($result['isError']);
        Assert::string($result['content'][0]['text'])->startsWith($message);
    }

    /**
     * @return list<string>
     */
    private static function ids(array $result): array
    {
        return \array_column($result['traces'], 'trace_id');
    }

    private static function receive(Trap $trap, OtlpTraces $frame): void
    {
        $trap->get(TelemetryMapper::class)->map($frame);
    }

    /**
     * Sentry logs of the trace, one per level.
     */
    private static function logs(Trap $trap, string $trace, string $level, string ...$levels): void
    {
        self::projectLogs($trap, 'default', $trace, $level, ...$levels);
    }

    /**
     * @param non-empty-string $project
     */
    private static function projectLogs(Trap $trap, string $project, string $trace, string ...$levels): void
    {
        $batch = new Batch($project);
        foreach ($levels as $i => $level) {
            $batch->logs[] = new Log("log-$trace-$i", $project, $level, 'a line', 1_700_000_000.0, Source::Sentry, self::traceId($trace));
        }
        $trap->get(TelemetryStore::class)->add($batch);
    }

    /**
     * A Sentry transaction of 250 ms with a query and a failed HTTP call.
     *
     * @param array<array-key, mixed> $data Of the query span.
     */
    private static function sentry(Trap $trap, string $trace, string $project, array $data = []): void
    {
        $start = (float) (self::BASE / 1_000_000_000);
        $trap->get(EnvelopeMapper::class)->map(new SentryEnvelope([], [new EnvelopeItem(['type' => 'transaction'], [
            'event_id' => "{$trace}1",
            'transaction' => 'POST /checkout',
            'server_name' => 'checkout-api',
            'contexts' => ['trace' => ['trace_id' => self::traceId($trace), 'span_id' => 's0', 'op' => 'http.server']],
            'start_timestamp' => $start,
            'timestamp' => $start + 0.25,
            'spans' => [
                ['span_id' => 's1', 'parent_span_id' => 's0', 'op' => 'db.query', 'description' => 'SELECT 1', 'start_timestamp' => $start, 'timestamp' => $start + 0.1, 'data' => $data],
                ['span_id' => 's2', 'parent_span_id' => 's0', 'op' => 'http.client', 'status' => 'internal_error', 'start_timestamp' => $start + 0.1, 'timestamp' => $start + 0.2],
            ],
        ])], project: $project));
    }

    private static function frame(?string $service, Span ...$spans): OtlpTraces
    {
        return new OtlpTraces([new ResourceSpans(
            [new ScopeSpans(\array_values($spans))],
            $service === null ? [] : ['service.name' => $service],
        )]);
    }

    private static function span(
        string $trace,
        int $id,
        ?int $parent = null,
        ?string $name = null,
        int $start = 0,
        int $end = 1,
        StatusCode $status = StatusCode::Unset,
        string $message = '',
    ): Span {
        return new Span(
            traceId: self::traceId($trace),
            spanId: \sprintf('%016x', $id),
            parentSpanId: $parent === null ? null : \sprintf('%016x', $parent),
            name: $name ?? "span-$id",
            kind: SpanKind::Internal,
            startTimeUnixNano: self::BASE + $start,
            endTimeUnixNano: self::BASE + $end,
            status: new SpanStatus($status, $message),
        );
    }

    private static function traceId(string $char): string
    {
        return \str_repeat($char, 32);
    }
}
