<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Trace;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Api\Exception\InvalidArgument;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Api\Exception\WaitTimeout;
use Buggregator\Trap\Client\Api\Internal\Check;
use Buggregator\Trap\Client\Api\Internal\QueryState;
use Buggregator\Trap\Client\Api\Internal\Reader;
use Buggregator\Trap\Client\Api\Internal\Stream;
use Buggregator\Trap\Client\Api\Internal\Transport\Request;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Client\Api\Mark;
use Buggregator\Trap\Client\Api\Trace\SpanCondition;
use Buggregator\Trap\Client\Api\Trace\Trace;
use Buggregator\Trap\Client\Api\Trace\TraceQuery;
use Buggregator\Trap\Client\Api\Trace\TraceTree;
use Buggregator\Trap\Client\Api\WaitResult;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(TraceQuery::class)]
#[Covers(Trace::class)]
#[Covers(TraceTree::class)]
#[Covers(Reader::class)]
#[Covers(Stream::class)]
#[Covers(QueryState::class)]
#[Covers(Check::class)]
final class TraceQueryTest
{
    private FakeTransport $transport;

    /**
     * @return iterable<string, array{\Closure(TraceQuery): mixed}>
     */
    public static function provideRefusedFilters(): iterable
    {
        yield 'empty since' => [static fn(TraceQuery $q): TraceQuery => $q->since('')];
        yield 'no trace ID' => [static fn(TraceQuery $q): TraceQuery => $q->traceId()];
        yield 'empty trace ID' => [static fn(TraceQuery $q): TraceQuery => $q->traceId('a', '')];
        yield 'no project' => [static fn(TraceQuery $q): TraceQuery => $q->project()];
        yield 'unknown source' => [static fn(TraceQuery $q): TraceQuery => $q->source('jaeger')];
        yield 'empty service' => [static fn(TraceQuery $q): TraceQuery => $q->service('')];
        yield 'empty name' => [static fn(TraceQuery $q): TraceQuery => $q->name('')];
        yield 'negative duration' => [static fn(TraceQuery $q): TraceQuery => $q->minDurationMs(-1.0)];
        yield 'infinite duration' => [static fn(TraceQuery $q): TraceQuery => $q->minDurationMs(\INF)];
        yield 'no span condition' => [static fn(TraceQuery $q): TraceQuery => $q->spans()];
        yield 'empty span condition' => [static fn(TraceQuery $q): TraceQuery => $q->spans([])];
        yield 'unknown span key' => [static fn(TraceQuery $q): TraceQuery => $q->spans(['name' => 'x'])];
        yield 'min spans 0' => [static fn(TraceQuery $q): TraceQuery => $q->minSpans(0)];
        yield 'search of spaces' => [static fn(TraceQuery $q): TraceQuery => $q->search('  ')];
        yield 'upper-case unit' => [static fn(TraceQuery $q): TraceQuery => $q->from('5M')];
        yield 'limit 0' => [static fn(TraceQuery $q): TraceQuery => $q->limit(0)];
        yield 'limit 101' => [static fn(TraceQuery $q): TraceQuery => $q->limit(101)];
    }

    /**
     * @return iterable<string, array{\Closure(TraceQuery): mixed}>
     */
    public static function provideRefusedTerminals(): iterable
    {
        yield 'all newest' => [static fn(TraceQuery $q): array => $q->newest()->all()];
        yield 'first limit' => [static fn(TraceQuery $q): ?Trace => $q->limit(3)->first()];
        yield 'wait newest' => [static fn(TraceQuery $q): WaitResult => $q->newest()->wait()];
        yield 'wait limit' => [static fn(TraceQuery $q): WaitResult => $q->limit(3)->wait()];
        yield 'waitFor newest' => [static fn(TraceQuery $q): array => $q->newest()->waitFor()];
        yield 'waitFor limit' => [static fn(TraceQuery $q): array => $q->limit(3)->waitFor()];
    }

    /**
     * @return iterable<string, array{\Closure(TraceQuery): mixed}>
     */
    public static function provideRepeatedConditions(): iterable
    {
        yield 'trace ID' => [static fn(TraceQuery $q): TraceQuery => $q->traceId('a')->traceId('b')];
        yield 'project' => [static fn(TraceQuery $q): TraceQuery => $q->project('a')->project('b')];
        yield 'source' => [static fn(TraceQuery $q): TraceQuery => $q->source('otel')->source('sentry')];
        yield 'has errors' => [static fn(TraceQuery $q): TraceQuery => $q->hasErrors()->hasErrors()];
        yield 'has root' => [static fn(TraceQuery $q): TraceQuery => $q->hasRoot()->hasRoot(false)];
        yield 'name' => [static fn(TraceQuery $q): TraceQuery => $q->name('a')->name('b')];
        yield 'min spans' => [static fn(TraceQuery $q): TraceQuery => $q->minSpans(2)->minSpans(3)];
        yield 'match after search' => [static fn(TraceQuery $q): TraceQuery => $q->search('a')->match('b')];
        yield 'from' => [static fn(TraceQuery $q): TraceQuery => $q->from('5m')->from('1h')];
    }

    /**
     * A row of the trace lists.
     *
     * @return array<string, mixed>
     */
    public static function trace(string $id, int $spans = 3): array
    {
        return [
            'trace_id' => $id,
            'transaction_id' => "tx-{$id}",
            'transaction_name' => "GET /{$id}",
            'op' => 'http.server',
            'status' => 'ok',
            'root_status' => 'ok',
            'timestamp' => 1765102242,
            'updated_timestamp' => 1765102243.5,
            'duration_ms' => 412.5,
            'services' => ['shop'],
            'sources' => ['otel'],
            'projects' => ['default'],
            'span_count' => $spans,
            'error_count' => 0,
            'failed_spans' => 0,
            'exceptions' => 0,
            'error_logs' => 0,
            'n_plus_one_count' => 0,
        ];
    }

    /**
     * The answer of `GET /api/traces/{id}/spans` of a trace whose root is the first op, a span of the root's ID,
     * and whose other ops are its children.
     *
     * @param non-empty-list<string> $ops
     */
    public static function tree(string $id, array $ops): Response
    {
        $spans = [];
        foreach ($ops as $i => $op) {
            $spans[] = [
                'span_id' => "s{$i}",
                'parent_span_id' => $i === 0 ? null : 's0',
                'op' => $op,
                'description' => $i === 0 ? "GET /{$id}" : "work {$i}",
                'status' => 'ok',
                'start_offset_ms' => (float) $i,
                'duration_ms' => 1.0,
                'is_error' => false,
                'source' => 'otel',
                'service_name' => 'shop',
                'peer_type' => null,
                'peer_address' => null,
                'attributes' => null,
            ];
        }

        return FakeTransport::json([
            'trace_id' => $id,
            'duration_ms' => 12.5,
            'transaction' => null,
            'summary' => [
                'status' => 'ok',
                'span_count' => \count($ops) + 1,
                'error_count' => 0,
                'failed_spans' => 0,
                'exceptions' => 0,
                'error_logs' => 0,
            ],
            'spans' => $spans,
            'n_plus_one' => [],
            'related_errors' => [],
            'related_log_count' => 0,
        ]);
    }

    public function pageSendsTheWholeQuery(): void
    {
        $api = $this->client(FakeTransport::page([self::trace('t1')], 't.1:2', hasMore: true));

        $page = $api->traces()
            ->since(new Mark('e.1:0', 't.1:1', 'l.1:0'))
            ->traceId('t1', 't2')
            ->project('shop', 'billing')
            ->source('OTEL')
            ->hasErrors()
            ->nPlusOne()
            ->service('shop*')
            ->name('POST /checkout')
            ->minDurationMs(100)
            ->spans(new SpanCondition(op: 'http.server'), ['op' => 'db*', 'attributes' => ['db.system' => 'mysql']])
            ->minSpans(3)
            ->hasRoot()
            ->search('declined')
            ->to(1765102242.5)
            ->newest()
            ->limit(10)
            ->page();

        Assert::same($this->transport->calls(), [[
            'method' => 'GET',
            'path' => '/api/traces/find',
            'query' => [
                'trace_id' => ['t1', 't2'],
                'project' => ['shop', 'billing'],
                'source' => 'otel',
                'has_errors' => 'true',
                'n_plus_one' => 'true',
                'service' => 'shop*',
                'name' => 'POST /checkout',
                'min_duration_ms' => '100',
                'spans' => '[{"op":"http.server"},{"op":"db*","attributes":{"db.system":"mysql"}}]',
                'min_spans' => '3',
                'has_root' => 'true',
                'search' => 'declined',
                'to' => '1765102242.5',
                'since' => 't.1:1',
                'order' => 'newest',
                'limit' => '10',
            ],
            'body' => null,
        ]]);
        Assert::same($page->cursor, 't.1:2');
        Assert::true($page->hasMore);
        $trace = $page->items[0];
        Assert::same([$trace->traceId, $trace->transactionName, $trace->spanCount, $trace->services], ['t1', 'GET /t1', 3, ['shop']]);
        Assert::same([$trace->timestamp, $trace->updatedTimestamp, $trace->durationMs], [1765102242.0, 1765102243.5, 412.5]);
    }

    public function oldestOrderAndNoFilterSendNoParameter(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:0'));

        $api->traces()->page();

        Assert::same($this->transport->calls()[0]['query'], []);
    }

    public function matchSendsTheRegexFlag(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:0'));

        $api->traces()->match('decl(ined)?')->page();

        Assert::same($this->transport->calls()[0]['query'], ['search' => 'decl(ined)?', 'regex' => 'true']);
    }

    public function hasRootFalseIsSentAsFalse(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:0'));

        $api->traces()->hasRoot(false)->page();

        Assert::same($this->transport->calls()[0]['query'], ['has_root' => 'false']);
    }

    public function spansAddsConditionsToThoseHeldAsOneJsonParameter(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:0'));

        $api->traces()->spans(['op' => 'a/b', 'description' => 'é'])->spans(new SpanCondition(isError: true))->page();

        $query = $this->transport->calls()[0]['query'];
        Assert::same($query['spans'], '[{"op":"a/b","description":"é"},{"is_error":true}]');
        Assert::same(\json_decode((string) $query['spans'], true), [['op' => 'a/b', 'description' => 'é'], ['is_error' => true]]);
    }

    public function singleTraceIdAndProjectAreOneParameter(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:0'));

        $api->traces()->traceId('t1')->project('shop', 'shop')->page();

        Assert::same($this->transport->calls()[0]['query'], ['trace_id' => 't1', 'project' => 'shop']);
    }

    #[DataProvider('provideRepeatedConditions')]
    public function conditionGivenAgainIsRefused(\Closure $build): never
    {
        $query = Api::create(transport: new FakeTransport())->traces();

        Expect::exception(\LogicException::class)->withMessageContaining('already');

        $build($query);
    }

    #[DataProvider('provideRefusedFilters')]
    public function builderRefusesWhatTheServerWould(\Closure $build): never
    {
        $query = Api::create(transport: new FakeTransport())->traces();

        Expect::exception(\InvalidArgumentException::class);

        $build($query);
    }

    #[DataProvider('provideRefusedTerminals')]
    public function terminalRefusesStateItCantSend(\Closure $run): never
    {
        $query = Api::create(transport: new FakeTransport())->traces();

        Expect::exception(\LogicException::class)->withMessageContaining('traces()->');

        $run($query);
    }

    public function refusedFilterOfTheServerIsInvalidArgument(): void
    {
        $api = $this->client(FakeTransport::error(400, 'Unknown key `name` of a span condition.', 'invalid_argument'));

        try {
            $api->traces()->spans(['op' => 'db*'])->page();
            Assert::fail('No exception.');
        } catch (InvalidArgument $e) {
            Assert::same([$e->method, $e->path, $e->status], ['GET', '/api/traces/find', 400]);
            Assert::same($e->parameters, ['spans' => '[{"op":"db*"}]']);
            Assert::string($e->getMessage())->contains('Unknown key `name`');
        }
    }

    public function allPagesUntilNothingIsLeftAndKeepsLatestVersions(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a'), self::trace('b')], 't.1:2', hasMore: true),
            FakeTransport::page([self::trace('a', spans: 7)], 't.1:3'),
        );

        $traces = $api->traces()->limit(2)->all();

        Assert::same(\array_map(static fn(Trace $t): string => $t->traceId, $traces), ['a', 'b']);
        Assert::same($traces[0]->spanCount, 7);
        Assert::same(\array_column(\array_column($this->transport->calls(), 'query'), 'since'), ['t.1:2']);
        Assert::same(\array_column(\array_column($this->transport->calls(), 'query'), 'limit'), ['2', '2']);
    }

    public function firstAsksForOneTraceAndGoesOnThroughCutPages(): void
    {
        $api = $this->client(
            FakeTransport::page([], 't.1:2', hasMore: true),
            FakeTransport::page([self::trace('a')], 't.1:3', hasMore: true),
        );

        $first = $api->traces()->hasErrors()->first();

        Assert::same($first?->traceId, 'a');
        Assert::same(\array_column($this->transport->calls(), 'query'), [
            ['has_errors' => 'true', 'limit' => '1'],
            ['has_errors' => 'true', 'limit' => '1', 'since' => 't.1:2'],
        ]);
    }

    public function firstIsNullWhenNothingMatches(): void
    {
        Assert::null($this->client(FakeTransport::page([], 't.1:2'))->traces()->first());
    }

    public function firstInNewestOrderGivesUpAtTheTimeout(): never
    {
        $this->transport = new FakeTransport(FakeTransport::settings());
        for ($i = 0; $i < 200; ++$i) {
            $this->transport->push(static function (Request $request): Response {
                \usleep(5_000);
                return FakeTransport::page([], 't.1:9', hasMore: true);
            });
        }
        $api = Api::create(timeout: 0.05, transport: $this->transport);

        Expect::exception(ScanIncomplete::class)->withMessageContaining('`GET /api/traces/find` in newest order');

        $api->traces()->newest()->first();
    }

    public function markTakesTheCursorOfNowWithoutTheFilter(): void
    {
        $api = $this->client(FakeTransport::json(['cursor' => 'c.5']));

        $cursor = $api->traces()->hasErrors()->mark();

        Assert::same($cursor, 'c.5');
        Assert::same($this->transport->calls(), [['method' => 'GET', 'path' => '/api/events/cursor', 'query' => [], 'body' => null]]);
    }

    public function waitWithoutSinceTakesTheMarkFirst(): void
    {
        $api = $this->client(FakeTransport::json(['cursor' => 'c.5']), FakeTransport::page([self::trace('a')], 't.1:6'));

        $result = $api->traces()->hasRoot()->wait(count: 2, timeout: 3);

        Assert::same($result->items[0]->traceId, 'a');
        Assert::same($result->cursor, 't.1:6');
        Assert::false($result->timedOut);
        Assert::same($this->transport->calls()[1], [
            'method' => 'GET',
            'path' => '/api/traces/find/wait',
            'query' => ['has_root' => 'true', 'since' => 'c.5', 'count' => '2', 'timeout' => '3000ms'],
            'body' => null,
        ]);
    }

    #[DataSet([1.5, '1500ms'], 'fraction')]
    #[DataSet([0.0004, '1ms'], 'below a millisecond')]
    #[DataSet([50.0, '50000ms'], 'the most')]
    public function waitSendsTheTimeoutInMilliseconds(float $timeout, string $sent): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:1'));

        $api->traces()->since('t.1:0')->wait(timeout: $timeout);

        Assert::same($this->transport->calls()[0]['query']['timeout'], $sent);
    }

    public function waitOfTheClientTimeoutByDefault(): void
    {
        $this->transport = new FakeTransport(FakeTransport::settings(), FakeTransport::page([], 't.1:1'));

        Api::create(timeout: 2.5, transport: $this->transport)->traces()->since('t.1:0')->wait();

        Assert::same($this->transport->calls()[0]['query']['timeout'], '2500ms');
    }

    public function waitThatRanOutGivesWhatCame(): void
    {
        $api = $this->client(FakeTransport::timedOut([self::trace('a')], 't.1:3', hasMore: true));

        $result = $api->traces()->since('t.1:0')->wait(count: 2, timeout: 1);

        Assert::true($result->timedOut);
        Assert::same(\array_map(static fn(Trace $t): string => $t->traceId, $result->items), ['a']);
        Assert::same([$result->cursor, $result->hasMore], ['t.1:3', true]);
    }

    public function waitOfNoTimeReadsTheList(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:3'),
            FakeTransport::page([self::trace('a'), self::trace('b')], 't.1:4'),
        );

        $short = $api->traces()->since('t.1:0')->hasRoot()->wait(count: 2, timeout: 0);
        $full = $api->traces()->since('t.1:0')->wait(count: 2, timeout: 0);

        Assert::true($short->timedOut);
        Assert::false($full->timedOut);
        Assert::same($short->cursor, 't.1:3');
        Assert::same($this->transport->calls()[0], [
            'method' => 'GET',
            'path' => '/api/traces/find',
            'query' => ['limit' => '2', 'has_root' => 'true', 'since' => 't.1:0'],
            'body' => null,
        ]);
    }

    public function waitCountIsCappedAtFifty(): never
    {
        $query = Api::create(transport: new FakeTransport())->traces()->since('t.1:0');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`count` takes 1 to 50');

        $query->wait(count: 51);
    }

    #[DataSet([-1.0])]
    #[DataSet([50.5])]
    public function waitTimeoutIsZeroToFiftySeconds(float $timeout): never
    {
        $query = Api::create(transport: new FakeTransport())->traces()->since('t.1:0');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('0 to 50 seconds');

        $query->wait(timeout: $timeout);
    }

    public function minSpansTakesOneOrMore(): never
    {
        $query = Api::create(transport: new FakeTransport())->traces();

        Expect::exception(\InvalidArgumentException::class)->withMessage('`minSpans` takes 1 or more, got 0.');

        $query->minSpans(0);
    }

    public function minSpansTakesUpToTheLargestNumberOfTheRoutes(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:0'));

        $api->traces()->minSpans(Check::MAX_NUMBER)->page();

        Assert::same($this->transport->calls()[0]['query'], ['min_spans' => '999999999999999999']);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('`minSpans` takes 1 or more, got 1000000000000000000.');

        $api->traces()->minSpans(Check::MAX_NUMBER + 1);
    }

    public function waitForReadsTheTreeOfEachTraceForUntil(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:2'),
            self::tree('a', ['http.server']),
            FakeTransport::page([self::trace('a', spans: 3)], 't.1:3'),
            self::tree('a', ['http.server', 'db.sql.query']),
        );

        $trees = $api->traces()->since('t.1:0')->traceId('a')->waitFor(
            until: static fn(TraceTree $t): bool => $t->find(op: 'db.*') !== null,
        );

        Assert::count($trees, 1);
        Assert::same($trees[0]->spans[1]->op, 'db.sql.query');
        [$wait, $get, $again] = $this->transport->calls();
        Assert::same($wait['path'], '/api/traces/find/wait');
        Assert::same(
            [$wait['query']['since'], $wait['query']['trace_id'], $wait['query']['count']],
            ['t.1:0', 'a', '1'],
        );
        Assert::same($get, ['method' => 'GET', 'path' => '/api/traces/a/spans', 'query' => ['max_spans' => '2000'], 'body' => null]);
        Assert::same([$again['path'], $again['query']['since'], $again['query']['count']], ['/api/traces/find/wait', 't.1:2', '1']);
    }

    public function waitForWithoutSinceTakesTheMarkFirst(): void
    {
        $api = $this->client(
            FakeTransport::json(['cursor' => 'c.7']),
            FakeTransport::page([self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
        );

        $api->traces()->waitFor();

        $calls = $this->transport->calls();
        Assert::same(\array_column($calls, 'path'), ['/api/events/cursor', '/api/traces/find/wait', '/api/traces/a/spans']);
        Assert::same($calls[1]['query']['since'], 'c.7');
    }

    public function waitForReturnsTreesWithoutUntil(): void
    {
        $api = $this->client(FakeTransport::page([self::trace('a')], 't.1:2'), self::tree('a', ['http.server']));

        $trees = $api->traces()->since('t.1:0')->waitFor();

        Assert::instanceOf($trees[0], TraceTree::class);
        Assert::same($trees[0]->traceId, 'a');
    }

    public function waitForReadsTheTreeOfTheSingleProject(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
            FakeTransport::page([self::trace('b')], 't.1:3'),
            self::tree('b', ['x']),
            FakeTransport::page([self::trace('c')], 't.1:4'),
            self::tree('c', ['x']),
        );

        $api->traces()->since('t.1:0')->project('shop')->waitFor();
        $api->traces()->since('t.1:0')->project('shop', 'billing')->waitFor();
        $api->traces()->since('t.1:0')->project('shop', 'shop')->waitFor();

        $calls = $this->transport->calls();
        Assert::same($calls[1]['query'], ['max_spans' => '2000', 'project' => 'shop']);
        Assert::same($calls[2]['query']['project'], ['shop', 'billing']);
        Assert::same($calls[3]['query'], ['max_spans' => '2000']);
        Assert::same([$calls[4]['query']['project'], $calls[5]['query']['project'] ?? null], ['shop', 'shop']);
    }

    public function waitForDropsATraceGoneBeforeItsTreeWasRead(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
            FakeTransport::page([self::trace('a', spans: 9)], 't.1:3'),
            FakeTransport::error(404, 'No trace a.', 'not_found'),
            FakeTransport::page([self::trace('b'), self::trace('c')], 't.1:4'),
            self::tree('b', ['x']),
            self::tree('c', ['x']),
        );

        $trees = $api->traces()->since('t.1:0')->waitFor(count: 2, timeout: 10);

        Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $trees), ['b', 'c']);
        Assert::same(\array_column(\array_column($this->transport->calls(), 'query'), 'count'), ['2', '1', '2']);
    }

    public function waitForStopsReadingTreesOnceTheCountIsMet(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a'), self::trace('b'), self::trace('c')], 't.1:4'),
            self::tree('a', ['x']),
        );

        $trees = $api->traces()->since('t.1:0')->waitFor(timeout: 0);

        Assert::same($trees[0]->traceId, 'a');
        Assert::same(\array_column($this->transport->calls(), 'path'), ['/api/traces/find', '/api/traces/a/spans']);
    }

    public function waitForOfNoTimeReadsTheListAsFarAsItMay(): void
    {
        $api = $this->client(FakeTransport::page([self::trace('a')], 't.1:4'), self::tree('a', ['x']));

        $api->traces()->since('t.1:0')->hasRoot()->waitFor(timeout: 0);

        Assert::same($this->transport->calls()[0], [
            'method' => 'GET',
            'path' => '/api/traces/find',
            'query' => ['limit' => '50', 'has_root' => 'true', 'since' => 't.1:0'],
            'body' => null,
        ]);
    }

    public function waitForGoesOnWithAWaitThatRanOut(): void
    {
        $api = $this->client(
            FakeTransport::timedOut([self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
            FakeTransport::page([self::trace('b')], 't.1:3'),
            self::tree('b', ['x']),
        );

        $trees = $api->traces()->since('t.1:0')->waitFor(count: 2, timeout: 10);

        Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $trees), ['a', 'b']);
        Assert::same(\array_column(\array_column($this->transport->calls(), 'query'), 'since'), ['t.1:0', 't.1:2']);
    }

    public function waitForChecksANewVersionOfAMatchEvenWhenTheCountIsMet(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:2', hasMore: true),
            self::tree('a', ['x']),
            FakeTransport::page([self::trace('b'), self::trace('c'), self::trace('a', spans: 9)], 't.1:5'),
            self::tree('b', ['x']),
            FakeTransport::error(404, 'No trace a.', 'not_found'),
            self::tree('c', ['x']),
        );

        $trees = $api->traces()->since('t.1:0')->waitFor(count: 2, timeout: 0);

        Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $trees), ['b', 'c']);
        Assert::same(\array_column($this->transport->calls(), 'path'), [
            '/api/traces/find',
            '/api/traces/a/spans',
            '/api/traces/find',
            '/api/traces/b/spans',
            '/api/traces/a/spans',
            '/api/traces/c/spans',
        ]);
    }

    public function waitForLeavesANewVersionOfATurnedDownTraceOnceTheCountIsMet(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:2', hasMore: true),
            self::tree('a', ['cli']),
            FakeTransport::page([self::trace('b'), self::trace('a', spans: 9)], 't.1:4'),
            self::tree('b', ['http.server']),
        );

        $trees = $api->traces()->since('t.1:0')->waitFor(
            timeout: 0,
            until: static fn(TraceTree $t): bool => $t->find(op: 'http.server') !== null,
        );

        Assert::same($trees[0]->traceId, 'b');
        Assert::same(\array_column($this->transport->calls(), 'path'), [
            '/api/traces/find',
            '/api/traces/a/spans',
            '/api/traces/find',
            '/api/traces/b/spans',
        ]);
    }

    public function waitForTimesOutWithTheTreesThatCameNamedAsTheirRowsWereListed(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a'), self::trace('b')], 't.1:2'),
            self::tree('a', ['http.server']),
            self::tree('b', ['cli']),
            FakeTransport::page([self::trace('a'), self::trace('b'), self::trace('x')], 't.1:3'),
        );

        try {
            $api->traces()->since('t.1:0')->hasRoot()->waitFor(
                count: 2,
                timeout: 0,
                until: static fn(TraceTree $t): bool => $t->find(op: 'http.server') !== null,
            );
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $waitTimeout->matched), ['a']);
            Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $waitTimeout->rejected), ['b']);
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0 s for 2 traces matching {"has_root":true} since the cursor t.1:0: 1 matched, 1 turned down by `until`.')
                ->contains("\nMatched:\n  - a GET /a: 3 spans, ok\nTurned down by `until`:\n  - b GET /b: 3 spans, ok");
            Assert::string($waitTimeout->describe())->endsWith("Since the mark came 3 traces, matching or not:\n  - a GET /a: 3 spans, ok\n  - b GET /b: 3 spans, ok\n  - x GET /x: 3 spans, ok");
            // The description reads the whole stream since the mark, without the filter
            Assert::same($this->transport->calls()[3]['query'], ['since' => 't.1:0', 'limit' => '50']);
        }
    }

    public function waitForTimeoutDescribesSpanConditionsAsSent(): void
    {
        $api = $this->client(FakeTransport::page([], 't.1:2'));

        try {
            $api->traces()->since('t.1:0')->spans(['op' => 'db*'])->waitFor(timeout: 0);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0 s for 1 traces matching {"spans":[{"op":"db*"}]} since the cursor t.1:0: 0 matched.');
        }
    }

    public function waitForTimeoutNamesARowWithoutRoot(): void
    {
        $api = $this->client(
            FakeTransport::page([['transaction_name' => null] + self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
        );

        try {
            $api->traces()->since('t.1:0')->waitFor(timeout: 0, until: static fn(): bool => false);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->getMessage())->endsWith("\n  - a (no root): 3 spans, ok");
        }
    }

    public function waitForEndsWithTimeoutWhenTheTreeGetsNoAnswerInTime(): never
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:2'),
            new ConnectionFailed('No answer within the timeout.', timedOut: true),
        );

        Expect::exception(WaitTimeout::class)->withMessageContaining('got no answer in time');

        $api->traces()->since('t.1:0')->waitFor();
    }

    public function waitForLeavesATimeoutOfACallInUntilToTheCaller(): never
    {
        $api = $this->client(FakeTransport::page([self::trace('a')], 't.1:2'), self::tree('a', ['x']));

        Expect::exception(ConnectionFailed::class)->withMessage('No answer to the call in until.');

        $api->traces()->since('t.1:0')->waitFor(until: static function (): bool {
            throw new ConnectionFailed('No answer to the call in until.', timedOut: true);
        });
    }

    public function rowReadsItsTreeAndTextInItsSingleProject(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:1'),
            self::tree('a', ['x']),
            FakeTransport::text('trace a, 1 spans'),
        );
        [$row] = $api->traces()->project('shop')->page()->items;

        $tree = $row->tree(maxSpans: 10);
        $text = $row->read(200);

        Assert::same($tree->traceId, 'a');
        Assert::same($text, 'trace a, 1 spans');
        [, $get, $read] = $this->transport->calls();
        Assert::same($get, ['method' => 'GET', 'path' => '/api/traces/a/spans', 'query' => ['max_spans' => '10', 'project' => 'shop'], 'body' => null]);
        Assert::same($read, ['method' => 'GET', 'path' => '/api/traces/a/text', 'query' => ['max_length' => '200', 'project' => 'shop'], 'body' => null]);
        Assert::false(\array_key_exists('client', (array) $row->__debugInfo()));
    }

    public function rowOfSeveralProjectsReadsTheWholeTrace(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:1'),
            self::tree('a', ['x']),
            FakeTransport::text('trace a'),
        );
        [$row] = $api->traces()->project('shop', 'billing')->page()->items;

        $row->tree();
        $row->read();

        [, $get, $read] = $this->transport->calls();
        Assert::same($get['query'], ['max_spans' => '2000']);
        Assert::same($read['query'], ['max_length' => '50000']);
    }

    public function rowOfAnIdOtherThanWordCharactersHasNoText(): void
    {
        $api = $this->client(FakeTransport::page([self::trace('a/b c?')], 't.1:1'));
        [$row] = $api->traces()->page()->items;

        try {
            $row->read();
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same($notFound->path, '/api/traces/a%2Fb%20c%3F/text');
        }
        Assert::count($this->transport->requests, 2);
    }

    public function rowOfAnIdOtherThanWordCharactersHasNoTree(): void
    {
        $api = $this->client(FakeTransport::page([self::trace('a/b c?')], 't.1:1'));
        [$row] = $api->traces()->page()->items;

        try {
            $row->tree();
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same($notFound->path, '/api/traces/a%2Fb%20c%3F/spans');
        }
        Assert::count($this->transport->requests, 2);
    }

    public function rowOfAWordIdReadsItsTreeAndText(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('Ab_9-z')], 't.1:1'),
            self::tree('Ab_9-z', ['x']),
            FakeTransport::text('trace'),
        );
        [$row] = $api->traces()->page()->items;

        $row->tree();
        $row->read();

        Assert::same($this->transport->requests[2]->url, 'http://127.0.0.1:8000/api/traces/Ab_9-z/spans?max_spans=2000');
        Assert::same($this->transport->requests[3]->url, 'http://127.0.0.1:8000/api/traces/Ab_9-z/text?max_length=50000');
    }

    public function readTakesALengthUpToTheLargestNumberOfTheRoutes(): void
    {
        $api = $this->client(FakeTransport::page([self::trace('a')], 't.1:1'), FakeTransport::text('trace'));
        [$row] = $api->traces()->page()->items;

        Assert::same($row->read(Check::MAX_NUMBER), 'trace');
        Assert::same($this->transport->calls()[1]['query'], ['max_length' => '999999999999999999']);

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('maxLength');

        $row->read(Check::MAX_NUMBER + 1);
    }

    public function readRefusesALengthBelowAHundred(): never
    {
        [$row] = $this->client(FakeTransport::page([self::trace('a')], 't.1:1'))->traces()->page()->items;

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`maxLength`');

        $row->read(99);
    }

    public function treeOfAVanishedRowIsNotFound(): void
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:1'),
            FakeTransport::error(404, 'No trace a.', 'not_found'),
        );
        [$row] = $api->traces()->page()->items;

        try {
            $row->tree();
            Assert::fail('No exception.');
        } catch (NotFound $e) {
            Assert::same([$e->path, $e->status, $e->kind], ['/api/traces/a/spans', 404, 'not_found']);
        }
    }

    public function textOfAVanishedRowIsNotFound(): never
    {
        $api = $this->client(
            FakeTransport::page([self::trace('a')], 't.1:1'),
            FakeTransport::error(404, 'No trace a.', 'not_found'),
        );
        [$row] = $api->traces()->page()->items;

        Expect::exception(NotFound::class);

        $row->read();
    }

    /**
     * A client whose transport answers the settings, then the given answers.
     */
    private function client(Response|\Throwable|\Closure ...$answers): Api
    {
        $this->transport = new FakeTransport(FakeTransport::settings(), ...$answers);

        return Api::create(transport: $this->transport);
    }
}
