<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Log;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Exception\InvalidArgument;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Exception\WaitTimeout;
use Buggregator\Trap\Client\Api\Internal\Transport\Request;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Client\Api\Log\LogLine;
use Buggregator\Trap\Client\Api\Log\LogPage;
use Buggregator\Trap\Client\Api\Log\LogQuery;
use Buggregator\Trap\Client\Api\Mark;
use Buggregator\Trap\Client\Api\WaitResult;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(LogQuery::class)]
#[Covers(LogLine::class)]
#[Covers(LogPage::class)]
final class LogQueryTest
{
    private FakeTransport $transport;

    /**
     * @return iterable<string, array{\Closure(LogQuery): mixed}>
     */
    public static function provideRefusedFilters(): iterable
    {
        yield 'empty since' => [static fn(LogQuery $q): LogQuery => $q->since('')];
        yield 'no source' => [static fn(LogQuery $q): LogQuery => $q->source()];
        yield 'unknown source' => [static fn(LogQuery $q): LogQuery => $q->source('monolog', 'syslog')];
        yield 'comma list of sources' => [static fn(LogQuery $q): LogQuery => $q->source('monolog,sentry')];
        yield 'comma list of levels' => [static fn(LogQuery $q): LogQuery => $q->level('error,fatal')];
        yield 'unknown level' => [static fn(LogQuery $q): LogQuery => $q->level('warning')];
        yield 'empty level' => [static fn(LogQuery $q): LogQuery => $q->level('')];
        yield 'empty channel' => [static fn(LogQuery $q): LogQuery => $q->channel('')];
        yield 'channel of spaces' => [static fn(LogQuery $q): LogQuery => $q->channel('  ')];
        yield 'service of spaces' => [static fn(LogQuery $q): LogQuery => $q->service(' ')];
        yield 'empty trace ID' => [static fn(LogQuery $q): LogQuery => $q->traceId('')];
        yield 'empty span ID' => [static fn(LogQuery $q): LogQuery => $q->spanId('')];
        yield 'no project' => [static fn(LogQuery $q): LogQuery => $q->project()];
        yield 'empty pattern' => [static fn(LogQuery $q): LogQuery => $q->match('')];
        yield 'limit 0' => [static fn(LogQuery $q): LogQuery => $q->limit(0)];
        yield 'limit 201' => [static fn(LogQuery $q): LogQuery => $q->limit(201)];
    }

    /**
     * @return iterable<string, array{\Closure(LogQuery): mixed}>
     */
    public static function provideRefusedTerminals(): iterable
    {
        yield 'all newest' => [static fn(LogQuery $q): array => $q->newest()->all()];
        yield 'first newest' => [static fn(LogQuery $q): ?LogLine => $q->newest()->first()];
        yield 'first limit' => [static fn(LogQuery $q): ?LogLine => $q->limit(3)->first()];
        yield 'wait newest' => [static fn(LogQuery $q): WaitResult => $q->newest()->wait()];
        yield 'wait limit' => [static fn(LogQuery $q): WaitResult => $q->limit(3)->wait()];
        yield 'waitFor newest' => [static fn(LogQuery $q): array => $q->newest()->waitFor()];
        yield 'waitFor limit' => [static fn(LogQuery $q): array => $q->limit(3)->waitFor()];
    }

    /**
     * @return iterable<string, array{\Closure(LogQuery): mixed}>
     */
    public static function provideRepeatedConditions(): iterable
    {
        yield 'source' => [static fn(LogQuery $q): LogQuery => $q->source('otel')->source('sentry')];
        yield 'level' => [static fn(LogQuery $q): LogQuery => $q->level('error')->level('info')];
        yield 'channel' => [static fn(LogQuery $q): LogQuery => $q->channel('a')->channel('b')];
        yield 'trace ID' => [static fn(LogQuery $q): LogQuery => $q->traceId('a')->traceId('b')];
        yield 'search after match' => [static fn(LogQuery $q): LogQuery => $q->match('a')->search('b')];
        yield 'to' => [static fn(LogQuery $q): LogQuery => $q->to('5m')->to(1.0)];
    }

    public function pageSendsTheWholeQueryAndReadsTheTotal(): void
    {
        $api = $this->client(self::logs([self::line('l1')], 'l.1:2', hasMore: true, total: 7));

        $page = $api->logs()
            ->since(new Mark('e.1:0', 't.1:0', 'l.1:1'))
            ->source('Monolog', 'otel')
            ->level('ERROR', 'fatal')
            ->channel('app')
            ->service('shop')
            ->traceId('5B8E')
            ->spanId('s1')
            ->project('shop', 'blog')
            ->match('declin(ed|e)')
            ->from(1765102242.0)
            ->newest()
            ->limit(200)
            ->page();

        $call = $this->transport->calls()[0];
        Assert::same([$call['method'], $call['path'], $call['body']], ['GET', '/api/logs', null]);
        Assert::same(self::sorted($call['query']), self::sorted([
            'source' => 'monolog,otel',
            'level' => 'error,fatal',
            'channel' => 'app',
            'service' => 'shop',
            'trace_id' => '5B8E',
            'span_id' => 's1',
            'project' => ['shop', 'blog'],
            'match' => 'declin(ed|e)',
            'from' => '1765102242',
            'since' => 'l.1:1',
            'limit' => '200',
        ]));
        Assert::same([$page->cursor, $page->hasMore, $page->total], ['l.1:2', true, 7]);
        $line = $page->items[0];
        Assert::same(
            [$line->source, $line->id, $line->level, $line->levelName, $line->body, $line->channel, $line->serviceName],
            ['monolog', 'l1', 'error', 'ERROR', 'Payment declined', 'app', null],
        );
        Assert::same(
            [$line->traceId, $line->spanId, $line->timestamp, $line->project, $line->attributes],
            ['5b8e', null, 1765102242.5, 'default', ['context' => ['order' => 42], 'extra' => []]],
        );
        Assert::false(\array_key_exists('client', $line->__debugInfo()));
    }

    public function pageIsOldestFirstWithoutALimitOfItsOwn(): void
    {
        $api = $this->client(self::logs([], 'l.1:0'));

        $api->logs()->level('error')->project('shop')->search('payment declined')->page();

        Assert::same($this->transport->calls()[0]['query'], [
            'level' => 'error',
            'project' => 'shop',
            'search' => 'payment declined',
            'order' => 'oldest',
        ]);
    }

    public function timeOfALineIsItsTimestamp(): void
    {
        $api = $this->client(self::logs([
            ['time' => 1765102242] + self::line('whole'),
            ['time' => null] + self::line('none'),
        ], 'l.1:2'));

        [$whole, $none] = $api->logs()->page()->items;

        Assert::same($whole->timestamp, 1765102242.0);
        Assert::null($none->timestamp);
    }

    public function timeOfAnotherTypeIsAProtocolError(): never
    {
        $api = $this->client(self::logs([['time' => '2025-12-07T10:10:42Z'] + self::line('a')], 'l.1:1'));

        Expect::exception(ProtocolError::class)->withMessageContaining('`time`');

        $api->logs()->page();
    }

    #[DataProvider('provideRepeatedConditions')]
    public function conditionGivenAgainIsRefused(\Closure $build): never
    {
        $query = Api::create(transport: new FakeTransport())->logs();

        Expect::exception(\LogicException::class)->withMessageContaining('already');

        $build($query);
    }

    #[DataProvider('provideRefusedFilters')]
    public function builderRefusesWhatTheServerWould(\Closure $build): never
    {
        $query = Api::create(transport: new FakeTransport())->logs();

        Expect::exception(\InvalidArgumentException::class);

        $build($query);
    }

    #[DataProvider('provideRefusedTerminals')]
    public function terminalRefusesStateItCantSend(\Closure $run): never
    {
        $query = Api::create(transport: new FakeTransport())->logs();

        Expect::exception(\LogicException::class)->withMessageContaining('logs()->');

        $run($query);
    }

    public function pageWithoutTotalIsAProtocolError(): never
    {
        $api = $this->client(FakeTransport::page([], 'l.1:0'));

        Expect::exception(ProtocolError::class)->withMessageContaining('`total`');

        $api->logs()->page();
    }

    public function refusedQueryIsAnInvalidArgument(): never
    {
        $api = $this->client(FakeTransport::error(400, 'Invalid regex.', 'invalid_argument'));

        Expect::exception(InvalidArgument::class)->withMessageContaining('`GET /api/logs` failed: Invalid regex.');

        $api->logs()->match('(')->page();
    }

    public function allAndFirstGoOnThroughPagesInTheOrderTheLinesCame(): void
    {
        $api = $this->client(
            self::logs([self::line('a')], 'l.1:1', hasMore: true),
            self::logs([self::line('b'), self::line('a')], 'l.1:2'),
            self::logs([], 'l.1:3', hasMore: true),
            self::logs([self::line('c')], 'l.1:4'),
        );

        $all = $api->logs()->level('error')->all();
        $first = $api->logs()->first();

        Assert::same(\array_map(static fn(LogLine $l): string => $l->id, $all), ['a', 'b']);
        Assert::same($first?->id, 'c');
        $queries = \array_column($this->transport->calls(), 'query');
        Assert::same(\array_map(static fn(array $q): ?string => $q['since'] ?? null, $queries), [null, 'l.1:1', null, 'l.1:3']);
        Assert::same(\array_map(static fn(array $q): ?string => $q['limit'] ?? null, $queries), [null, null, '1', '1']);
        Assert::same(\array_column($queries, 'order'), ['oldest', 'oldest', 'oldest', 'oldest']);
    }

    public function waitTakesUpTo100LinesAsMillisecondsOfTheRouteOfTheWait(): void
    {
        $api = $this->client(FakeTransport::page([self::line('a')], 'l.1:2', hasMore: true));

        $result = $api->logs()->since('l.1:0')->level('error', 'fatal')->wait(count: 100, timeout: 1.5);

        Assert::same(
            [$result->items[0]->id, $result->cursor, $result->hasMore, $result->timedOut],
            ['a', 'l.1:2', true, false],
        );
        $call = $this->transport->calls()[0];
        Assert::same([$call['method'], $call['path']], ['GET', '/api/logs/wait']);
        Assert::same(self::sorted($call['query']), self::sorted([
            'level' => 'error,fatal',
            'since' => 'l.1:0',
            'count' => '100',
            'timeout' => '1500ms',
            'order' => 'oldest',
        ]));
    }

    public function waitThatRanOutGivesTheLinesThatCame(): void
    {
        $api = $this->client(FakeTransport::timedOut([self::line('a')], 'l.1:2'));

        $result = $api->logs()->since('l.1:0')->wait(count: 2, timeout: 1);

        Assert::same(
            [\count($result->items), $result->items[0]->id, $result->cursor, $result->hasMore, $result->timedOut],
            [1, 'a', 'l.1:2', false, true],
        );
    }

    public function waitOfAMomentAsksForOneMillisecond(): void
    {
        $api = $this->client(FakeTransport::page([], 'l.1:0'));

        $api->logs()->since('l.1:0')->wait(timeout: 0.0001);

        Assert::same($this->transport->calls()[0]['query']['timeout'], '1ms');
    }

    public function waitWithoutSinceTakesTheCursorOfNowFirst(): void
    {
        $api = $this->client(FakeTransport::json(['cursor' => 'l.1:5']), FakeTransport::page([], 'l.1:5'));

        $api->logs()->wait(timeout: 1);

        [$mark, $wait] = $this->transport->calls();
        Assert::same([$mark['method'], $mark['path'], $mark['query']], ['GET', '/api/events/cursor', []]);
        Assert::same($wait['query']['since'], 'l.1:5');
    }

    public function waitOfNoTimeReadsTheList(): void
    {
        $api = $this->client(
            self::logs([self::line('a')], 'l.1:1', hasMore: true, total: 4),
            self::logs([self::line('b'), self::line('c')], 'l.1:3', total: 2),
        );

        $short = $api->logs()->since('l.1:0')->level('error')->wait(count: 2, timeout: 0);
        $full = $api->logs()->since('l.1:1')->wait(count: 2, timeout: 0);

        Assert::same([$short->cursor, $short->hasMore, $short->timedOut], ['l.1:1', true, true]);
        Assert::same([\count($full->items), $full->timedOut], [2, false]);
        $call = $this->transport->calls()[0];
        Assert::same([$call['method'], $call['path']], ['GET', '/api/logs']);
        Assert::same(self::sorted($call['query']), self::sorted([
            'limit' => '2',
            'level' => 'error',
            'since' => 'l.1:0',
            'order' => 'oldest',
        ]));
    }

    public function waitRefusesMoreThan100Lines(): never
    {
        $query = Api::create(transport: new FakeTransport())->logs()->since('l.1:0');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`count`');

        $query->wait(count: 101);
    }

    public function waitForAsksForUpTo100LinesACall(): void
    {
        $lines = static fn(int $from, int $to): array => \array_map(static fn(int $i): array => self::line("l{$i}"), \range($from, $to));
        $api = $this->client(
            FakeTransport::json(['cursor' => 'l.1:0']),
            FakeTransport::page($lines(1, 100), 'l.1:100'),
            FakeTransport::page($lines(101, 150), 'l.1:150'),
        );

        $found = $api->logs()->waitFor(count: 150, timeout: 10);

        Assert::count($found, 150);
        [$mark, $first, $second] = $this->transport->calls();
        Assert::same($mark['path'], '/api/events/cursor');
        Assert::same([$first['path'], $first['query']['since'], $first['query']['count']], ['/api/logs/wait', 'l.1:0', '100']);
        Assert::same([$second['path'], $second['query']['since'], $second['query']['count']], ['/api/logs/wait', 'l.1:100', '50']);
    }

    public function waitForTimesOutWithTheLinesThatCame(): void
    {
        $api = $this->client(self::logs([self::line('a', 'warn')], 'l.1:2'));

        try {
            $api->logs()->since('l.1:0')->traceId('t1')->waitFor(
                timeout: 0,
                until: static fn(LogLine $l): bool => $l->level === 'error',
            );
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::same($waitTimeout->matched, []);
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0 s for 1 log lines matching {"trace_id":"t1"} since the cursor l.1:0: 0 matched, 1 turned down by `until`.')
                ->endsWith("Turned down by `until`:\n  - warn a: Payment declined");
        }

        $call = $this->transport->calls()[0];
        Assert::same([$call['path'], $call['query']['limit'], $call['query']['trace_id']], ['/api/logs', '100', 't1']);
    }

    public function waitForTimeoutCutsALongLine(): void
    {
        $api = $this->client(self::logs([['body' => \str_repeat('é', 300)] + self::line('a')], 'l.1:2'));

        try {
            $api->logs()->since('l.1:0')->waitFor(timeout: 0, until: static fn(): bool => false);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->getMessage())
                ->endsWith("\n  - error a: " . \str_repeat('é', 200 - \strlen('error a: ')) . '…');
        }
    }

    public function eventOfAMonologLineIsReadByItsId(): void
    {
        $api = $this->client(
            self::logs([self::line('e1'), self::line('s1', source: 'sentry')], 'l.1:2'),
            FakeTransport::json([
                'uuid' => 'e1',
                'type' => 'monolog',
                'project' => 'default',
                'timestamp' => 1765102242.5,
                'is_pinned' => false,
                'summary' => 'Payment declined',
                'fields' => [],
                'payload' => [],
            ]),
            FakeTransport::error(404, 'No event e1.', 'not_found'),
        );
        [$monolog, $sentry] = $api->logs()->page()->items;

        $event = $monolog->event();
        $gone = $monolog->event();

        Assert::instanceOf($event, Event::class);
        Assert::same($event->summary, 'Payment declined');
        Assert::null($gone);
        Assert::null($sentry->event());
        Assert::same($this->transport->calls()[1], ['method' => 'GET', 'path' => '/api/event/e1/payload', 'query' => [], 'body' => null]);
        Assert::count($this->transport->calls(), 3);
    }

    public function monologLineOfAnIdThatIsNoUuidHasNoEvent(): void
    {
        $api = $this->client(self::logs([self::line('L1')], 'l.1:1'));
        [$monolog] = $api->logs()->page()->items;

        Assert::null($monolog->event());
        Assert::count($this->transport->calls(), 1);
    }

    /**
     * @param array<string, string|list<string>> $query
     *
     * @return array<string, string|list<string>>
     */
    private static function sorted(array $query): array
    {
        \ksort($query);

        return $query;
    }

    /**
     * A line as `GET /api/logs` gives it: Trap's own `time` beside the server's `timestamp` string.
     *
     * @return array<string, mixed>
     */
    private static function line(string $id, string $level = 'error', string $source = 'monolog'): array
    {
        return [
            'source' => $source,
            'id' => $id,
            'level' => $level,
            'level_name' => \strtoupper($level),
            'body' => 'Payment declined',
            'channel' => $source === 'monolog' ? 'app' : null,
            'service_name' => null,
            'trace_id' => '5b8e',
            'span_id' => null,
            'timestamp' => '2025-12-07T10:10:42.500000Z',
            'time' => 1765102242.5,
            'project' => 'default',
            'attributes' => ['context' => ['order' => 42], 'extra' => []],
        ];
    }

    /**
     * A page of `GET /api/logs`, its `meta.total` beside the cursor.
     *
     * @param list<array<string, mixed>> $lines
     */
    private static function logs(array $lines, string $cursor, bool $hasMore = false, int $total = 0): Response
    {
        return FakeTransport::page($lines, $cursor, $hasMore, ['total' => $total, 'limit' => 100]);
    }

    /**
     * @param \Closure(Request): Response|Response|\Throwable ...$answers After the settings.
     */
    private function client(\Closure|Response|\Throwable ...$answers): Api
    {
        $this->transport = new FakeTransport(FakeTransport::settings());
        $this->transport->push(...$answers);

        return Api::create(transport: $this->transport);
    }
}
