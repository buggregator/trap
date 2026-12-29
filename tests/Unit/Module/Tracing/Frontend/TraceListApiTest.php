<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Tracing\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Answer;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Tracing\Frontend\TraceListApi;
use Buggregator\Trap\Module\Tracing\Mcp\ListTraces;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Nyholm\Psr7\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(TraceListApi::class)]
#[Covers(Streams::class)]
#[Covers(ListTraces::class)]
#[Test]
final class TraceListApiTest
{
    private const START = 1_700_000_000.0;

    public function testListsTheRowsOfTracesListTracesWithoutARootIncluded(): void
    {
        $trap = self::trap();

        $answer = self::find($trap, '');

        Assert::same(\array_column($answer['data'], 'trace_id'), [self::id('a'), self::id('b'), self::id('c')]);
        Assert::same($answer['data'], $trap->get(ListTraces::class)->call([])['traces']);
        Assert::null($answer['data'][2]['transaction_id']);
        Assert::false($answer['meta']['has_more']);
    }

    #[DataSet(['has_errors=true', ['has_errors' => true]])]
    #[DataSet(['has_errors=0', ['has_errors' => false]])]
    #[DataSet(['has_root=true', ['has_root' => true]])]
    #[DataSet(['limit=1', ['limit' => 1]], 'the least limit')]
    #[DataSet(['project=billing&project=default', ['project' => ['billing', 'default']]], 'a list of projects')]
    #[DataSet(['project=billing', ['project' => 'billing']])]
    #[DataSet(['trace_id=' . 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB', ['trace_id' => 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB']], 'a trace ID in any case')]
    #[DataSet(['name=GET%20/orders*', ['name' => 'GET /orders*']], 'a name with a wildcard')]
    #[DataSet(['service=SHOP', ['service' => 'SHOP']], 'a service in any case')]
    #[DataSet(['min_spans=2', ['min_spans' => 2]])]
    #[DataSet(['min_duration_ms=1500', ['min_duration_ms' => 1500.0]])]
    #[DataSet(['name=123', ['name' => '123']], 'digits of a string')]
    #[DataSet(['order=oldest&limit=100', []], 'the defaults spelled out')]
    #[DataSet(['has_root=false', ['has_root' => false]])]
    #[DataSet(['has_root=1', ['has_root' => true]])]
    #[DataSet(['source=otel', ['source' => 'otel']])]
    #[DataSet(['spans=%7B%22op%22%3A%22db*%22%7D', ['spans' => ['op' => 'db*']]], 'span conditions as JSON')]
    #[DataSet(['search=SELECT', ['search' => 'SELECT']])]
    #[DataSet(['search=SEL.CT&regex=true', ['search' => 'SEL.CT', 'regex' => true]])]
    #[DataSet(['from=1700000000.5', ['from' => 1_700_000_000.5]], 'a timestamp')]
    #[DataSet(['to=5m', ['to' => '5m']], 'a duration')]
    public function testTakesTheFilterOfTracesList(string $query, array $arguments): void
    {
        $trap = self::trap();

        Assert::same(
            \array_column(self::find($trap, $query)['data'], 'trace_id'),
            \array_column($trap->get(ListTraces::class)->call($arguments)['traces'], 'trace_id'),
        );
    }

    #[DataSet(['owner=me', 'owner: unknown parameter'])]
    #[DataSet(['name=', 'name: empty'])]
    #[DataSet(['name=a&name=b', 'name: given more than once'])]
    #[DataSet(['has_errors=yes', 'has_errors: true or false'])]
    #[DataSet(['spans=op', 'spans: a JSON object or list'])]
    #[DataSet(['spans=1', 'spans: a JSON object or list'])]
    #[DataSet(['spans=%7B%22colour%22%3A1%7D', 'Unknown field `colour`'])]
    #[DataSet(['min_spans=99999999999999999999', '`min_spans`'], 'a number above an int')]
    #[DataSet(['min_spans=9999999999999999999', '`min_spans`'], '19 digits above an int')]
    #[DataSet(['limit=0', 'limit: a number from 1 to 100'])]
    #[DataSet(['limit=ten', 'limit: a number from 1 to 100'])]
    #[DataSet(['limit=101', 'limit: a number from 1 to 100'])]
    #[DataSet(['order=random', 'order: oldest or newest'])]
    #[DataSet(['since=soon', 'since: not a cursor or a time'])]
    #[DataSet(['search=(&regex=true', '`search`'])]
    public function testRefusesWhatItCannotRead(string $query, string $message): void
    {
        $answer = self::trap()->get(TraceListApi::class)->find(new ServerRequest('GET', "/api/traces/find?{$query}"));

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 400);
        Assert::string($answer->message)->contains($message);
    }

    public function testReadsFromTheFirstTraceWithoutACursorOrByTime(): void
    {
        $trap = new Trap();
        self::add($trap, 'a', 'shop');
        self::add($trap, 'b', 'shop');

        Assert::same(\array_column(self::find($trap, 'limit=1')['data'], 'trace_id'), [self::id('a')]);
        Assert::same(\array_column(self::find($trap, 'limit=1&since=1000000000')['data'], 'trace_id'), [self::id('a')]);
        Assert::same(\array_column(self::find($trap, 'limit=1&order=newest')['data'], 'trace_id'), [self::id('b')]);
        Assert::instanceOf($trap->get(TraceListApi::class)->find(), Answer::class);
    }

    public function testRegularExpressionThatFailsOnATraceIs400(): void
    {
        $trap = new Trap();
        $batch = new Batch('default');
        $batch->transactions[] = self::transaction('a', 'default', \str_repeat('a', 40) . 'b', 1.0);
        $trap->get(TelemetryStore::class)->add($batch);
        $api = $trap->get(TraceListApi::class);
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');
        try {
            $list = $api->find(new ServerRequest('GET', '/api/traces/find?regex=true&search=(a%2B)%2B$'));
            $wait = $api->wait(new ServerRequest('GET', '/api/traces/find/wait?regex=true&search=(a%2B)%2B$&since=1000000000'));
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }

        Assert::same([$list->httpCode(), $wait->httpCode()], [400, 400]);
        Assert::same([$list->jsonSerialize()['kind'], $wait->jsonSerialize()['kind']], ['limit_exceeded', 'limit_exceeded']);
    }

    public function testReadsPageByPageAfterACursor(): void
    {
        $trap = self::trap();
        $cursor = $trap->get(Streams::class)->cursor()->encode();
        self::add($trap, 'd', 'shop');
        self::add($trap, 'e', 'shop');
        self::add($trap, 'f', 'shop');

        $first = self::find($trap, 'limit=2&since=' . \rawurlencode($cursor));
        $second = self::find($trap, 'limit=2&since=' . \rawurlencode($first['meta']['cursor']));

        Assert::same(\array_column($first['data'], 'trace_id'), [self::id('d'), self::id('e')]);
        Assert::true($first['meta']['has_more']);
        Assert::same(\array_column($second['data'], 'trace_id'), [self::id('f')]);
        Assert::false($second['meta']['has_more']);
        Assert::same(\array_column(self::find($trap, 'limit=2&order=newest')['data'], 'trace_id'), [self::id('f'), self::id('e')]);
    }

    public function testCursorOfAnotherProcessTakesTheTracesChangedAtItsTimeOrLater(): void
    {
        $now = self::START;
        $trap = self::trap(static function () use (&$now): float {
            return $now;
        });
        $now += 60.0;
        self::add($trap, 'd', 'shop');

        $answer = self::find($trap, 'since=' . \rawurlencode((new Cursor(self::START + 30.0, 'ffffffff', 0, 0, 0))->encode()));

        Assert::same(\array_column($answer['data'], 'trace_id'), [self::id('d')]);
    }

    public function testWaitsForTheTracesThatChangeFromNow(): void
    {
        $trap = self::trap();
        $api = $trap->get(TraceListApi::class);
        $fiber = new \Fiber(static fn(): Answer|Error => $api->wait(new ServerRequest('GET', '/api/traces/find/wait?project=shop&count=2')));
        $fiber->start();
        self::add($trap, 'd', 'shop');
        $fiber->resume();
        Assert::true($fiber->isSuspended());

        self::add($trap, 'e', 'billing');
        self::add($trap, 'f', 'shop');
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        $answer = $fiber->getReturn();
        Assert::instanceOf($answer, Answer::class);
        Assert::same(\array_column($answer->body['data'], 'trace_id'), [self::id('d'), self::id('f')]);
        Assert::false($answer->body['meta']['has_more']);
        // Read on from its cursor: nothing again, nothing missed
        self::add($trap, 'g', 'shop');
        $next = self::find($trap, 'project=shop&since=' . \rawurlencode($answer->body['meta']['cursor']));
        Assert::same(\array_column($next['data'], 'trace_id'), [self::id('g')]);
    }

    public function testWaitOutOfTimeInAFiberAnswersWithTheTracesThatCame(): void
    {
        $trap = self::trap();
        $api = $trap->get(TraceListApi::class);
        $fiber = new \Fiber(static fn(): Answer|Error => $api->wait(new ServerRequest('GET', '/api/traces/find/wait?project=shop&count=2&timeout=200ms')));
        $fiber->start();
        self::add($trap, 'd', 'billing');
        self::add($trap, 'e', 'shop');
        $fiber->resume();
        \usleep(250_000);
        self::add($trap, 'f', 'billing');
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        $answer = $fiber->getReturn();
        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 408);
        Assert::same(\array_column($answer->jsonSerialize()['data'], 'trace_id'), [self::id('e')]);
        Assert::false($answer->jsonSerialize()['meta']['has_more']);
    }

    public function testWaitEndsWhenTheClientIsGone(): void
    {
        $trap = self::trap();
        $api = $trap->get(TraceListApi::class);
        $request = (new ServerRequest('GET', '/api/traces/find/wait?count=2'))
            ->withAttribute(Middleware::DISCONNECTED, static fn(): bool => true);
        $fiber = new \Fiber(static fn(): Answer|Error => $api->wait($request));
        $fiber->start();

        Assert::true($fiber->isTerminated());
        Assert::same($fiber->getReturn()->httpCode(), 408);
        Assert::same($api->wait()->httpCode(), 408);
    }

    public function testWaitAfterACursorTakesTheStoredTracesAndTellsWhatIsLeft(): void
    {
        $trap = self::trap();

        $answer = $trap->get(TraceListApi::class)->wait(new ServerRequest('GET', '/api/traces/find/wait?since=' . \rawurlencode('2001-01-01T00:00:00Z')));

        Assert::instanceOf($answer, Answer::class);
        Assert::same(\array_column($answer->body['data'], 'trace_id'), [self::id('a')]);
        Assert::true($answer->body['meta']['has_more']);
    }

    public function testWaitOutOfTimeAnswers408WithTheTracesThatCame(): void
    {
        $trap = self::trap();
        $api = $trap->get(TraceListApi::class);

        $answer = $api->wait(new ServerRequest('GET', '/api/traces/find/wait?count=2&timeout=1ms&since=' . \rawurlencode($trap->get(Streams::class)->cursor()->encode())));
        self::add($trap, 'd', 'shop');
        $late = $api->wait(new ServerRequest('GET', '/api/traces/find/wait?count=2&has_errors=maybe'));

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 408);
        Assert::same(\array_diff_key($answer->jsonSerialize(), ['meta' => true]), [
            'message' => 'timeout: 0 of 2 matching traces after 0.001s',
            'code' => 408,
            'kind' => 'timeout',
            'data' => [],
        ]);
        Assert::instanceOf($late, Error::class);
        Assert::same($late->httpCode(), 400);
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{cursor: string, has_more: bool}}
     */
    private static function find(Trap $trap, string $query): array
    {
        $answer = $trap->get(TraceListApi::class)->find(new ServerRequest('GET', "/api/traces/find?{$query}"));
        Assert::instanceOf($answer, Answer::class);

        /** @var array{data: list<array<string, mixed>>, meta: array{cursor: string, has_more: bool}} */
        return $answer->body;
    }

    /**
     * Trace `a` of the projects shop and billing with a failed query, trace `b` of shop, and trace `c` of spans only.
     *
     * @param (\Closure(): float)|null $clock
     */
    private static function trap(?\Closure $clock = null): Trap
    {
        $trap = new Trap();
        $clock === null or $trap->container->set(new TelemetryStore(clock: $clock));

        $a = new Batch('shop');
        $a->transactions[] = self::transaction('a', 'shop', 'GET /orders/42', 2.0);
        $a->spans[] = new Span('billing', self::id('a'), 'sa', 'ra', null, 'db.query', 'SELECT 1', 'internal_error', self::START, self::START + 1.0, Source::Sentry, 'billing');
        $trap->get(TelemetryStore::class)->add($a);
        self::add($trap, 'b', 'shop');
        $c = new Batch('default');
        $c->spans[] = new Span('default', self::id('c'), 'sc', 'gone', null, 'queue', 'job', 'ok', self::START, self::START + 0.5, Source::Otel, 'worker');
        $trap->get(TelemetryStore::class)->add($c);

        return $trap;
    }

    /**
     * @param non-empty-string $project
     */
    private static function add(Trap $trap, string $trace, string $project): void
    {
        $batch = new Batch($project);
        $batch->transactions[] = self::transaction($trace, $project, 'GET /', 1.0);
        $trap->get(TelemetryStore::class)->add($batch);
    }

    /**
     * @param non-empty-string $project
     */
    private static function transaction(string $trace, string $project, string $name, float $seconds): Transaction
    {
        return new Transaction("t{$trace}", $project, self::id($trace), "r{$trace}", null, $name, 'http.server', 'ok', self::START, self::START + $seconds, Source::Otel, $project);
    }

    /**
     * @return non-empty-string
     */
    private static function id(string $char): string
    {
        return \str_repeat($char, 32);
    }
}
