<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Trace;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Exception\RequestFailed;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Connection;
use Buggregator\Trap\Client\Api\Trace\ErrorFrame;
use Buggregator\Trap\Client\Api\Trace\NPlusOneGroup;
use Buggregator\Trap\Client\Api\Trace\RelatedError;
use Buggregator\Trap\Client\Api\Trace\Span;
use Buggregator\Trap\Client\Api\Trace\TraceSummary;
use Buggregator\Trap\Client\Api\Trace\TraceTree;
use Buggregator\Trap\Client\Api\Trace\Transaction;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(TraceTree::class)]
#[Covers(Transaction::class)]
#[Covers(Span::class)]
#[Covers(TraceSummary::class)]
#[Covers(NPlusOneGroup::class)]
#[Covers(RelatedError::class)]
final class TraceTreeTest
{
    public function readsEveryFieldOfTheContract(): void
    {
        $tree = TraceTree::fromArray(self::data());

        Assert::same([$tree->traceId, $tree->durationMs, $tree->relatedLogCount], ['5b8e', 412.5, 4]);
        $root = $tree->transaction;
        Assert::instanceOf($root, Transaction::class);
        Assert::same(
            [$root->id, $root->transactionName, $root->op, $root->status, $root->timestamp, $root->endTimestamp],
            ['tx1', 'POST /checkout', 'http.server', 'ok', 1765102242.0, 1765102242.5],
        );
        Assert::same([$root->durationMs, $root->sources, $root->spanId, $root->source, $root->serviceName, $root->profileUuid], [500.0, ['sentry'], 'root', 'sentry', 'shop', null]);
        Assert::same([$root->isError, $root->parentSpanId, $root->attributes], [false, null, ['http.request.method' => 'POST']]);
        Assert::same(
            [$tree->summary->status, $tree->summary->spanCount, $tree->summary->errorCount, $tree->summary->failedSpans, $tree->summary->exceptions, $tree->summary->errorLogs],
            ['error', 4, 2, 1, 1, 0],
        );
        $db = $tree->spans[0];
        Assert::same(
            [$db->spanId, $db->parentSpanId, $db->op, $db->description, $db->status, $db->startOffsetMs, $db->durationMs, $db->isError],
            ['s1', 'root', 'db.sql.query', 'SELECT * FROM orders WHERE id = ?', 'internal_error', 12.4, 1.9, true],
        );
        Assert::same([$db->source, $db->serviceName, $db->attributes, $db->isTransaction, $db->transactionId, $db->peerType, $db->peerAddress], ['sentry', 'shop', ['db.system' => 'mysql'], false, null, 'db', 'mysql:3306']);
        Assert::same([$tree->spans[2]->isTransaction, $tree->spans[2]->transactionId], [true, 'tx2']);
        $group = $tree->nPlusOne[0];
        Assert::same([$group->transactionId, $group->query, $group->count, $group->totalMs, $group->origin, $group->spanIds], ['tx1', 'SELECT 1', 5, 9.5, null, ['s1', 's2']]);
        $error = $tree->relatedErrors[0];
        Assert::same([$error->uuid, $error->spanId, $error->exceptionType, $error->exceptionValue, $error->timestamp], ['u1', 's1', 'RuntimeException', 'Payment declined', 1765102242.4]);
        Assert::instanceOf($error->frame, ErrorFrame::class);
        Assert::same([$error->frame->file, $error->frame->line, $error->frame->function], ['src/Pay.php', 57, 'Pay::charge']);
        Assert::null($tree->relatedErrors[1]->frame);
        Assert::same([$tree->spansOmitted?->reason, $tree->spansOmitted?->count, $tree->spansOmitted?->limit], ['too_many', 3, 2000]);
    }

    public function findLooksAtTheRootAndTheSpansInAnyCaseWithWildcards(): void
    {
        $tree = TraceTree::fromArray(self::data());

        Assert::same($tree->find(op: 'HTTP.*')?->spanId, 'root');
        Assert::same($tree->find(description: 'post /checkout')?->op, 'http.server');
        Assert::same($tree->find(op: 'db*', serviceName: 'shop')?->spanId, 's1');
        Assert::null($tree->find(op: 'db*', serviceName: 'billing'));
        Assert::same(\count($tree->findAll(serviceName: '*')), 4);
    }

    public function lookupsGiveTheRootAsASpanBuiltFromTheTransaction(): void
    {
        $data = self::data();
        $data['transaction']['status'] = 'unknown_error';
        $data['transaction']['is_error'] = true;
        $data['transaction']['parent_span_id'] = 'remote';

        $root = TraceTree::fromArray($data)->find(op: 'http.server');

        Assert::instanceOf($root, Span::class);
        Assert::same(
            [$root->spanId, $root->parentSpanId, $root->op, $root->description, $root->status, $root->startOffsetMs, $root->durationMs, $root->isError],
            ['root', 'remote', 'http.server', 'POST /checkout', 'unknown_error', 0.0, 500.0, true],
        );
        Assert::same(
            [$root->source, $root->serviceName, $root->attributes, $root->isTransaction, $root->transactionId, $root->peerType, $root->peerAddress],
            ['sentry', 'shop', ['http.request.method' => 'POST'], true, 'tx1', null, null],
        );
    }

    public function rootSpanIsNullWhileTheRootHasNotArrived(): void
    {
        $data = self::data();
        $data['transaction'] = null;

        Assert::null(TraceTree::fromArray($data)->rootSpan());
    }

    public function rootSpanKeepsTheSpansAsSentAndFallsBackToTheTransactionId(): void
    {
        $data = self::data();
        $data['transaction']['span_id'] = null;
        $data['transaction']['timestamp'] = null;
        $data['spans'][0]['parent_span_id'] = 'tx1';

        $tree = TraceTree::fromArray($data);

        Assert::same(\array_map(static fn(Span $s): string => $s->spanId, $tree->spans), ['s1', 's2', 's3']);
        $root = $tree->rootSpan();
        Assert::same($tree->byId('tx1'), $root);
        Assert::same([$root?->transactionId, $root?->startOffsetMs], ['tx1', null]);
        \assert($root instanceof Span);
        Assert::same(\array_map(static fn(Span $s): string => $s->spanId, $tree->children($root)), ['s1']);
    }

    public function rootStoodForByASpanIsLookedAtOnce(): void
    {
        $data = self::data();
        $data['spans'][] = ['span_id' => 'root'] + $data['spans'][1];

        $tree = TraceTree::fromArray($data);

        $all = $tree->findAll(serviceName: '*');
        Assert::count($all, 4);
        Assert::same($tree->rootSpan(), $all[0]);
        Assert::false($all[0]->isTransaction);
        Assert::same([$all[0]->spanId, $all[0]->isTransaction], ['root', false]);
        Assert::same($tree->byId('root'), $all[0]);
    }

    public function byIdFindsSpansAndTheRoot(): void
    {
        $tree = TraceTree::fromArray(self::data());

        Assert::same($tree->byId('s2')?->op, 'cache.get');
        Assert::same($tree->byId('root')?->transactionId, 'tx1');
        Assert::null($tree->byId('nope'));
    }

    public function childrenFollowTheParentSpanId(): void
    {
        $tree = TraceTree::fromArray(self::data());
        $root = $tree->byId('root');
        \assert($root instanceof Span);

        $children = $tree->children($root);

        Assert::same(\array_map(static fn(Span $s): string => $s->spanId, $children), ['s1', 's2']);
        Assert::same(\array_map(static fn(Span $s): string => $s->spanId, $tree->children($tree->spans[1])), ['s3']);
        Assert::same($tree->children($tree->spans[0]), []);
    }

    public function errorsAreTheFailedSpansAndAFailedRoot(): void
    {
        $data = self::data();
        $data['transaction']['is_error'] = true;

        $tree = TraceTree::fromArray($data);

        Assert::same(\array_map(static fn(Span $s): string => $s->spanId, $tree->errors()), ['root', 's1']);
        // The server judges the root: a status the client might read as a failure is not one unless it says so
        $data['transaction']['is_error'] = false;
        $data['transaction']['status'] = 'internal_error';
        Assert::count(TraceTree::fromArray($data)->errors(), 1);
    }

    public function findTakesAField(): never
    {
        $tree = TraceTree::fromArray(self::data());

        Expect::exception(\InvalidArgumentException::class);

        $tree->find();
    }

    public function findRefusesAnEmptyField(): never
    {
        $tree = TraceTree::fromArray(self::data());

        Expect::exception(\InvalidArgumentException::class);

        $tree->find(op: '');
    }

    public function malformedTreeIsAProtocolError(): never
    {
        $data = self::data();
        $data['spans'][0]['is_error'] = 'no';

        Expect::exception(ProtocolError::class)->withMessageContaining('`is_error` of a span');

        TraceTree::fromArray($data);
    }

    public function emptyTraceIdIsAProtocolError(): never
    {
        $data = self::data();
        $data['trace_id'] = '';

        Expect::exception(ProtocolError::class)->withMessageContaining('empty `trace_id`');

        TraceTree::fromArray($data);
    }

    public function treeWithoutOmittedSpansHasNone(): void
    {
        $data = self::data();
        unset($data['spans_omitted']);

        Assert::null(TraceTree::fromArray($data)->spansOmitted);
    }

    public function traceReadsTheTreeAndFindTraceGivesNullForNone(): void
    {
        $transport = new FakeTransport(
            FakeTransport::settings(),
            FakeTransport::json(self::data()),
            FakeTransport::error(404, 'No trace nope.', 'not_found'),
        );
        $api = Api::create(transport: $transport);

        $tree = $api->trace('5b8e');
        $none = $api->findTrace('nope', maxSpans: 5);

        Assert::same($tree->traceId, '5b8e');
        Assert::null($none);
        Assert::same($transport->calls(), [
            ['method' => 'GET', 'path' => '/api/traces/5b8e/spans', 'query' => ['max_spans' => '2000'], 'body' => null],
            ['method' => 'GET', 'path' => '/api/traces/nope/spans', 'query' => ['max_spans' => '5'], 'body' => null],
        ]);
    }

    public function traceOfLettersDigitsUnderscoresAndDashesIsRead(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::json(self::data()));

        Api::create(transport: $transport)->trace('Ab_9-z');

        Assert::same($transport->requests[1]->url, 'http://127.0.0.1:8000/api/traces/Ab_9-z/spans?max_spans=2000');
    }

    #[DataSet(['a/b c?'], 'slash, space and question mark')]
    #[DataSet(['a#b'], 'hash')]
    #[DataSet(['.ab'], 'text before')]
    #[DataSet(['ab.'], 'text after')]
    public function traceOfAnIdOtherThanWordCharactersIsNotFoundWithoutARequest(string $traceId): void
    {
        $transport = new FakeTransport();
        $caller = new Caller(new Connection('http://127.0.0.1:8000', $transport), 5.0);

        try {
            TraceTree::get($caller, $traceId, 'shop', 7);
            Assert::fail('No exception.');
        } catch (NotFound $e) {
            Assert::same(
                [$e->method, $e->path, $e->parameters, $e->kind, $e->status],
                ['GET', '/api/traces/' . \rawurlencode($traceId) . '/spans', [], NotFound::NOT_FOUND, 404],
            );
            Assert::same(
                $e->getMessage(),
                "No trace of the ID `{$traceId}`: the ID of a trace is letters, digits, `_` and `-`.",
            );
        }
        Assert::same($transport->requests, []);
    }

    public function traceOfAnIdOtherThanWordCharactersIsNoneToFind(): void
    {
        $transport = new FakeTransport();

        Assert::null(Api::create(transport: $transport)->findTrace('a/b c?'));
        Assert::same($transport->requests, []);
    }

    public function getSendsTheProject(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::json(self::data()));
        $caller = new Caller(new Connection('http://127.0.0.1:8000', $transport), 5.0);

        TraceTree::get($caller, '5b8e', 'shop', 7);

        Assert::same($transport->calls()[0]['query'], ['max_spans' => '7', 'project' => 'shop']);
    }

    public function pathTakesTheTraceIdAsItIs(): void
    {
        Assert::same(TraceTree::path('Ab_9-z', '/text'), '/api/traces/Ab_9-z/text');
    }

    #[DataSet(["abc\n"], 'line break after')]
    #[DataSet(['a/b c'], 'slash and space')]
    public function pathOfAnIdOtherThanWordCharactersIsNotFound(string $traceId): never
    {
        Expect::exception(NotFound::class)->withMessageContaining("No trace of the ID `{$traceId}`");

        TraceTree::path($traceId, '/text');
    }

    public function traceOfUnknownIdIsNotFound(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::error(404, 'No trace nope.', 'not_found'));

        try {
            Api::create(transport: $transport)->trace('nope');
            Assert::fail('No exception.');
        } catch (NotFound $e) {
            Assert::same([$e->method, $e->path, $e->parameters], ['GET', '/api/traces/nope/spans', ['max_spans' => 2000]]);
            Assert::same($e->getMessage(), '`GET /api/traces/nope/spans` failed: No trace nope.');
        }
    }

    public function traceFailureOtherThanNotFoundReachesFindTrace(): never
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::error(500, 'Broken.', 'internal'));

        Expect::exception(RequestFailed::class)->withMessageContaining('Broken.');

        Api::create(transport: $transport)->findTrace('a');
    }

    #[DataSet([0])]
    #[DataSet([2001])]
    public function traceRefusesMoreSpansThanTheServerGives(int $maxSpans): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`maxSpans` takes 1 to 2000');

        Api::create(transport: new FakeTransport())->trace('a', $maxSpans);
    }

    public function traceRefusesAnEmptyId(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('traceId');

        Api::create(transport: new FakeTransport())->trace('');
    }

    /**
     * A root transaction `tx1` with the span ID `root`; a failed query and a cache call under it, and a transaction
     * of another service under the cache call.
     *
     * @return array<string, mixed>
     */
    private static function data(): array
    {
        $span = static fn(string $id, ?string $parent, string $op, string $description, bool $error = false): array => [
            'span_id' => $id,
            'parent_span_id' => $parent,
            'op' => $op,
            'description' => $description,
            'status' => $error ? 'internal_error' : 'ok',
            'start_offset_ms' => 12.4,
            'duration_ms' => 1.9,
            'is_error' => $error,
            'source' => 'sentry',
            'service_name' => 'shop',
            'peer_type' => 'db',
            'peer_address' => 'mysql:3306',
            'attributes' => ['db.system' => 'mysql'],
        ];

        return [
            'trace_id' => '5b8e',
            'duration_ms' => 412.5,
            'transaction' => [
                'id' => 'tx1',
                'transaction_name' => 'POST /checkout',
                'op' => 'http.server',
                'status' => 'ok',
                'timestamp' => 1765102242,
                'end_timestamp' => 1765102242.5,
                'duration_ms' => 500,
                'sources' => ['sentry'],
                'span_id' => 'root',
                'source' => 'sentry',
                'service_name' => 'shop',
                'profile_uuid' => null,
                'is_error' => false,
                'parent_span_id' => null,
                'attributes' => ['http.request.method' => 'POST'],
            ],
            'summary' => ['status' => 'error', 'span_count' => 4, 'error_count' => 2, 'failed_spans' => 1, 'exceptions' => 1, 'error_logs' => 0],
            'spans' => [
                $span('s1', 'root', 'db.sql.query', 'SELECT * FROM orders WHERE id = ?', true),
                $span('s2', 'root', 'cache.get', 'orders:42'),
                ['is_transaction' => true, 'transaction_id' => 'tx2'] + $span('s3', 's2', 'http.server', 'GET /stock'),
            ],
            'n_plus_one' => [
                ['transaction_id' => 'tx1', 'query' => 'SELECT 1', 'count' => 5, 'total_ms' => 9.5, 'origin' => null, 'span_ids' => ['s1', 's2']],
            ],
            'related_errors' => [
                [
                    'uuid' => 'u1',
                    'span_id' => 's1',
                    'exception_type' => 'RuntimeException',
                    'exception_value' => 'Payment declined',
                    'frame' => ['file' => 'src/Pay.php', 'line' => 57, 'function' => 'Pay::charge'],
                    'timestamp' => 1765102242.4,
                ],
                ['uuid' => 'u2', 'span_id' => null, 'exception_type' => null, 'exception_value' => null, 'frame' => null, 'timestamp' => null],
            ],
            'related_log_count' => 4,
            'spans_omitted' => ['reason' => 'too_many', 'count' => 3, 'limit' => 2000],
        ];
    }
}
