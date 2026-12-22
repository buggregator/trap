<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Internal\QueryState;
use Buggregator\Trap\Client\Mcp\Internal\Reader;
use Buggregator\Trap\Client\Mcp\Mark;
use Buggregator\Trap\Client\Mcp\SpanCondition;
use Buggregator\Trap\Client\Mcp\Trace;
use Buggregator\Trap\Client\Mcp\TraceQuery;
use Buggregator\Trap\Client\Mcp\TraceTree;
use Buggregator\Trap\Client\Mcp\Transport\Request;
use Buggregator\Trap\Client\Mcp\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(TraceQuery::class)]
#[Covers(Trace::class)]
#[Covers(Reader::class)]
#[Covers(QueryState::class)]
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
        yield 'wait newest' => [static fn(TraceQuery $q): Mcp\WaitResult => $q->newest()->wait()];
        yield 'wait limit' => [static fn(TraceQuery $q): Mcp\WaitResult => $q->limit(3)->wait()];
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
     * The tree of a trace whose root is the first op, a span of the root's ID, and whose other ops are its children.
     *
     * @param non-empty-list<string> $ops
     *
     * @return \Closure(Request): Response
     */
    public static function tree(string $id, array $ops): \Closure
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

        return FakeTransport::tool([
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
        $mcp = $this->client(self::traces([self::trace('t1')], 't.1:2', hasMore: true));

        $page = $mcp->traces()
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

        Assert::same($this->transport->toolCalls()[0], [
            'tool' => 'traces_list',
            'trace_id' => ['t1', 't2'],
            'project' => ['shop', 'billing'],
            'source' => 'otel',
            'has_errors' => true,
            'n_plus_one' => true,
            'service' => 'shop*',
            'name' => 'POST /checkout',
            'min_duration_ms' => 100.0,
            'spans' => [['op' => 'http.server'], ['op' => 'db*', 'attributes' => ['db.system' => 'mysql']]],
            'min_spans' => 3,
            'has_root' => true,
            'search' => 'declined',
            'to' => 1765102242.5,
            'since' => 't.1:1',
            'order' => 'newest',
            'limit' => 10,
        ]);
        Assert::same($page->cursor, 't.1:2');
        Assert::true($page->hasMore);
        $trace = $page->items[0];
        Assert::same([$trace->traceId, $trace->transactionName, $trace->spanCount, $trace->services], ['t1', 'GET /t1', 3, ['shop']]);
        Assert::same([$trace->timestamp, $trace->updatedTimestamp, $trace->durationMs], [1765102242.0, 1765102243.5, 412.5]);
    }

    public function spansAddsConditionsToThoseHeld(): void
    {
        $mcp = $this->client(self::traces([], 't.1:0'));

        $mcp->traces()->spans(['op' => 'a'])->spans(new SpanCondition(isError: true))->page();

        Assert::same($this->transport->toolCalls()[0]['spans'], [['op' => 'a'], ['is_error' => true]]);
    }

    #[DataProvider('provideRepeatedConditions')]
    public function conditionGivenAgainIsRefused(\Closure $build): never
    {
        $query = Mcp::create(transport: new FakeTransport())->traces();

        Expect::exception(\LogicException::class)->withMessageContaining('already');

        $build($query);
    }

    #[DataProvider('provideRefusedFilters')]
    public function builderRefusesWhatTheServerWould(\Closure $build): never
    {
        $query = Mcp::create(transport: new FakeTransport())->traces();

        Expect::exception(\InvalidArgumentException::class);

        $build($query);
    }

    #[DataProvider('provideRefusedTerminals')]
    public function terminalRefusesStateItCantSend(\Closure $run): never
    {
        $query = Mcp::create(transport: new FakeTransport())->traces();

        Expect::exception(\LogicException::class)->withMessageContaining('traces()->');

        $run($query);
    }

    public function allPagesUntilNothingIsLeftAndKeepsLatestVersions(): void
    {
        $mcp = $this->client(
            self::traces([self::trace('a'), self::trace('b')], 't.1:2', hasMore: true),
            self::traces([self::trace('a', spans: 7)], 't.1:3'),
        );

        $traces = $mcp->traces()->limit(2)->all();

        Assert::same(\array_map(static fn(Trace $t): string => $t->traceId, $traces), ['a', 'b']);
        Assert::same($traces[0]->spanCount, 7);
        Assert::same(\array_column($this->transport->toolCalls(), 'since'), ['t.1:2']);
    }

    public function firstInNewestOrderGivesUpAtTheTimeout(): never
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        for ($i = 0; $i < 200; ++$i) {
            $this->transport->push(static function (Request $request): Response {
                \usleep(5_000);
                return self::traces([], 't.1:9', hasMore: true)($request);
            });
        }
        $mcp = Mcp::create(timeout: 0.05, transport: $this->transport);

        Expect::exception(ScanIncomplete::class)->withMessageContaining('traces_list');

        $mcp->traces()->newest()->first();
    }

    public function markSendsLimitZeroAlone(): void
    {
        $mcp = $this->client(self::traces([], 't.1:5'));

        $cursor = $mcp->traces()->hasErrors()->mark();

        Assert::same($cursor, 't.1:5');
        Assert::same($this->transport->toolCalls(), [['tool' => 'traces_list', 'limit' => 0]]);
    }

    public function waitWithoutSinceTakesTheMarkFirst(): void
    {
        $mcp = $this->client(self::traces([], 't.1:5'), self::waited([self::trace('a')], 't.1:6'));

        $result = $mcp->traces()->hasRoot()->wait(count: 2, timeout: 3);

        Assert::same($result->items[0]->traceId, 'a');
        Assert::false($result->timedOut);
        Assert::same($this->transport->toolCalls()[1], [
            'tool' => 'traces_wait',
            'has_root' => true,
            'since' => 't.1:5',
            'count' => 2,
            'timeout' => 3.0,
        ]);
    }

    public function waitCountIsCappedAtFifty(): never
    {
        $query = Mcp::create(transport: new FakeTransport())->traces()->since('t.1:0');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`count` takes 1 to 50');

        $query->wait(count: 51);
    }

    public function minSpansTakesOneOrMore(): never
    {
        $query = Mcp::create(transport: new FakeTransport())->traces();

        Expect::exception(\InvalidArgumentException::class)->withMessage('`minSpans` takes 1 or more, got 0.');

        $query->minSpans(0);
    }

    public function waitForReadsTheTreeOfEachTraceForUntil(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2'),
            self::tree('a', ['http.server']),
            self::waited([self::trace('a', spans: 3)], 't.1:3'),
            self::tree('a', ['http.server', 'db.sql.query']),
        );

        $trees = $mcp->traces()->since('t.1:0')->traceId('a')->waitFor(
            until: static fn(TraceTree $t): bool => $t->find(op: 'db.*') !== null,
        );

        Assert::count($trees, 1);
        Assert::same($trees[0]->spans[1]->op, 'db.sql.query');
        [$wait, $get, $again] = $this->transport->toolCalls();
        Assert::same([$wait['tool'], $wait['since'], $wait['trace_id'], $wait['count']], ['traces_wait', 't.1:0', 'a', 1]);
        Assert::same($get, ['tool' => 'trace_get', 'trace_id' => 'a', 'format' => 'spans', 'max_spans' => 2000]);
        Assert::same([$again['since'], $again['count']], ['t.1:2', 1]);
    }

    public function waitForReturnsTreesWithoutUntil(): void
    {
        $mcp = $this->client(self::waited([self::trace('a')], 't.1:2'), self::tree('a', ['http.server']));

        $trees = $mcp->traces()->since('t.1:0')->waitFor();

        Assert::instanceOf($trees[0], TraceTree::class);
        Assert::same($trees[0]->traceId, 'a');
    }

    public function waitForReadsTheTreeOfTheSingleProject(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
            self::waited([self::trace('b')], 't.1:3'),
            self::tree('b', ['x']),
            self::waited([self::trace('c')], 't.1:4'),
            self::tree('c', ['x']),
        );

        $mcp->traces()->since('t.1:0')->project('shop')->waitFor();
        $mcp->traces()->since('t.1:0')->project('shop', 'billing')->waitFor();
        $mcp->traces()->since('t.1:0')->project('shop', 'shop')->waitFor();

        $calls = $this->transport->toolCalls();
        Assert::same($calls[1]['project'] ?? null, 'shop');
        Assert::false(\array_key_exists('project', $calls[3]));
        Assert::same([$calls[4]['project'] ?? null, $calls[5]['project'] ?? null], ['shop', 'shop']);
    }

    public function waitForDropsATraceGoneBeforeItsTreeWasRead(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2'),
            self::tree('a', ['x']),
            self::waited([self::trace('a', spans: 9)], 't.1:3'),
            FakeTransport::toolError('No trace a: call traces_list for the current IDs.', 'not_found'),
            self::waited([self::trace('b'), self::trace('c')], 't.1:4'),
            self::tree('b', ['x']),
            self::tree('c', ['x']),
        );

        $trees = $mcp->traces()->since('t.1:0')->waitFor(count: 2, timeout: 10);

        Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $trees), ['b', 'c']);
        Assert::same(\array_column($this->transport->toolCalls(), 'count'), [2, 1, 2]);
    }

    public function waitForStopsReadingTreesOnceTheCountIsMet(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a'), self::trace('b'), self::trace('c')], 't.1:4', timedOut: true),
            self::tree('a', ['x']),
        );

        $trees = $mcp->traces()->since('t.1:0')->waitFor(timeout: 0);

        Assert::same($trees[0]->traceId, 'a');
        Assert::same(\array_column($this->transport->toolCalls(), 'tool'), ['traces_wait', 'trace_get']);
    }

    public function waitForChecksANewVersionOfAMatchEvenWhenTheCountIsMet(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2', hasMore: true),
            self::tree('a', ['x']),
            self::waited([self::trace('b'), self::trace('c'), self::trace('a', spans: 9)], 't.1:5'),
            self::tree('b', ['x']),
            FakeTransport::toolError('No trace a: call traces_list for the current IDs.', 'not_found'),
            self::tree('c', ['x']),
        );

        $trees = $mcp->traces()->since('t.1:0')->waitFor(count: 2, timeout: 0);

        Assert::same(\array_map(static fn(TraceTree $t): string => $t->traceId, $trees), ['b', 'c']);
        Assert::same(
            \array_map(static fn(array $c): string => $c['tool'] . ':' . ($c['trace_id'] ?? ''), $this->transport->toolCalls()),
            ['traces_wait:', 'trace_get:a', 'traces_wait:', 'trace_get:b', 'trace_get:a', 'trace_get:c'],
        );
    }

    public function waitForLeavesANewVersionOfATurnedDownTraceOnceTheCountIsMet(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2', hasMore: true),
            self::tree('a', ['cli']),
            self::waited([self::trace('b'), self::trace('a', spans: 9)], 't.1:4'),
            self::tree('b', ['http.server']),
        );

        $trees = $mcp->traces()->since('t.1:0')->waitFor(
            timeout: 0,
            until: static fn(TraceTree $t): bool => $t->find(op: 'http.server') !== null,
        );

        Assert::same($trees[0]->traceId, 'b');
        Assert::same(
            \array_map(static fn(array $c): string => $c['tool'] . ':' . ($c['trace_id'] ?? ''), $this->transport->toolCalls()),
            ['traces_wait:', 'trace_get:a', 'traces_wait:', 'trace_get:b'],
        );
    }

    public function waitForTimeoutNamesATraceWithoutRootByTheSpanWhoseParentHasNotArrived(): void
    {
        $span = static fn(string $id, ?string $parent, string $description, float $start): array => [
            'span_id' => $id,
            'parent_span_id' => $parent,
            'op' => 'db.sql.query',
            'description' => $description,
            'status' => 'ok',
            'start_offset_ms' => $start,
            'duration_ms' => 1.0,
            'is_error' => false,
            'source' => 'otel',
            'service_name' => 'shop',
            'peer_type' => null,
            'peer_address' => null,
            'attributes' => null,
        ];
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2', timedOut: true),
            FakeTransport::tool([
                'trace_id' => 'a',
                'duration_ms' => 2.0,
                'transaction' => null,
                'summary' => ['status' => 'ok', 'span_count' => 3, 'error_count' => 0, 'failed_spans' => 0, 'exceptions' => 0, 'error_logs' => 0],
                'spans' => [$span('c2', 'c1', 'child', 0.0), $span('c1', 'p0', 'SELECT 1', 1.0), $span('c3', 'p0', 'later', 2.0)],
                'n_plus_one' => [],
                'related_errors' => [],
                'related_log_count' => 0,
            ]),
        );

        try {
            $mcp->traces()->since('t.1:0')->waitFor(timeout: 0, until: static fn(): bool => false);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->getMessage())->contains("\n  - a SELECT 1: 3 spans, ok");
        }
    }

    public function waitForTimesOutWithTheTreesThatCame(): void
    {
        $mcp = $this->client(
            self::waited([self::trace('a'), self::trace('b')], 't.1:2', timedOut: true),
            self::tree('a', ['http.server']),
            self::tree('b', ['cli']),
            self::traces([self::trace('a'), self::trace('b'), self::trace('x')], 't.1:3'),
        );

        try {
            $mcp->traces()->since('t.1:0')->hasRoot()->waitFor(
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
                ->contains("\nMatched:\n  - a GET /a: 2 spans, ok\nTurned down by `until`:\n  - b GET /b: 2 spans, ok");
            Assert::string($waitTimeout->describe())->endsWith("Since the mark came 3 traces, matching or not:\n  - a GET /a: 3 spans, ok\n  - b GET /b: 3 spans, ok\n  - x GET /x: 3 spans, ok");
        }
    }

    public function waitForEndsWithTimeoutWhenTheTreeGetsNoAnswerInTime(): never
    {
        $mcp = $this->client(
            self::waited([self::trace('a')], 't.1:2'),
            new ConnectionFailed('No answer within the timeout.', timedOut: true),
        );

        Expect::exception(WaitTimeout::class)->withMessageContaining('got no answer in time');

        $mcp->traces()->since('t.1:0')->waitFor();
    }

    public function waitForLeavesATimeoutOfACallInUntilToTheCaller(): never
    {
        $mcp = $this->client(self::waited([self::trace('a')], 't.1:2'), self::tree('a', ['x']));

        Expect::exception(ConnectionFailed::class)->withMessage('No answer to the call in until.');

        $mcp->traces()->since('t.1:0')->waitFor(until: static function (): bool {
            throw new ConnectionFailed('No answer to the call in until.', timedOut: true);
        });
    }

    public function rowReadsItsTreeAndTextInItsSingleProject(): void
    {
        $mcp = $this->client(
            self::traces([self::trace('a')], 't.1:1'),
            self::tree('a', ['x']),
            FakeTransport::text('trace a, 1 spans'),
        );
        [$row] = $mcp->traces()->project('shop')->page()->items;

        $tree = $row->tree(maxSpans: 10);
        $text = $row->read(200);

        Assert::same($tree->traceId, 'a');
        Assert::same($text, 'trace a, 1 spans');
        [, $get, $read] = $this->transport->toolCalls();
        Assert::same($get, ['tool' => 'trace_get', 'trace_id' => 'a', 'format' => 'spans', 'max_spans' => 10, 'project' => 'shop']);
        Assert::same($read, ['tool' => 'trace_get', 'trace_id' => 'a', 'max_length' => 200, 'project' => 'shop']);
        Assert::false(\array_key_exists('client', (array) $row->__debugInfo()));
    }

    public function treeOfAVanishedRowIsNotFound(): never
    {
        $mcp = $this->client(
            self::traces([self::trace('a')], 't.1:1'),
            FakeTransport::toolError('No trace a.', 'not_found'),
        );
        [$row] = $mcp->traces()->page()->items;

        Expect::exception(NotFound::class);

        $row->tree();
    }

    /**
     * @param list<array<string, mixed>> $traces
     *
     * @return \Closure(Request): Response
     */
    private static function traces(array $traces, string $cursor, bool $hasMore = false): \Closure
    {
        return FakeTransport::tool(['traces' => $traces, 'cursor' => $cursor, 'has_more' => $hasMore]);
    }

    /**
     * @param list<array<string, mixed>> $traces
     *
     * @return \Closure(Request): Response
     */
    private static function waited(array $traces, string $cursor, bool $hasMore = false, bool $timedOut = false): \Closure
    {
        return FakeTransport::tool(['traces' => $traces, 'cursor' => $cursor, 'has_more' => $hasMore, 'timed_out' => $timedOut]);
    }

    /**
     * @param \Closure(Request): Response|Response|\Throwable ...$answers After the handshake.
     */
    private function client(\Closure|Response|\Throwable ...$answers): Mcp
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        $this->transport->push(...$answers);

        return Mcp::create(transport: $this->transport);
    }
}
