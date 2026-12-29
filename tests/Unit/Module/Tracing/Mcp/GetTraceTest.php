<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\Protocol\McpServer;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Sentry\Frame\EnvelopeItem;
use Buggregator\Trap\Module\Sentry\Frame\SentryEnvelope;
use Buggregator\Trap\Module\Sentry\Frontend\EnvelopeMapper;
use Buggregator\Trap\Module\Tracing\Frontend\TelemetryMapper;
use Buggregator\Trap\Module\Tracing\Http\OtlpTrap\JsonTracesDecoder;
use Buggregator\Trap\Module\Tracing\Mcp\GetTrace;
use Buggregator\Trap\Module\Tracing\Mcp\TraceSpans;
use Buggregator\Trap\Module\Tracing\TraceRead;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Insight\Finding;
use Buggregator\Trap\Server\Telemetry\Insight\RepeatedQuery;
use Buggregator\Trap\Server\Telemetry\Insight\TraceInsights;
use Buggregator\Trap\Server\Telemetry\Insight\TraceRule;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\SpanObject;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(GetTrace::class)]
#[Covers(TraceRead::class)]
#[Covers(TraceSpans::class)]
#[Covers(SpanObject::class)]
final class GetTraceTest
{
    private const TRACE = '382bfca057473920912cab0a4ed95abe';
    private const SENTRY_TRACE = '5b8efff798038103d269b633813fc60c';

    public function testShowsTraceAsPlainTextTree(): void
    {
        $trap = self::trap();

        $text = $trap->get(GetTrace::class)->call(['trace_id' => \strtoupper(self::TRACE)]);

        Assert::string($text)->matchesRegex(
            '/^trace ' . self::TRACE . ', 4 spans, service e2e-app, source otel, project default, status error, updated at \d{4}-[^\n]+\n# Trace /',
        );
        Assert::string($text)->contains("\nGET /orders SERVER 27.69 ms OK id:286e73f2056fe20e\n")->contains("   └─ template.load INTERNAL 14.46 ms +12.97 ms id:8118bc4ed687fb8d\n         template.name: \"orders.twig\"\n")->notContains("\e")->notMatchesRegex('/ $/m');
        // Read into the kind and the status, not listed
        Assert::string($text)->notContains('otel.');
    }

    public function testShowsSentryTransactionWithItsSpans(): void
    {
        $trap = self::sentryTrap();

        $text = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE]);

        Assert::string($text)
            ->startsWith('trace ' . self::SENTRY_TRACE . ', 2 spans, service checkout-api, source sentry, project shop, status error, updated at ')
            ->contains("\nPOST /checkout SERVER 250.00 ms OK id:aaaaaaaaaaaaaaaa\n")
            ->contains("└─ http.client: POST http://payments/charge CLIENT 100.00 ms ERROR: internal_error +100.00 ms id:bbbbbbbbbbbbbbbb\n")
            ->contains("      http.response.status_code: 502\n");
    }

    public function testHeaderNamesSeveralServicesAndProjectsAndLeavesOutWhatTheTraceHasNot(): void
    {
        $trap = new Trap();
        $shop = new Batch('shop');
        $shop->transactions[] = new Transaction('t1', 'shop', self::TRACE, 'a0', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $billing = new Batch('billing');
        $billing->transactions[] = new Transaction('t2', 'billing', self::TRACE, 'b0', 'a1', 'POST /pay', 'http.server', 'ok', 1.2, 1.5, Source::Sentry, 'pay');
        $billing->spans[] = new Span('billing', self::SENTRY_TRACE, 's1', null, null, 'db', 'SELECT 1', 'ok', 1.0, 1.1, Source::Sentry, '');
        $trap->get(TelemetryStore::class)->add($shop);
        $trap->get(TelemetryStore::class)->add($billing);
        $tool = $trap->get(GetTrace::class);

        Assert::string($tool->call(['trace_id' => self::TRACE]))
            ->matchesRegex('/^trace ' . self::TRACE . ', 2 spans, services (web\/pay|pay\/web), source sentry, projects (shop\/billing|billing\/shop), status ok, updated at /');
        Assert::string($tool->call(['trace_id' => self::SENTRY_TRACE]))
            ->startsWith('trace ' . self::SENTRY_TRACE . ', 1 span, source sentry, project billing, status ok, updated at ');
    }

    public function testListsFindingsAboveTheTree(): void
    {
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(self::envelope(self::repeatedQueries(6)));

        $text = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE]);

        Assert::string($text)->matchesRegex(
            '/^trace [^\n]+\nfindings, the heaviest first:\n'
            . '- n_plus_one: 6 spans, 12\.00 ms in total, in transaction "GET \/cart", from app\/Cart\.php:31, first id:1111111111111111\n'
            . '  SELECT \* FROM products WHERE id = \?\n# Trace /',
        );
    }

    public function testNoFindingsNoSection(): void
    {
        $text = self::trap()->get(GetTrace::class)->call(['trace_id' => self::TRACE]);

        Assert::string($text)->notContains('findings');
    }

    public function testLongTextIsTruncated(): void
    {
        $text = self::trap()->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'max_length' => 100]);

        Assert::string($text)->contains("\n\n[Truncated: 100 of ");
        Assert::same(\mb_strpos($text, "\n\n[Truncated"), 100);
    }

    public function testSpansFormatGivesTheTracePageAsAnObject(): void
    {
        $trap = self::sentryTrap();
        $error = $trap->add(Trap::sentry([
            'contexts' => ['trace' => ['trace_id' => \strtoupper(self::SENTRY_TRACE), 'span_id' => 'bbbbbbbbbbbbbbbb']],
            'exception' => ['values' => [[
                'type' => 'RuntimeException',
                'value' => 'Payment declined',
                'stacktrace' => ['frames' => [
                    ['filename' => 'vendor/lib.php', 'lineno' => 3, 'function' => 'call'],
                    ['filename' => 'src/Pay.php', 'lineno' => 57, 'function' => 'App\Pay::charge', 'in_app' => true],
                    ['filename' => 'vendor/http.php', 'lineno' => 9],
                ]],
            ]]],
        ]));
        $trap->add(Trap::log('declined', 'INFO', ['trace_id' => self::SENTRY_TRACE]));
        $profile = $trap->store->add(new Event('profile-1', 'profiler', [], 1_700_000_001.0, facets: ['tag:sentry.transaction_id' => ['e1']]));
        // Newer, of another transaction
        $trap->store->add(new Event('profile-2', 'profiler', [], 1_700_000_002.0, facets: ['tag:sentry.transaction_id' => ['e2']]));

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans']);

        Assert::same(\array_keys($result), [
            'trace_id', 'duration_ms', 'transaction', 'summary', 'spans', 'n_plus_one', 'related_errors', 'related_log_count',
        ]);
        Assert::same($result['trace_id'], self::SENTRY_TRACE);
        Assert::same($result['duration_ms'], 250.0);
        Assert::same($result['transaction'], [
            'id' => 'e1',
            'transaction_name' => 'POST /checkout',
            'op' => 'http.server',
            'status' => 'ok',
            'is_error' => false,
            'timestamp' => 1_700_000_000.0,
            'end_timestamp' => 1_700_000_000.25,
            'duration_ms' => 250.0,
            'sources' => ['sentry'],
            'span_id' => 'aaaaaaaaaaaaaaaa',
            'parent_span_id' => null,
            'source' => 'sentry',
            'service_name' => 'checkout-api',
            'profile_uuid' => $profile->event->uuid,
            'attributes' => null,
        ]);
        Assert::same($result['summary'], [
            'status' => 'error',
            'span_count' => 2,
            'error_count' => 2,
            'failed_spans' => 1,
            'exceptions' => 1,
            'error_logs' => 0,
        ]);
        Assert::same($result['spans'], [[
            'span_id' => 'bbbbbbbbbbbbbbbb',
            'parent_span_id' => 'aaaaaaaaaaaaaaaa',
            'op' => 'http.client',
            'description' => 'POST http://payments/charge',
            'status' => 'internal_error',
            'start_offset_ms' => 100.0,
            'duration_ms' => 100.0,
            'is_error' => true,
            'source' => 'sentry',
            'service_name' => 'checkout-api',
            'peer_type' => 'http',
            'peer_address' => 'payments',
            'attributes' => ['http.response.status_code' => 502],
        ]]);
        Assert::same($result['n_plus_one'], []);
        Assert::same(\array_diff_key($result['related_errors'][0], ['uuid' => true, 'timestamp' => true]), [
            'span_id' => 'bbbbbbbbbbbbbbbb',
            'exception_type' => 'RuntimeException',
            'exception_value' => 'Payment declined',
            'frame' => ['file' => 'src/Pay.php', 'line' => 57, 'function' => 'App\Pay::charge'],
        ]);
        Assert::same($result['related_errors'][0]['uuid'], $error->event->uuid);
        Assert::same($result['related_log_count'], 1);
    }

    public function testSpansFormatListsRepeatedQueries(): void
    {
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(self::envelope(self::repeatedQueries(6)));

        $groups = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans'])['n_plus_one'];

        Assert::same($groups, [[
            'transaction_id' => 'e1',
            'query' => 'SELECT * FROM products WHERE id = ?',
            'count' => 6,
            'total_ms' => 12.001,
            'origin' => 'app/Cart.php:31',
            'span_ids' => ['1111111111111111', '2222222222222222', '3333333333333333', '4444444444444444', '5555555555555555', '6666666666666666'],
        ]]);
    }

    public function testSpansFormatListsOnlyTheRepeatedQueriesOfTheFindings(): void
    {
        $trap = new Trap();
        $trap->container->set(new TraceInsights([new RepeatedQuery(), new class implements TraceRule {
            public function check(Trace $trace): array
            {
                return [new Finding('slow_span', 'e1', ['aaaaaaaaaaaaaaaa'], 'GET /cart', 1, 1_000.0)];
            }
        }]));
        $trap->get(EnvelopeMapper::class)->map(self::envelope(self::repeatedQueries(6)));

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans']);

        Assert::same(\array_column($result['n_plus_one'], 'count'), [6]);
        Assert::string($trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE]))->contains('- slow_span: 1 spans');
    }

    public function testMaxSpansKeepsTheEarliest(): void
    {
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(self::envelope(self::repeatedQueries(6)));

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans', 'max_spans' => 2]);

        Assert::same(\array_column($result['spans'], 'span_id'), ['1111111111111111', '2222222222222222']);
        Assert::same($result['spans_omitted'], ['reason' => 'too_many', 'count' => 6, 'limit' => 2]);
        Assert::same($result['summary']['span_count'], 7, 'The summary covers the whole trace, the root too.');
        Assert::count($result['n_plus_one'], 1);
    }

    public function testSpansWithoutATransactionCountFromTheEarliestStartAndTheUnknownStartsComeLast(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->spans[] = new Span('default', self::TRACE, 's3', 's0', null, 'db', 'SELECT 3', 'ok', null, null, Source::Sentry, 'api');
        $batch->spans[] = new Span('default', self::TRACE, 's2', 's0', null, 'db', 'SELECT 2', 'ok', 1.5, 1.75, Source::Sentry, 'api');
        $batch->spans[] = new Span('default', self::TRACE, 's1', 's0', null, 'cache.get', 'k', 'ok', 1.25, null, Source::Sentry, '');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans']);

        Assert::null($result['transaction']);
        Assert::same(
            \array_map(static fn(array $span): array => [$span['span_id'], $span['start_offset_ms'], $span['duration_ms'], $span['service_name'], $span['peer_type'], $span['attributes']], $result['spans']),
            [['s1', 0.0, null, null, 'unknown', null], ['s2', 250.0, 250.0, 'api', 'unknown', null], ['s3', null, null, 'api', 'unknown', null]],
        );
        Assert::same($result['duration_ms'], 500.0);
    }

    #[DataSet([null], 'none')]
    #[DataSet([''], 'empty')]
    public function testRootSentWithoutASpanIdHasItsOwnId(?string $spanId): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', self::TRACE, $spanId, null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans']);

        Assert::same($result['transaction']['span_id'], 't1');
    }

    public function testRootHasTheParentFailureAndAttributesOfASpan(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', self::TRACE, 'a0', 'remote', 'GET /', 'http.server', 'internal_error', 1.0, 2.0, Source::Otel, 'web', ['http.route' => '/']);
        $trap->get(TelemetryStore::class)->add($batch);

        $root = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans'])['transaction'];

        Assert::same(
            [$root['parent_span_id'], $root['is_error'], $root['attributes']],
            ['remote', true, ['http.route' => '/']],
        );
    }

    public function testSentryTransactionRootHasItsParentFailureAndTraceData(): void
    {
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(new SentryEnvelope([], [new EnvelopeItem(['type' => 'transaction'], [
            'event_id' => 'e1',
            'transaction' => 'POST /checkout',
            'contexts' => ['trace' => [
                'trace_id' => self::SENTRY_TRACE,
                'span_id' => 'aaaaaaaaaaaaaaaa',
                'parent_span_id' => 'cccccccccccccccc',
                'op' => 'http.server',
                'status' => 'internal_error',
                'data' => ['http.route' => '/checkout'],
            ]],
            'start_timestamp' => 1_700_000_000.0,
            'timestamp' => 1_700_000_000.25,
        ])], project: 'shop'));

        $root = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans'])['transaction'];

        Assert::same(
            [$root['parent_span_id'], $root['is_error'], $root['attributes']],
            ['cccccccccccccccc', true, ['http.route' => '/checkout']],
        );
    }

    public function testSentrySegmentRootHasItsParentFailureAndAttributes(): void
    {
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(new SentryEnvelope([], [new EnvelopeItem(['type' => 'span'], ['items' => [[
            'trace_id' => self::SENTRY_TRACE,
            'span_id' => 'aaaaaaaaaaaaaaaa',
            'parent_span_id' => 'cccccccccccccccc',
            'name' => 'GET /orders',
            'is_segment' => true,
            'status' => 'error',
            'start_timestamp' => 1_700_000_000.0,
            'end_timestamp' => 1_700_000_000.25,
            'data' => ['http.route' => '/orders'],
            'attributes' => ['sentry.op' => ['type' => 'string', 'value' => 'http.server']],
        ]]])], project: 'shop'));

        $root = $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans'])['transaction'];

        Assert::same(
            [$root['parent_span_id'], $root['is_error'], $root['attributes']],
            ['cccccccccccccccc', true, ['http.route' => '/orders', 'sentry.op' => 'http.server']],
        );
    }

    public function testSpanOfTheRootIdStandsForTheRootWhileTransactionKeepsItsOwnFields(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', self::TRACE, 'a0', null, 'GET /', 'http.server', 'internal_error', 1.0, 2.0, Source::Sentry, 'web', ['x' => 1]);
        $batch->spans[] = new Span('default', self::TRACE, 'a0', null, 't1', 'http.server', 'GET /', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans']);

        Assert::same([$result['transaction']['is_error'], $result['transaction']['attributes']], [true, ['x' => 1]]);
        Assert::same($result['summary']['failed_spans'], 0, 'The span stands for the root in the counts.');
        Assert::same(
            \array_map(static fn(array $span): array => [$span['span_id'], $span['is_error']], $result['spans']),
            [['a0', false]],
        );
    }

    public function testOtlpRootContinuingARemoteCallHasItsParentAndFailure(): void
    {
        $trap = new Trap();
        $trap->get(TelemetryMapper::class)->map((new JsonTracesDecoder())->decode(\json_encode(['resourceSpans' => [[
            'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => 'pay']]]],
            'scopeSpans' => [['spans' => [[
                'traceId' => self::TRACE,
                'spanId' => 'b000000000000000',
                'parentSpanId' => 'a000000000000000',
                'name' => 'POST /pay',
                'kind' => 2,
                'startTimeUnixNano' => '1700000000000000000',
                'endTimeUnixNano' => '1700000000250000000',
                'attributes' => [['key' => 'http.route', 'value' => ['stringValue' => '/pay']]],
                'status' => ['code' => 2],
            ]]]],
        ]]], \JSON_THROW_ON_ERROR), new \DateTimeImmutable()));

        $root = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans'])['transaction'];

        Assert::same([$root['parent_span_id'], $root['is_error']], ['a000000000000000', true]);
        Assert::same($root['attributes']['http.route'] ?? null, '/pay');
    }

    public function testOtlpServerSpanAttributesReachTheRoot(): void
    {
        $root = self::trap()->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans'])['transaction'];

        Assert::same($root['transaction_name'], 'GET /orders');
        Assert::same([$root['parent_span_id'], $root['is_error']], [null, false]);
        Assert::same($root['attributes']['http.response.status_code'] ?? null, 200);
    }

    public function testRootWithoutAnOpHasNullOp(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', self::TRACE, 'a0', null, 'GET /', '', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans']);

        Assert::null($result['transaction']['op']);
    }

    public function testSpanWithoutAnOpHasNullOp(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->spans[] = new Span('default', self::TRACE, 's1', null, null, '', 'work', 'ok', 1.0, 2.0, Source::Sentry, 'api');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans']);

        Assert::null($result['spans'][0]['op']);
    }

    public function testOtherTransactionsAreSpansOfTheirServices(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', self::TRACE, 'a0', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $batch->transactions[] = new Transaction('t2', 'default', self::TRACE, 'b0', 'a1', 'POST /pay', 'http.server', 'ok', 0.5, 1.5, Source::Otel, 'pay');
        $trap->get(TelemetryStore::class)->add($batch);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans']);

        Assert::same($result['transaction']['id'], 't1');
        Assert::same($result['transaction']['sources'], ['sentry', 'otel']);
        Assert::same($result['spans'], [[
            'span_id' => 'b0',
            'parent_span_id' => 'a1',
            'op' => 'http.server',
            'description' => 'POST /pay',
            'status' => 'ok',
            'start_offset_ms' => -500.0,
            'duration_ms' => 1000.0,
            'is_error' => false,
            'source' => 'otel',
            'service_name' => 'pay',
            'peer_type' => null,
            'peer_address' => null,
            'attributes' => null,
            'is_transaction' => true,
            'transaction_id' => 't2',
        ]]);
    }

    public function testProjectNarrowsTheTrace(): void
    {
        $trap = new Trap();
        $shop = new Batch('shop');
        $shop->transactions[] = new Transaction('t1', 'shop', self::TRACE, 'a0', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $billing = new Batch('billing');
        $billing->transactions[] = new Transaction('t2', 'billing', self::TRACE, 'b0', 'a1', 'POST /pay', 'http.server', 'ok', 1.2, 1.5, Source::Sentry, 'pay');
        $billing->logs[] = new Log('l1', 'billing', 'error', 'declined', 1.3, Source::Sentry, self::TRACE);
        $trap->get(TelemetryStore::class)->add($shop);
        $trap->get(TelemetryStore::class)->add($billing);

        $result = $trap->get(GetTrace::class)->call(['trace_id' => self::TRACE, 'format' => 'spans', 'project' => 'billing']);

        Assert::same($result['transaction']['id'], 't2');
        Assert::same($result['spans'], []);
        Assert::same([$result['summary']['span_count'], $result['summary']['error_logs'], $result['related_log_count']], [1, 1, 1]);
    }

    #[DataSet([['trace_id' => 'ffff'], 'No trace with ID `ffff`: it may have been dropped. Call `traces_list` for the current IDs.'], 'unknown trace')]
    #[DataSet([['trace_id' => 'ffff', 'project' => 'shop'], 'No trace with ID `ffff`: it may have been dropped. Call `traces_list` for the current IDs.'], 'unknown trace of a project')]
    #[DataSet([['trace_id' => self::TRACE, 'project' => 'none'], 'No trace with ID `' . self::TRACE . '` in project `none`: it may have been dropped. Call `traces_list` for the current IDs.'], 'none of the project')]
    public function testUnknownTraceIsNotFound(array $arguments, string $message): void
    {
        $server = new McpServer(self::trap()->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'trace_get', 'arguments' => $arguments]);

        Assert::same($result, [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
            '_meta' => [ErrorKind::META => 'not_found'],
        ]);
    }

    #[DataSet([[], '`trace_id` must be a non-empty string.'], 'missing ID')]
    #[DataSet([['trace_id' => ''], '`trace_id` must be a non-empty string.'], 'empty ID')]
    #[DataSet([['trace_id' => self::TRACE, 'project' => ''], '`project` must be a non-empty string: leave it out for the whole trace.'], 'empty project')]
    #[DataSet([['trace_id' => self::TRACE, 'format' => 'tree'], '`format` must be one of: text, spans.'], 'unknown format')]
    #[DataSet([['trace_id' => self::TRACE, 'format' => 'spans', 'max_length' => 500], '`max_length` is of `format: text` only.'], 'a text argument')]
    #[DataSet([['trace_id' => self::TRACE, 'max_spans' => 5], '`max_spans` is of `format: spans` only.'], 'a spans argument')]
    #[DataSet([['trace_id' => self::TRACE, 'format' => 'spans', 'max_spans' => 2001], '`max_spans` must be an integer from 1 to 2000.'], 'too many spans')]
    public function testRejectsInvalidCalls(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        self::trap()->get(GetTrace::class)->call($arguments);
    }

    public function testArgumentsAtTheirDefaultsBelongToNoFormat(): void
    {
        $result = self::trap()->get(GetTrace::class)->call([
            'trace_id' => self::TRACE,
            'format' => 'spans',
            'max_length' => 50_000,
        ]);

        Assert::same($result['trace_id'], self::TRACE);
    }

    public function testIsReadOnlyToolWithoutOutputSchema(): void
    {
        $tool = (new Trap())->get(Tools::class)->get('trace_get');

        Assert::instanceOf($tool, GetTrace::class);
        Assert::same($tool->title(), 'Get trace');
        Assert::string($tool->description())->contains('`format: spans`')->contains('`traces_list`');
        Assert::null($tool->outputSchema());
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
        Assert::same($tool->inputSchema()['required'], ['trace_id']);
        Assert::same(\array_keys($tool->inputSchema()['properties']), ['trace_id', 'project', 'format', 'max_length', 'max_spans']);
    }

    public function testSpansComeAsStructuredContent(): void
    {
        $server = new McpServer(self::trap()->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'trace_get', 'arguments' => ['trace_id' => self::TRACE, 'format' => 'spans']]);

        Assert::false($result['isError']);
        Assert::same($result['structuredContent']['trace_id'], self::TRACE);
    }

    public function testOldRouteTakesTheIdAndGivesTheText(): void
    {
        $server = new McpServer(self::trap()->get(Tools::class));
        $call = static fn(array $arguments): array => $server->request('tools/call', ['name' => 'get_trace', 'arguments' => $arguments]);

        $text = $call(['id' => self::TRACE, 'max_length' => 100]);
        $spans = $call(['id' => self::TRACE, 'format' => 'spans']);
        $missing = $call(['id' => 'ffff']);

        Assert::string($text['content'][0]['text'])->startsWith('trace ' . self::TRACE)->contains('[Truncated: 100 of ');
        Assert::same($text['_meta'], [McpServer::DEPRECATED => 'renamed to trace_get']);
        Assert::true($spans['isError']);
        Assert::same($spans['content'][0]['text'], 'Unknown argument `format`; `get_trace` takes: `id`, `max_length`.');
        Assert::true($missing['isError']);
    }

    private static function trap(): Trap
    {
        $trap = new Trap();
        $trap->get(TelemetryMapper::class)->map((new JsonTracesDecoder())->decode(
            (string) \file_get_contents(Info::TRAP_ROOT . '/tests/Stub/otlp-traces.json'),
            new \DateTimeImmutable(),
        ));

        return $trap;
    }

    /**
     * A Sentry transaction of 250 ms with a failed HTTP call.
     */
    private static function sentryTrap(): Trap
    {
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(self::envelope([[
            'span_id' => 'bbbbbbbbbbbbbbbb',
            'parent_span_id' => 'aaaaaaaaaaaaaaaa',
            'op' => 'http.client',
            'description' => 'POST http://payments/charge',
            'status' => 'internal_error',
            'start_timestamp' => 1_700_000_000.1,
            'timestamp' => 1_700_000_000.2,
            'data' => ['http.response.status_code' => 502],
        ]], 'POST /checkout'));

        return $trap;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function repeatedQueries(int $count): array
    {
        $spans = [];
        for ($i = 1; $i <= $count; ++$i) {
            $spans[] = [
                'span_id' => \str_repeat((string) $i, 16),
                'parent_span_id' => 'aaaaaaaaaaaaaaaa',
                'op' => 'db.sql.query',
                'description' => "SELECT * FROM products WHERE id = $i",
                'start_timestamp' => 1_700_000_000.0 + $i / 100,
                'timestamp' => 1_700_000_000.0 + $i / 100 + 0.002,
                'data' => $i === 2 ? ['code.filepath' => 'app/Cart.php', 'code.lineno' => 31] : [],
            ];
        }

        return $spans;
    }

    /**
     * @param list<array<string, mixed>> $spans
     */
    private static function envelope(array $spans, string $name = 'GET /cart'): SentryEnvelope
    {
        return new SentryEnvelope([], [new EnvelopeItem(['type' => 'transaction'], [
            'event_id' => 'e1',
            'transaction' => $name,
            'server_name' => 'checkout-api',
            'contexts' => ['trace' => ['trace_id' => self::SENTRY_TRACE, 'span_id' => 'aaaaaaaaaaaaaaaa', 'op' => 'http.server', 'status' => 'ok']],
            'start_timestamp' => 1_700_000_000.0,
            'timestamp' => 1_700_000_000.25,
            'spans' => $spans,
        ])], project: 'shop');
    }
}
