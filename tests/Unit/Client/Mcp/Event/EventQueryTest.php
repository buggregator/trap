<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Event;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event\Event;
use Buggregator\Trap\Client\Mcp\Event\EventQuery;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Internal\Reader;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Client\Mcp\Mark;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(EventQuery::class)]
#[Covers(Reader::class)]
final class EventQueryTest
{
    private FakeTransport $transport;

    /**
     * @return iterable<string, array{\Closure(EventQuery): mixed}>
     */
    public static function provideRefusedFilters(): iterable
    {
        yield 'empty since' => [static fn(EventQuery $q): EventQuery => $q->since('')];
        yield 'no type' => [static fn(EventQuery $q): EventQuery => $q->type()];
        yield 'empty type' => [static fn(EventQuery $q): EventQuery => $q->type('smtp', '')];
        yield 'no project' => [static fn(EventQuery $q): EventQuery => $q->project()];
        yield 'empty where' => [static fn(EventQuery $q): EventQuery => $q->where([])];
        yield 'boolean in where' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => true])];
        yield 'null in where' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => null])];
        yield 'empty list in where' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => []])];
        yield 'nested list in where' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => [['b']]])];
        yield 'list as where' => [static fn(EventQuery $q): EventQuery => $q->where(['x', 'y'])];
        yield 'empty string in where' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => ''])];
        yield 'empty string in a list of where' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => ['x', '']])];
        yield 'empty search' => [static fn(EventQuery $q): EventQuery => $q->search('')];
        yield 'search of spaces' => [static fn(EventQuery $q): EventQuery => $q->search("  \t ")];
        yield 'search of quotes' => [static fn(EventQuery $q): EventQuery => $q->search('""')];
        yield 'search of a quoted space' => [static fn(EventQuery $q): EventQuery => $q->search('" "')];
        yield 'search of a no-break space' => [static fn(EventQuery $q): EventQuery => $q->search("\u{A0}")];
        yield 'search not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->search("caf\xE9")];
        yield 'pattern not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->match("caf\xE9")];
        yield 'type not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->type("\xFF")];
        yield 'where value not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => "\xFF"])];
        yield 'where list value not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->where(['a' => ['x', "\xFF"]])];
        yield 'where field not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->where(["\xFF" => 'x'])];
        yield 'time not in UTF-8' => [static fn(EventQuery $q): EventQuery => $q->to("2026-12-07\xFF")];
        yield 'empty pattern' => [static fn(EventQuery $q): EventQuery => $q->match('')];
        yield 'upper-case unit' => [static fn(EventQuery $q): EventQuery => $q->from('5M')];
        yield 'over 100 years' => [static fn(EventQuery $q): EventQuery => $q->from('6000w')];
        yield 'digits as a string' => [static fn(EventQuery $q): EventQuery => $q->from('1765102242')];
        yield 'negative timestamp' => [static fn(EventQuery $q): EventQuery => $q->to(-1)];
        yield 'empty time' => [static fn(EventQuery $q): EventQuery => $q->to('')];
        yield 'limit 0' => [static fn(EventQuery $q): EventQuery => $q->limit(0)];
        yield 'limit 201' => [static fn(EventQuery $q): EventQuery => $q->limit(201)];
        yield 'short text' => [static fn(EventQuery $q): EventQuery => $q->withText(99)];
    }

    /**
     * @return iterable<string, array{\Closure(EventQuery): mixed}>
     */
    public static function provideRefusedTerminals(): iterable
    {
        yield 'wait newest' => [static fn(EventQuery $q): Mcp\WaitResult => $q->newest()->wait()];
        yield 'wait limit' => [static fn(EventQuery $q): Mcp\WaitResult => $q->limit(3)->wait()];
        yield 'waitFor newest' => [static fn(EventQuery $q): array => $q->newest()->waitFor()];
        yield 'waitFor limit' => [static fn(EventQuery $q): array => $q->limit(3)->waitFor()];
        yield 'clear newest' => [static fn(EventQuery $q): Mcp\Event\ClearResult => $q->type('a')->newest()->clear()];
        yield 'clear limit' => [static fn(EventQuery $q): Mcp\Event\ClearResult => $q->type('a')->limit(2)->clear()];
        yield 'clear text' => [static fn(EventQuery $q): Mcp\Event\ClearResult => $q->type('a')->withText()->clear()];
        yield 'clear without filter' => [static fn(EventQuery $q): Mcp\Event\ClearResult => $q->clear()];
        yield 'clear all with since' => [static fn(EventQuery $q): Mcp\Event\ClearResult => $q->since('e.1:0')->clear(all: true)];
        yield 'clear all with a time' => [static fn(EventQuery $q): Mcp\Event\ClearResult => $q->from('5m')->clear(all: true)];
    }

    /**
     * @return iterable<string, array{\Closure(EventQuery): mixed}>
     */
    public static function provideRepeatedConditions(): iterable
    {
        yield 'type' => [static fn(EventQuery $q): EventQuery => $q->type('smtp')->type('monolog')];
        yield 'project' => [static fn(EventQuery $q): EventQuery => $q->project('a')->project('b')];
        yield 'where field' => [static fn(EventQuery $q): EventQuery => $q->where(['level' => 'ERROR'])->where(['level' => 'INFO'])];
        yield 'search' => [static fn(EventQuery $q): EventQuery => $q->search('a')->search('b')];
        yield 'match after search' => [static fn(EventQuery $q): EventQuery => $q->search('a')->match('b')];
        yield 'search after match' => [static fn(EventQuery $q): EventQuery => $q->match('a')->search('b')];
        yield 'from' => [static fn(EventQuery $q): EventQuery => $q->from('5m')->from('1h')];
        yield 'to' => [static fn(EventQuery $q): EventQuery => $q->to('5m')->to(1.0)];
    }

    public function pageSendsTheWholeQuery(): void
    {
        $mcp = $this->client(self::events([self::event('u1')], 'e.1:2', hasMore: true));
        $before = \microtime(true);

        $page = $mcp->events()
            ->since(new Mark('e.1:1', 't.1:0', 'l.1:0'))
            ->type('monolog', 'sentry')
            ->project('shop')
            ->where(['level' => 'error', 'channel' => ['app*', 'db']])
            ->search('payment declined')
            ->from('5m')
            ->to(1765102242.5)
            ->newest()
            ->withText(maxLength: 5_000)
            ->limit(20)
            ->page();

        $call = $this->transport->toolCalls()[0];
        $from = $call['from'];
        unset($call['from']);
        Assert::same($call, [
            'tool' => 'events_list',
            'type' => ['monolog', 'sentry'],
            'project' => 'shop',
            'where' => ['level' => 'error', 'channel' => ['app*', 'db']],
            'search' => 'payment declined',
            'to' => 1765102242.5,
            'since' => 'e.1:1',
            'order' => 'newest',
            'limit' => 20,
            'include' => 'text',
            'max_length' => 5000,
        ]);
        Assert::float($from)->greaterThanOrEqual($before - 300.0)->lessThanOrEqual(\microtime(true) - 300.0);
        Assert::same($page->cursor, 'e.1:2');
        Assert::true($page->hasMore);
        Assert::same($page->items[0]->uuid, 'u1');
        Assert::same($page->items[0]->fields, ['level' => 'ERROR']);
        // The client's timeout plus the server's scan limit
        Assert::same($this->transport->requests[2]->timeout, 15.0);
    }

    public function matchIsSearchAsPattern(): void
    {
        $mcp = $this->client(self::events([], 'e.1:0'), self::events([], 'e.1:0'));
        $mcp->events()->match('pay\s+decl')->page();
        $mcp->events()->search('pay')->page();

        Assert::same($this->transport->toolCalls(), [
            ['tool' => 'events_list', 'search' => 'pay\s+decl', 'regex' => true],
            ['tool' => 'events_list', 'search' => 'pay'],
        ]);
    }

    public function whereAddsFieldsToThoseHeld(): void
    {
        $mcp = $this->client(self::events([], 'e.1:0'));

        $mcp->events()->where(['level' => 'ERROR'])->where(['channel' => 'app'])->page();

        Assert::same($this->transport->toolCalls(), [
            ['tool' => 'events_list', 'where' => ['level' => 'ERROR', 'channel' => 'app']],
        ]);
    }

    #[DataProvider('provideRepeatedConditions')]
    public function conditionGivenAgainIsRefused(\Closure $build): never
    {
        $query = Mcp::create(transport: new FakeTransport())->events();

        Expect::exception(\LogicException::class)->withMessageContaining('already');

        $build($query);
    }

    public function filterMethodsLeaveTheQueryAsItWas(): void
    {
        $mcp = $this->client(self::events([], 'e.1:0'));
        $query = $mcp->events();

        $query->type('smtp');
        $query->page();

        Assert::same($this->transport->toolCalls(), [['tool' => 'events_list']]);
    }

    #[DataProvider('provideRefusedFilters')]
    public function builderRefusesWhatTheServerWould(\Closure $build): never
    {
        $query = Mcp::create(transport: new FakeTransport())->events();

        Expect::exception(\InvalidArgumentException::class);

        $build($query);
    }

    public function timesTakeDatesAndIso(): void
    {
        $mcp = $this->client(self::events([], 'e.1:0'));

        $mcp->events()->from(new \DateTimeImmutable('@1765102242.25'))->to('2026-12-07T10:00')->page();

        Assert::same($this->transport->toolCalls()[0], [
            'tool' => 'events_list',
            'from' => 1765102242.25,
            'to' => '2026-12-07T10:00',
        ]);
    }

    public function allPagesUntilNothingIsLeftAndKeepsLatestVersions(): void
    {
        $mcp = $this->client(
            self::events([self::event('u1', 'v1'), self::event('u2')], 'e.1:2', hasMore: true),
            self::events([self::event('u3'), self::event('u1', 'v2')], 'e.1:4'),
        );

        $events = $mcp->events()->type('smtp')->from('1h')->limit(2)->all();

        Assert::same(\array_map(static fn(Event $e): string => "{$e->uuid} {$e->summary}", $events), ['u1 v2', 'u2 s', 'u3 s']);
        [$first, $second] = $this->transport->toolCalls();
        Assert::same($second['since'], 'e.1:2');
        Assert::same($second['limit'], 2);
        Assert::same($second['from'], $first['from']);
    }

    public function allRefusesNewest(): never
    {
        Expect::exception(\LogicException::class)->withMessageContaining('newest()');

        Mcp::create(transport: new FakeTransport())->events()->newest()->all();
    }

    public function firstGoesOnThroughPagesCutByTheTimeLimit(): void
    {
        $mcp = $this->client(
            self::events([], 'e.1:5', hasMore: true),
            self::events([self::event('u6')], 'e.1:6', hasMore: true),
        );

        $event = $mcp->events()->since('e.1:0')->first();

        Assert::same($event?->uuid, 'u6');
        Assert::same($this->transport->toolCalls(), [
            ['tool' => 'events_list', 'since' => 'e.1:0', 'limit' => 1],
            ['tool' => 'events_list', 'since' => 'e.1:5', 'limit' => 1],
        ]);
    }

    public function firstIsNullWithoutMatch(): void
    {
        $mcp = $this->client(self::events([], 'e.1:5'));

        Assert::null($mcp->events()->first());
    }

    public function firstInNewestOrderRepeatsTheSameCall(): void
    {
        $mcp = $this->client(
            self::events([], 'e.1:9', hasMore: true),
            self::events([self::event('u8')], 'e.1:9'),
        );

        $event = $mcp->events()->since('e.1:0')->newest()->first();

        Assert::same($event?->uuid, 'u8');
        [$first, $second] = $this->transport->toolCalls();
        Assert::same($second, $first);
        Assert::same($first['since'], 'e.1:0');
    }

    public function firstInNewestOrderGivesUpAtTheTimeout(): never
    {
        $slowEmpty = static function (Request $request): Response {
            \usleep(30_000);
            return self::events([], 'e.1:9', hasMore: true)($request);
        };
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        $this->transport->push($slowEmpty, $slowEmpty, $slowEmpty, $slowEmpty);

        $mcp = Mcp::create(timeout: 0.05, transport: $this->transport);

        Expect::exception(ScanIncomplete::class)->withMessageContaining('newest order');

        $mcp->events()->newest()->first();
    }

    public function firstRefusesLimit(): never
    {
        Expect::exception(\LogicException::class)->withMessageContaining('limit()');

        Mcp::create(transport: new FakeTransport())->events()->limit(5)->first();
    }

    public function markSendsLimitZeroAlone(): void
    {
        $mcp = $this->client(self::events([], 'e.1:7'));

        $cursor = $mcp->events()->type('smtp')->since('e.1:0')->mark();

        Assert::same($cursor, 'e.1:7');
        Assert::same($this->transport->toolCalls(), [['tool' => 'events_list', 'limit' => 0]]);
    }

    public function waitWithoutSinceTakesTheMarkFirst(): void
    {
        $mcp = $this->client(
            self::events([], 'e.1:3'),
            FakeTransport::tool(['events' => [self::event('u4')], 'cursor' => 'e.1:4', 'has_more' => false, 'timed_out' => false]),
        );

        $result = $mcp->events()->type('smtp')->wait(count: 2);

        Assert::same($this->transport->toolCalls(), [
            ['tool' => 'events_list', 'limit' => 0],
            ['tool' => 'events_wait', 'type' => 'smtp', 'since' => 'e.1:3', 'count' => 2, 'timeout' => 5.0],
        ]);
        Assert::same($result->items[0]->uuid, 'u4');
        Assert::false($result->timedOut);
        // The wait asked for, the scan limit and the client's timeout
        Assert::same($this->transport->requests[3]->timeout, 20.0);
    }

    public function waitTimeoutIsCappedAtFifty(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('0 to 50');

        Mcp::create(transport: new FakeTransport())->events()->since('e.1:0')->wait(timeout: 51);
    }

    public function waitOfTheClientsTimeoutIsCappedAtFifty(): void
    {
        $mcp = $this->client(FakeTransport::tool(['events' => [], 'cursor' => 'e.1:4', 'has_more' => false, 'timed_out' => true]));

        $result = $mcp->withTimeout(120.0)->events()->since('e.1:0')->wait();

        Assert::same($this->transport->toolCalls()[0]['timeout'], 50.0);
        Assert::true($result->timedOut);
    }

    #[DataProvider('provideRefusedTerminals')]
    public function terminalRefusesStateItCantSend(\Closure $run): never
    {
        $query = Mcp::create(transport: new FakeTransport())->events();

        Expect::exception(\LogicException::class);

        $run($query);
    }

    public function waitForAsksOnlyForTheEventsStillMissing(): void
    {
        $mcp = $this->client(
            self::waited([self::event('u1')], 'e.1:5'),
            self::waited([self::event('u2')], 'e.1:6'),
        );

        $events = $mcp->events()->since('e.1:0')->type('smtp')->withText()->waitFor(count: 2, timeout: 10);

        Assert::same(\array_map(static fn(Event $e): string => $e->uuid, $events), ['u1', 'u2']);
        [$first, $second] = $this->transport->toolCalls();
        Assert::same([$first['since'], $first['count'], $first['include'], $first['max_length']], ['e.1:0', 2, 'text', 2000]);
        Assert::same([$second['since'], $second['count']], ['e.1:5', 1]);
        Assert::float($first['timeout'])->lessThanOrEqual(10.0)->greaterThan(9.0);
        // The client's timeout, the wait asked for and the server's scan limit
        Assert::same($this->transport->requests[2]->timeout, 5.0 + $first['timeout'] + 10.0);
        Assert::same($this->transport->requests[3]->timeout, 5.0 + $second['timeout'] + 10.0);
    }

    public function waitForWaitsAgainAfterAWaitThatTimedOutBeforeTheDeadline(): void
    {
        $mcp = $this->client(
            self::waited([], 'e.1:2', timedOut: true),
            self::waited([self::event('a')], 'e.1:3'),
        );

        $events = $mcp->events()->since('e.1:0')->waitFor(timeout: 10);

        Assert::same($events[0]->uuid, 'a');
        Assert::same(\array_column($this->transport->toolCalls(), 'since'), ['e.1:0', 'e.1:2']);
        Assert::same(\array_column($this->transport->toolCalls(), 'count'), [1, 1]);
    }

    public function waitForPastTheDeadlineReadsOnWhileAnswersBringItemsAndHaveMore(): void
    {
        $mcp = $this->client(
            self::waited([self::event('a')], 'e.1:1', hasMore: true),
            self::waited([self::event('b')], 'e.1:2', hasMore: true),
            self::waited([self::event('c')], 'e.1:3'),
        );

        $events = $mcp->events()->since('e.1:0')->waitFor(
            timeout: 0,
            until: static fn(Event $e): bool => $e->uuid === 'c',
        );

        Assert::same($events[0]->uuid, 'c');
        Assert::same(\array_column($this->transport->toolCalls(), 'since'), ['e.1:0', 'e.1:1', 'e.1:2']);
        Assert::same(\array_column($this->transport->toolCalls(), 'timeout'), [0.0, 0.0, 0.0]);
    }

    public function waitForPastTheDeadlineReadsAllStoredEventsInCallsOfFifty(): void
    {
        $page = static fn(int $from, int $to, bool $more): \Closure => self::waited(
            \array_map(static fn(int $i): array => self::event("u{$i}"), \range($from, $to)),
            "e.1:{$to}",
            hasMore: $more,
        );
        $mcp = $this->client($page(1, 50, true), $page(51, 100, true), $page(101, 120, false));

        $events = $mcp->events()->since('e.1:0')->waitFor(count: 120, timeout: 0);

        Assert::count($events, 120);
        Assert::same(\array_column($this->transport->toolCalls(), 'count'), [50, 50, 50]);
    }

    public function waitForPastTheDeadlineStopsReadingOnAfterTheClientsTimeout(): void
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        for ($i = 1; $i <= 1000; ++$i) {
            $this->transport->push(static function (Request $request) use ($i): Response {
                \usleep(5_000);
                return self::waited([self::event("u{$i}")], "e.1:{$i}", hasMore: true)($request);
            });
        }
        $mcp = Mcp::create(timeout: 0.2, transport: $this->transport);
        $start = \microtime(true);

        try {
            $mcp->events()->since('e.1:0')->waitFor(timeout: 0, until: static fn(Event $e): bool => false);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::float(\microtime(true) - $start)->lessThan(1.0);
            Assert::true(\count($waitTimeout->rejected) > 1);
            Assert::same(\array_unique(\array_column($this->transport->toolCalls(), 'count')), [50]);
            Assert::true($this->transport->left() > 0);
        }
    }

    public function waitForPastTheDeadlineGoesOnAfterAnotherCutCheckOnceItemsCame(): void
    {
        $mcp = $this->client(
            self::waited([], 'e.1:1', hasMore: true),
            self::waited([self::event('a')], 'e.1:2', hasMore: true),
            self::waited([], 'e.1:3', hasMore: true),
            self::waited([self::event('c')], 'e.1:4'),
        );

        $events = $mcp->events()->since('e.1:0')->waitFor(timeout: 0, until: static fn(Event $e): bool => $e->uuid === 'c');

        Assert::same($events[0]->uuid, 'c');
        Assert::count($this->transport->toolCalls(), 4);
    }

    public function waitForChecksEveryVersionWithUntil(): void
    {
        $mcp = $this->client(
            self::waited([self::event('a', 'ok'), self::event('b', 'no')], 'e.1:2'),
            self::waited([self::event('a', 'no'), self::event('b', 'ok')], 'e.1:4'),
            self::waited([self::event('c', 'ok')], 'e.1:5'),
        );

        $events = $mcp->events()->since('e.1:0')->waitFor(
            count: 2,
            until: static fn(Event $e): bool => $e->summary === 'ok',
        );

        Assert::same(\array_map(static fn(Event $e): string => $e->uuid, $events), ['b', 'c']);
        Assert::same(\array_column($this->transport->toolCalls(), 'count'), [2, 1, 1]);
    }

    public function waitForTimesOutWithWhatCame(): void
    {
        $mcp = $this->client(
            self::waited([self::event('a', 'kept'), self::event('b', 'refused')], 'e.1:2', timedOut: true),
        );

        try {
            $mcp->events()->since('e.1:0')->type('smtp')->waitFor(
                count: 2,
                timeout: 0,
                until: static fn(Event $e): bool => $e->summary === 'kept',
            );
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::same($waitTimeout->timeout, 0.0);
            Assert::same(\array_map(static fn(Event $waitTimeout): string => $waitTimeout->uuid, $waitTimeout->matched), ['a']);
            Assert::same(\array_map(static fn(Event $waitTimeout): string => $waitTimeout->uuid, $waitTimeout->rejected), ['b']);
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0 s for 2 events matching {"type":"smtp"} since the cursor e.1:0: 1 matched, 1 turned down by `until`.')
                ->contains("\nMatched:\n  - smtp a: kept\nTurned down by `until`:\n  - smtp b: refused");
            Assert::count($this->transport->requests, 3);
        }
    }

    public function waitForMakesOneMoreCallWhenTheLastCheckWasCut(): void
    {
        $mcp = $this->client(
            self::waited([], 'e.1:2', hasMore: true, timedOut: true),
            self::waited([], 'e.1:3', hasMore: true, timedOut: true),
        );

        try {
            $mcp->events()->since('e.1:0')->waitFor(timeout: 0);
            Assert::fail('No timeout.');
        } catch (WaitTimeout) {
            Assert::same(\array_column($this->transport->toolCalls(), 'since'), ['e.1:0', 'e.1:2']);
            Assert::same(\array_column($this->transport->toolCalls(), 'timeout'), [0.0, 0.0]);
        }
    }

    public function waitForFixesDurationsOnceAndTakesTheMark(): void
    {
        $slow = static function (Request $request): Response {
            \usleep(20_000);
            return self::waited([self::event('a')], 'e.1:2')($request);
        };
        $mcp = $this->client(self::events([], 'e.1:1'), $slow, self::waited([self::event('b')], 'e.1:3'));

        $mcp->events()->from('5m')->waitFor(count: 2);

        [$mark, $first, $second] = $this->transport->toolCalls();
        Assert::same($mark, ['tool' => 'events_list', 'limit' => 0]);
        Assert::same($first['since'], 'e.1:1');
        Assert::same($second['from'], $first['from']);
    }

    public function waitForEndsWithTimeoutWhenTheHttpTimeoutHits(): never
    {
        $mcp = $this->client(new ConnectionFailed('No answer within the timeout.', timedOut: true));

        Expect::exception(WaitTimeout::class)->withMessageContaining('got no answer in time');

        $mcp->events()->since('e.1:0')->waitFor();
    }

    public function describeListsTheStreamSinceTheMark(): void
    {
        $mcp = $this->client(
            self::waited([], 'e.1:2', timedOut: true),
            self::events([self::event('x', 'other')], 'e.1:2', hasMore: true),
            FakeTransport::toolError('Server down.', 'internal'),
        );

        try {
            $mcp->events()->since('e.1:0')->type('smtp')->waitFor(timeout: 0);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->describe())->endsWith("Since the mark came more than 1 events, matching or not:\n  - smtp x: other");
            Assert::same($this->transport->toolCalls()[1], ['tool' => 'events_list', 'since' => 'e.1:0', 'limit' => 50]);
            Assert::string($waitTimeout->describe())->endsWith('Reading the events since the mark failed: `events_list` failed: Server down.');
        }
    }

    public function clearLoopsUntilComplete(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(['removed' => 3, 'kept_pinned' => 1, 'incomplete' => true, 'cursor' => 'e.1:7']),
            FakeTransport::tool(['removed' => 2]),
        );

        $result = $mcp->events()->since('e.1:0')->type('var-dump')->clear(includePinned: true);

        Assert::same([$result->removed, $result->keptPinned], [5, 1]);
        Assert::same($this->transport->toolCalls(), [
            ['tool' => 'events_clear', 'type' => 'var-dump', 'since' => 'e.1:0', 'include_pinned' => true],
            ['tool' => 'events_clear', 'type' => 'var-dump', 'since' => 'e.1:7', 'include_pinned' => true],
        ]);
    }

    public function clearAllSendsNoArguments(): void
    {
        $mcp = $this->client(FakeTransport::tool(['removed' => 4]));

        $result = $mcp->events()->clear(all: true);

        Assert::same($result->removed, 4);
        Assert::string($this->transport->requests[2]->body)->contains('"arguments":{}');
    }

    /**
     * @return array<string, mixed>
     */
    private static function event(string $uuid, string $summary = 's'): array
    {
        return [
            'uuid' => $uuid,
            'type' => 'smtp',
            'project' => 'default',
            'timestamp' => 1765102242.033412,
            'is_pinned' => false,
            'summary' => $summary,
            'fields' => ['level' => 'ERROR'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return \Closure(Request): Response
     */
    private static function events(array $events, string $cursor, bool $hasMore = false): \Closure
    {
        return FakeTransport::tool(['events' => $events, 'cursor' => $cursor, 'has_more' => $hasMore]);
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return \Closure(Request): Response
     */
    private static function waited(array $events, string $cursor, bool $hasMore = false, bool $timedOut = false): \Closure
    {
        return FakeTransport::tool(['events' => $events, 'cursor' => $cursor, 'has_more' => $hasMore, 'timed_out' => $timedOut]);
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
