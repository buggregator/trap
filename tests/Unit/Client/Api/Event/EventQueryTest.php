<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Event;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Event\EventQuery;
use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Api\Exception\InvalidArgument;
use Buggregator\Trap\Client\Api\Exception\RequestFailed;
use Buggregator\Trap\Client\Api\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Api\Exception\WaitTimeout;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Reader;
use Buggregator\Trap\Client\Api\Internal\Stream;
use Buggregator\Trap\Client\Api\Internal\Time;
use Buggregator\Trap\Client\Api\Internal\Transport\Request;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Client\Api\Mark;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(EventQuery::class)]
#[Covers(Reader::class)]
#[Covers(Stream::class)]
#[Covers(Event::class)]
#[Covers(Caller::class)]
#[Covers(Time::class)]
final class EventQueryTest
{
    private const LIST = ['order' => 'oldest', 'limit' => '50'];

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
        yield 'zero timestamp' => [static fn(EventQuery $q): EventQuery => $q->to(0)];
        yield 'date that does not exist' => [static fn(EventQuery $q): EventQuery => $q->from('2026-02-30')];
        yield 'time of no form' => [static fn(EventQuery $q): EventQuery => $q->from('yesterday')];
        yield 'wildcard type' => [static fn(EventQuery $q): EventQuery => $q->type('*')];
        yield 'empty time' => [static fn(EventQuery $q): EventQuery => $q->to('')];
        yield 'limit 0' => [static fn(EventQuery $q): EventQuery => $q->limit(0)];
        yield 'limit 201' => [static fn(EventQuery $q): EventQuery => $q->limit(201)];
        yield 'short text' => [static fn(EventQuery $q): EventQuery => $q->withText(99)];
        yield 'long text' => [static fn(EventQuery $q): EventQuery => $q->withText(50_001)];
    }

    /**
     * @return iterable<string, array{\Closure(EventQuery): mixed}>
     */
    public static function provideRefusedTerminals(): iterable
    {
        yield 'wait newest' => [static fn(EventQuery $q): Api\WaitResult => $q->newest()->wait()];
        yield 'wait limit' => [static fn(EventQuery $q): Api\WaitResult => $q->limit(3)->wait()];
        yield 'waitFor newest' => [static fn(EventQuery $q): array => $q->newest()->waitFor()];
        yield 'waitFor limit' => [static fn(EventQuery $q): array => $q->limit(3)->waitFor()];
        yield 'clear newest' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->type('a')->newest()->clear()];
        yield 'clear limit' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->type('a')->limit(2)->clear()];
        yield 'clear text' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->type('a')->withText()->clear()];
        yield 'clear without filter' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->clear()];
        yield 'clear all with since' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->since('e.1:0')->clear(all: true)];
        yield 'clear all with a type' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->type('a')->clear(all: true)];
        yield 'clear all with a time' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->from('5m')->clear(all: true)];
        yield 'clear all with a to' => [static fn(EventQuery $q): Api\Event\ClearResult => $q->to('5m')->clear(all: true)];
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
        $api = $this->client(
            self::page([self::event('u1')], 'e.1:2', hasMore: true),
            FakeTransport::text("smtp event u1 at ...\nOrder confirmed\n\nbody"),
        );
        $before = \microtime(true);

        $page = $api->events()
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

        [$list, $text] = $this->transport->calls();
        $from = $list['query']['from'];
        unset($list['query']['from']);
        Assert::same($list, [
            'method' => 'GET',
            'path' => '/api/events',
            'query' => [
                'type' => ['monolog', 'sentry'],
                'project' => 'shop',
                'where[level]' => 'error',
                'where[channel]' => ['app*', 'db'],
                'search' => 'payment declined',
                'to' => '1765102242.5',
                'since' => 'e.1:1',
                'limit' => '20',
            ],
            'body' => null,
        ]);
        Assert::string($from)->matchesRegex('/^\d+(?:\.\d+)?$/');
        Assert::float((float) $from)->greaterThanOrEqual($before - 300.0)->lessThanOrEqual(\microtime(true) - 300.0);
        Assert::same($text, [
            'method' => 'GET',
            'path' => '/api/event/u1/text',
            'query' => ['max_length' => '5000'],
            'body' => null,
        ]);
        Assert::same($page->cursor, 'e.1:2');
        Assert::true($page->hasMore);
        Assert::same($page->items[0]->uuid, 'u1');
        Assert::same($page->items[0]->fields, ['level' => 'ERROR']);
        Assert::same($page->items[0]->text, "Order confirmed\n\nbody");
        // The client's timeout plus the server's scan limit
        Assert::same($this->transport->requests[1]->timeout, 15.0);
        Assert::same($this->transport->requests[2]->timeout, 5.0);
    }

    public function pageWithoutTextReadsNoText(): void
    {
        $api = $this->client(self::page([self::event('u1'), self::event('u2')], 'e.1:2'));

        $page = $api->events()->page();

        Assert::same([$page->items[0]->text, $page->items[1]->text], [null, null]);
        Assert::same($this->transport->calls(), [
            ['method' => 'GET', 'path' => '/api/events', 'query' => self::LIST, 'body' => null],
        ]);
    }

    public function withTextReadsTheTextOfEachEvent(): void
    {
        $api = $this->client(
            self::page([self::event('u1'), self::event('u2')], 'e.1:2'),
            FakeTransport::text("header 1\nfirst"),
            FakeTransport::text('header only'),
        );

        $page = $api->events()->withText()->page();

        Assert::same([$page->items[0]->text, $page->items[1]->text], ['first', '']);
        Assert::same(\array_slice(\array_column($this->transport->calls(), 'path'), 1), ['/api/event/u1/text', '/api/event/u2/text']);
        Assert::same($this->transport->calls()[1]['query'], ['max_length' => '2000']);
    }

    public function withTextGivesNoTextOfAnEventGoneBeforeItWasRead(): void
    {
        $api = $this->client(
            self::page([self::event('e1'), self::event('e2')], 'e.1:2'),
            FakeTransport::text("header 1\nfirst"),
            FakeTransport::error(404, 'No event e2.', 'not_found'),
        );

        $page = $api->events()->withText()->page();

        Assert::same([$page->items[0]->uuid, $page->items[1]->uuid], ['e1', 'e2']);
        Assert::same([$page->items[0]->text, $page->items[1]->text], ['first', null]);
        Assert::same($page->cursor, 'e.1:2');
    }

    public function withTextFailsOnAnotherFailureOfAText(): never
    {
        $api = $this->client(
            self::page([self::event('e1')], 'e.1:1'),
            FakeTransport::error(500, 'Broken.', 'internal'),
        );

        Expect::exception(RequestFailed::class)->withMessageContaining('`GET /api/event/e1/text` failed: Broken.');

        $api->events()->withText()->page();
    }

    public function matchIsSentAsItsOwnParameter(): void
    {
        $api = $this->client(self::page([], 'e.1:0'), self::page([], 'e.1:0'));
        $api->events()->match('pay\s+decl')->page();
        $api->events()->search('pay')->page();

        Assert::same(\array_column($this->transport->calls(), 'query'), [
            ['match' => 'pay\s+decl'] + self::LIST,
            ['search' => 'pay'] + self::LIST,
        ]);
    }

    public function whereAddsFieldsToThoseHeld(): void
    {
        $api = $this->client(self::page([], 'e.1:0'));

        $api->events()->where(['level' => 'ERROR'])->where(['channel' => 'app', 'code' => 500])->page();

        Assert::same($this->transport->calls()[0]['query'], [
            'where[level]' => 'ERROR',
            'where[channel]' => 'app',
            'where[code]' => '500',
        ] + self::LIST);
    }

    #[DataProvider('provideRepeatedConditions')]
    public function conditionGivenAgainIsRefused(\Closure $build): never
    {
        $query = Api::create(transport: new FakeTransport())->events();

        Expect::exception(\LogicException::class)->withMessageContaining('already');

        $build($query);
    }

    public function filterMethodsLeaveTheQueryAsItWas(): void
    {
        $api = $this->client(self::page([], 'e.1:0'));
        $query = $api->events();

        $query->type('smtp');
        $query->withText();
        $query->page();

        Assert::same($this->transport->calls()[0]['query'], self::LIST);
    }

    #[DataProvider('provideRefusedFilters')]
    public function builderRefusesWhatTheServerWould(\Closure $build): never
    {
        $query = Api::create(transport: new FakeTransport())->events();

        Expect::exception(\InvalidArgumentException::class);

        $build($query);
    }

    public function timesTakeDatesAndIso(): void
    {
        $api = $this->client(self::page([], 'e.1:0'));

        $api->events()->from(new \DateTimeImmutable('@1765102242.25'))->to('2026-12-07T10:00')->page();

        Assert::same($this->transport->calls()[0]['query'], [
            'from' => '1765102242.25',
            'to' => '1796637600',
        ] + self::LIST);
    }

    public function dateAloneIsItsWholeDay(): void
    {
        $api = $this->client(self::page([], 'e.1:0'));

        $api->events()->from('2026-12-07')->to('2026-12-07')->page();

        Assert::same($this->transport->calls()[0]['query'], [
            'from' => '1796601600',
            'to' => '1796687999.999999',
        ] + self::LIST);
    }

    public function isoWithAnOffsetIsSentInUtc(): void
    {
        $api = $this->client(self::page([], 'e.1:0'));

        $api->events()->from('2026-12-07T10:00:00+02:00')->to('2026-12-07T10:00:00.5Z')->page();

        Assert::same($this->transport->calls()[0]['query'], [
            'from' => '1796630400',
            'to' => '1796637600.5',
        ] + self::LIST);
    }

    public function durationBeforeTheEpochIsSentAsOneSecond(): void
    {
        $api = $this->client(self::page([], 'e.1:0'));

        $api->events()->from('3000w')->page();

        Assert::same($this->transport->calls()[0]['query']['from'], '1');
    }

    public function timeThatIsNoTimeIsRefusedWithoutARequest(): void
    {
        $query = Api::create(transport: $this->transport = new FakeTransport())->events();

        foreach ([
            static fn(): EventQuery => $query->to('2026-02-30'),
            static fn(): EventQuery => $query->from('2026-12-07T24:00'),
            static fn(): EventQuery => $query->to(0),
            static fn(): EventQuery => $query->from(0.0),
            static fn(): EventQuery => $query->from('60y'),
        ] as $i => $build) {
            try {
                $build();
                Assert::fail("No exception for #{$i}.");
            } catch (\InvalidArgumentException) {
            }
        }
        Assert::same($this->transport->requests, []);
    }

    public function typeTakesNoWildcard(): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessageContaining('`type` takes no `*`: leave type() out for any type.');

        Api::create(transport: new FakeTransport())->events()->type('smtp', '*');
    }

    public function serverRefusalIsInvalidArgument(): never
    {
        $api = $this->client(FakeTransport::error(400, 'Bad pattern.', 'invalid_argument'));

        Expect::exception(InvalidArgument::class)->withMessageContaining('`GET /api/events` failed: Bad pattern.');

        $api->events()->match('(')->page();
    }

    public function allPagesUntilNothingIsLeftAndKeepsLatestVersions(): void
    {
        $api = $this->client(
            self::page([self::event('u1', 'v1'), self::event('u2')], 'e.1:2', hasMore: true),
            self::page([self::event('u3'), self::event('u1', 'v2')], 'e.1:4'),
        );

        $events = $api->events()->type('smtp')->from('1h')->limit(2)->all();

        Assert::same(\array_map(static fn(Event $e): string => "{$e->uuid} {$e->summary}", $events), ['u1 v2', 'u2 s', 'u3 s']);
        [$first, $second] = \array_column($this->transport->calls(), 'query');
        Assert::false(isset($first['since']));
        Assert::same([$second['since'], $second['limit'], $second['order'], $second['type']], ['e.1:2', '2', 'oldest', 'smtp']);
        Assert::same($second['from'], $first['from']);
    }

    public function allRefusesNewest(): never
    {
        Expect::exception(\LogicException::class)->withMessageContaining('newest()');

        Api::create(transport: new FakeTransport())->events()->newest()->all();
    }

    public function firstGoesOnThroughPagesCutByTheTimeLimit(): void
    {
        $api = $this->client(
            self::page([], 'e.1:5', hasMore: true),
            self::page([self::event('u6')], 'e.1:6', hasMore: true),
        );

        $event = $api->events()->since('e.1:0')->first();

        Assert::same($event?->uuid, 'u6');
        Assert::same(\array_column($this->transport->calls(), 'query'), [
            ['since' => 'e.1:0', 'limit' => '1', 'order' => 'oldest'],
            ['since' => 'e.1:5', 'limit' => '1', 'order' => 'oldest'],
        ]);
    }

    public function firstIsNullWithoutMatch(): void
    {
        $api = $this->client(self::page([], 'e.1:5'));

        Assert::null($api->events()->first());
    }

    public function firstInNewestOrderRepeatsTheSameCall(): void
    {
        $api = $this->client(
            self::page([], 'e.1:9', hasMore: true),
            self::page([self::event('u8')], 'e.1:9'),
        );

        $event = $api->events()->since('e.1:0')->newest()->first();

        Assert::same($event?->uuid, 'u8');
        [$first, $second] = $this->transport->calls();
        Assert::same($second, $first);
        Assert::same($first['query'], ['since' => 'e.1:0', 'limit' => '1']);
    }

    public function firstInNewestOrderGivesUpAtTheTimeout(): never
    {
        $slowEmpty = static function (Request $request): Response {
            \usleep(30_000);
            return self::page([], 'e.1:9', hasMore: true);
        };
        $this->transport = new FakeTransport(FakeTransport::settings(), $slowEmpty, $slowEmpty, $slowEmpty, $slowEmpty);

        $api = Api::create(timeout: 0.05, transport: $this->transport);

        Expect::exception(ScanIncomplete::class)->withMessageContaining('newest order');

        $api->events()->newest()->first();
    }

    public function firstRefusesLimit(): never
    {
        Expect::exception(\LogicException::class)->withMessageContaining('limit()');

        Api::create(transport: new FakeTransport())->events()->limit(5)->first();
    }

    public function markReadsTheCursorOfNowWithoutTheFilter(): void
    {
        $api = $this->client(FakeTransport::json(['cursor' => 'e.1:7']));

        $cursor = $api->events()->type('smtp')->since('e.1:0')->mark();

        Assert::same($cursor, 'e.1:7');
        Assert::same($this->transport->calls(), [
            ['method' => 'GET', 'path' => '/api/events/cursor', 'query' => [], 'body' => null],
        ]);
    }

    public function waitWithoutSinceTakesTheMarkFirst(): void
    {
        $api = $this->client(
            FakeTransport::json(['cursor' => 'e.1:3']),
            self::page([self::event('u4')], 'e.1:4'),
        );

        $result = $api->events()->type('smtp')->wait(count: 2);

        Assert::same($this->transport->calls(), [
            ['method' => 'GET', 'path' => '/api/events/cursor', 'query' => [], 'body' => null],
            [
                'method' => 'GET',
                'path' => '/api/events/wait',
                'query' => ['type' => 'smtp', 'since' => 'e.1:3', 'count' => '2', 'timeout' => '5000ms', 'order' => 'oldest'],
                'body' => null,
            ],
        ]);
        Assert::same($result->items[0]->uuid, 'u4');
        Assert::same($result->cursor, 'e.1:4');
        Assert::false($result->timedOut);
        // The wait asked for, the scan limit and the client's timeout
        Assert::same($this->transport->requests[2]->timeout, 20.0);
    }

    public function waitWithoutTypeWaitsForAnyType(): void
    {
        $api = $this->client(self::page([], 'e.1:4'));

        $api->events()->since('e.1:0')->wait(timeout: 1.5);

        Assert::same($this->transport->calls()[0]['query'], [
            'since' => 'e.1:0',
            'count' => '1',
            'timeout' => '1500ms',
            'order' => 'oldest',
            'type' => '*',
        ]);
    }

    public function waitOfLessThanAMillisecondAsksForOne(): void
    {
        $api = $this->client(self::page([], 'e.1:4'));

        $api->events()->since('e.1:0')->wait(timeout: 0.0001);

        Assert::same($this->transport->calls()[0]['query']['timeout'], '1ms');
    }

    #[DataSet([0.0014, '1ms'], 'rounded down')]
    #[DataSet([0.0016, '2ms'], 'rounded up')]
    public function waitIsSentInWholeMilliseconds(float $timeout, string $expected): void
    {
        $api = $this->client(self::page([], 'e.1:4'));

        $api->events()->since('e.1:0')->wait(timeout: $timeout);

        Assert::same($this->transport->calls()[0]['query']['timeout'], $expected);
    }

    public function waitAnsweredWithAStatusOf300Fails(): void
    {
        $api = $this->client(FakeTransport::error(300, 'Moved.', 'internal'));

        try {
            $api->events()->since('e.1:0')->wait(timeout: 1);
            Assert::fail('No exception.');
        } catch (RequestFailed $e) {
            Assert::same([$e->status, $e->getMessage()], [300, '`GET /api/events/wait` failed: Moved.']);
        }
    }

    public function waitThatRanOutGivesWhatCame(): void
    {
        $api = $this->client(FakeTransport::timedOut([self::event('u5')], 'e.1:5', hasMore: true));

        $result = $api->events()->since('e.1:0')->wait(count: 3, timeout: 1);

        Assert::true($result->timedOut);
        Assert::true($result->hasMore);
        Assert::same([$result->items[0]->uuid, $result->cursor], ['u5', 'e.1:5']);
    }

    public function status408OfAnotherKindIsAnError(): void
    {
        $api = $this->client(FakeTransport::error(408, 'Slow.', 'internal'));

        try {
            $api->events()->since('e.1:0')->wait(timeout: 1);
            Assert::fail('No exception.');
        } catch (RequestFailed $e) {
            Assert::same([$e->status, $e->kind, $e->path], [408, 'internal', '/api/events/wait']);
        }
    }

    #[DataSet([new Response(408, ['Content-Type' => 'text/plain'], 'Request Timeout')], 'not JSON')]
    #[DataSet([new Response(408, ['Content-Type' => 'application/json'], '"timeout"')], 'JSON other than an object')]
    public function status408ThatIsNoErrorOfTheApiIsAConnectionFailure(Response $answer): void
    {
        $api = $this->client($answer);

        try {
            $api->events()->since('e.1:0')->wait(timeout: 1);
            Assert::fail('No exception.');
        } catch (ConnectionFailed $e) {
            Assert::string($e->getMessage())->contains('answered HTTP 408');
            Assert::same($e->status, 408);
        }
    }

    public function status408WithoutAKindIsAnError(): void
    {
        $api = $this->client(FakeTransport::json(['message' => 'Slow.', 'code' => 408, 'data' => [], 'meta' => ['cursor' => 'e.1:1', 'has_more' => false]], 408));

        try {
            $api->events()->since('e.1:0')->wait(timeout: 1);
            Assert::fail('No exception.');
        } catch (RequestFailed $e) {
            Assert::same([$e->status, $e->kind, $e->getMessage()], [408, 'internal', '`GET /api/events/wait` failed: Slow.']);
        }
    }

    public function firstWaitReadsTheSettingsWithinTheClientsTimeout(): void
    {
        $api = $this->client(self::page([self::event('e1')], 'e.1:1'));

        $api->events()->since('e.1:0')->wait(timeout: 5);

        Assert::same(FakeTransport::describe($this->transport->requests[0])['path'], '/api/settings');
        Assert::same($this->transport->requests[0]->timeout, 5.0);
        Assert::same($this->transport->requests[1]->timeout, 20.0);
    }

    public function firstListReadsTheSettingsWithinTheClientsTimeout(): void
    {
        $api = $this->client(self::page([], 'e.1:1'));

        $api->events()->page();

        Assert::same($this->transport->requests[0]->timeout, 5.0);
        Assert::same($this->transport->requests[1]->timeout, 15.0);
    }

    public function waitOfNoTimeReadsTheList(): void
    {
        $api = $this->client(
            self::page([self::event('u1')], 'e.1:1'),
            self::page([self::event('u2'), self::event('u3')], 'e.1:3', hasMore: true),
        );

        $short = $api->events()->since('e.1:0')->type('smtp')->wait(count: 2, timeout: 0);
        $full = $api->events()->since('e.1:1')->wait(count: 2, timeout: 0);

        Assert::same(\array_column($this->transport->calls(), 'path'), ['/api/events', '/api/events']);
        Assert::same(\array_column($this->transport->calls(), 'query'), [
            ['limit' => '2', 'type' => 'smtp', 'since' => 'e.1:0', 'order' => 'oldest'],
            ['limit' => '2', 'since' => 'e.1:1', 'order' => 'oldest'],
        ]);
        Assert::true($short->timedOut);
        Assert::same(\count($short->items), 1);
        Assert::false($full->timedOut);
        Assert::true($full->hasMore);
        Assert::same($this->transport->requests[1]->timeout, 15.0);
    }

    public function waitCountIsOneToFifty(): void
    {
        $query = Api::create(transport: new FakeTransport())->events()->since('e.1:0');

        foreach ([0, 51] as $count) {
            try {
                $query->wait(count: $count);
                Assert::fail("No exception for {$count}.");
            } catch (\InvalidArgumentException $e) {
                Assert::string($e->getMessage())->contains('count');
            }
        }
    }

    public function waitTimeoutIsCappedAtFifty(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('0 to 50');

        Api::create(transport: new FakeTransport())->events()->since('e.1:0')->wait(timeout: 51);
    }

    public function waitTimeoutIsNotNegative(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('0 to 50');

        Api::create(transport: new FakeTransport())->events()->since('e.1:0')->wait(timeout: -1);
    }

    public function waitOfTheClientsTimeoutIsCappedAtFifty(): void
    {
        $api = $this->client(FakeTransport::timedOut([], 'e.1:4'));

        $result = $api->withTimeout(120.0)->events()->since('e.1:0')->wait();

        Assert::same($this->transport->calls()[0]['query']['timeout'], '50000ms');
        Assert::true($result->timedOut);
    }

    #[DataProvider('provideRefusedTerminals')]
    public function terminalRefusesStateItCantSend(\Closure $run): never
    {
        $query = Api::create(transport: new FakeTransport())->events();

        Expect::exception(\LogicException::class);

        $run($query);
    }

    public function waitForRefusesACountBelowOne(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('1 or more');

        Api::create(transport: new FakeTransport())->events()->since('e.1:0')->waitFor(count: 0);
    }

    public function waitForRefusesANegativeTimeout(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('0 seconds or more');

        Api::create(transport: new FakeTransport())->events()->since('e.1:0')->waitFor(timeout: -1);
    }

    public function waitForAsksOnlyForTheEventsStillMissing(): void
    {
        $api = $this->client(
            self::page([self::event('u1')], 'e.1:5'),
            FakeTransport::text("smtp event u1\none"),
            self::page([self::event('u2')], 'e.1:6'),
            FakeTransport::text("smtp event u2\ntwo"),
        );

        $events = $api->events()->since('e.1:0')->type('smtp')->withText()->waitFor(count: 2, timeout: 10);

        Assert::same(\array_map(static fn(Event $e): string => "{$e->uuid} {$e->text}", $events), ['u1 one', 'u2 two']);
        [$first, $text, $second] = $this->transport->calls();
        Assert::same([$first['path'], $first['query']['since'], $first['query']['count']], ['/api/events/wait', 'e.1:0', '2']);
        Assert::same([$text['path'], $text['query']], ['/api/event/u1/text', ['max_length' => '2000']]);
        Assert::same([$second['query']['since'], $second['query']['count']], ['e.1:5', '1']);
        $milliseconds = (int) $first['query']['timeout'];
        Assert::int($milliseconds)->lessThanOrEqual(10_000)->greaterThan(9_000);
        // The client's timeout, the wait asked for and the server's scan limit
        Assert::float($this->transport->requests[1]->timeout)->greaterThan(24.0)->lessThanOrEqual(25.0);
        Assert::float($this->transport->requests[3]->timeout)->greaterThan(24.0)->lessThanOrEqual(25.0);
    }

    public function waitForWaitsAgainAfterAWaitThatTimedOutBeforeTheDeadline(): void
    {
        $api = $this->client(
            FakeTransport::timedOut([], 'e.1:2'),
            self::page([self::event('a')], 'e.1:3'),
        );

        $events = $api->events()->since('e.1:0')->waitFor(timeout: 10);

        Assert::same($events[0]->uuid, 'a');
        Assert::same(self::column($this->transport, 'since'), ['e.1:0', 'e.1:2']);
        Assert::same(self::column($this->transport, 'count'), ['1', '1']);
    }

    public function waitForPastTheDeadlineReadsOnWhileAnswersBringItemsAndHaveMore(): void
    {
        $api = $this->client(
            self::page([self::event('a')], 'e.1:1', hasMore: true),
            self::page([self::event('b')], 'e.1:2', hasMore: true),
            self::page([self::event('c')], 'e.1:3'),
        );

        $events = $api->events()->since('e.1:0')->waitFor(
            timeout: 0,
            until: static fn(Event $e): bool => $e->uuid === 'c',
        );

        Assert::same($events[0]->uuid, 'c');
        Assert::same(\array_unique(\array_column($this->transport->calls(), 'path')), ['/api/events']);
        Assert::same(self::column($this->transport, 'since'), ['e.1:0', 'e.1:1', 'e.1:2']);
    }

    public function waitForPastTheDeadlineReadsAllStoredEventsInCallsOfFifty(): void
    {
        $page = static fn(int $from, int $to, bool $more): Response => self::page(
            \array_map(static fn(int $i): array => self::event("u{$i}"), \range($from, $to)),
            "e.1:{$to}",
            hasMore: $more,
        );
        $api = $this->client($page(1, 50, true), $page(51, 100, true), $page(101, 120, false));

        $events = $api->events()->since('e.1:0')->waitFor(count: 120, timeout: 0);

        Assert::count($events, 120);
        Assert::same(self::column($this->transport, 'limit'), ['50', '50', '50']);
    }

    public function waitForPastTheDeadlineStopsReadingOnAfterTheClientsTimeout(): void
    {
        $this->transport = new FakeTransport(FakeTransport::settings());
        for ($i = 1; $i <= 1000; ++$i) {
            $this->transport->push(static function (Request $request) use ($i): Response {
                \usleep(5_000);
                return self::page([self::event("u{$i}")], "e.1:{$i}", hasMore: true);
            });
        }
        $api = Api::create(timeout: 0.2, transport: $this->transport);
        $start = \microtime(true);

        try {
            $api->events()->since('e.1:0')->waitFor(timeout: 0, until: static fn(Event $e): bool => false);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::float(\microtime(true) - $start)->lessThan(1.0);
            Assert::true(\count($waitTimeout->rejected) > 1);
            Assert::same(\array_values(\array_unique(self::column($this->transport, 'limit'))), ['50']);
            Assert::true($this->transport->left() > 0);
        }
    }

    public function waitForPastTheDeadlineGoesOnAfterAnotherCutCheckOnceItemsCame(): void
    {
        $api = $this->client(
            self::page([], 'e.1:1', hasMore: true),
            self::page([self::event('a')], 'e.1:2', hasMore: true),
            self::page([], 'e.1:3', hasMore: true),
            self::page([self::event('c')], 'e.1:4'),
        );

        $events = $api->events()->since('e.1:0')->waitFor(timeout: 0, until: static fn(Event $e): bool => $e->uuid === 'c');

        Assert::same($events[0]->uuid, 'c');
        Assert::count($this->transport->calls(), 4);
    }

    public function waitForChecksEveryVersionWithUntil(): void
    {
        $api = $this->client(
            self::page([self::event('a', 'ok'), self::event('b', 'no')], 'e.1:2'),
            self::page([self::event('a', 'no'), self::event('b', 'ok')], 'e.1:4'),
            self::page([self::event('c', 'ok')], 'e.1:5'),
        );

        $events = $api->events()->since('e.1:0')->waitFor(
            count: 2,
            until: static fn(Event $e): bool => $e->summary === 'ok',
        );

        Assert::same(\array_map(static fn(Event $e): string => $e->uuid, $events), ['b', 'c']);
        Assert::same(self::column($this->transport, 'count'), ['2', '1', '1']);
    }

    public function waitForTimesOutWithWhatCame(): void
    {
        $api = $this->client(
            self::page([self::event('a', 'kept'), self::event('b', 'refused')], 'e.1:2'),
        );

        try {
            $api->events()->since('e.1:0')->type('smtp')->waitFor(
                count: 2,
                timeout: 0,
                until: static fn(Event $e): bool => $e->summary === 'kept',
            );
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::same($waitTimeout->timeout, 0.0);
            Assert::same(\array_map(static fn(Event $event): string => $event->uuid, $waitTimeout->matched), ['a']);
            Assert::same(\array_map(static fn(Event $event): string => $event->uuid, $waitTimeout->rejected), ['b']);
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0 s for 2 events matching {"type":"smtp"} since the cursor e.1:0: 1 matched, 1 turned down by `until`.')
                ->contains("\nMatched:\n  - smtp a: kept\nTurned down by `until`:\n  - smtp b: refused");
            Assert::count($this->transport->requests, 2);
        }
    }

    public function waitForMakesOneMoreCallWhenTheLastCheckWasCut(): void
    {
        $api = $this->client(
            self::page([], 'e.1:2', hasMore: true),
            self::page([], 'e.1:3', hasMore: true),
        );

        try {
            $api->events()->since('e.1:0')->waitFor(timeout: 0);
            Assert::fail('No timeout.');
        } catch (WaitTimeout) {
            Assert::same(self::column($this->transport, 'since'), ['e.1:0', 'e.1:2']);
            Assert::same(\array_column($this->transport->calls(), 'path'), ['/api/events', '/api/events']);
        }
    }

    public function waitForFixesDurationsOnceAndTakesTheMark(): void
    {
        $slow = static function (Request $request): Response {
            \usleep(20_000);
            return self::page([self::event('a')], 'e.1:2');
        };
        $api = $this->client(FakeTransport::json(['cursor' => 'e.1:1']), $slow, self::page([self::event('b')], 'e.1:3'));

        $api->events()->from('5m')->waitFor(count: 2);

        [$mark, $first, $second] = $this->transport->calls();
        Assert::same($mark, ['method' => 'GET', 'path' => '/api/events/cursor', 'query' => [], 'body' => null]);
        Assert::same($first['query']['since'], 'e.1:1');
        Assert::same($second['query']['from'], $first['query']['from']);
    }

    public function waitForEndsWithTimeoutWhenTheHttpTimeoutHits(): never
    {
        $api = $this->client(new ConnectionFailed('No answer within the timeout.', timedOut: true));

        Expect::exception(WaitTimeout::class)->withMessageContaining('got no answer in time');

        $api->events()->since('e.1:0')->waitFor();
    }

    public function waitForPassesOnAConnectionFailureOtherThanATimeout(): never
    {
        $api = $this->client(new ConnectionFailed('Refused.'));

        Expect::exception(ConnectionFailed::class)->withMessageContaining('Refused.');

        $api->events()->since('e.1:0')->waitFor();
    }

    public function describeListsTheStreamSinceTheMark(): void
    {
        $api = $this->client(
            self::page([], 'e.1:2'),
            self::page([self::event('x', 'other')], 'e.1:2', hasMore: true),
            FakeTransport::error(500, 'Server down.', 'internal'),
        );

        try {
            $api->events()->since('e.1:0')->type('smtp')->waitFor(timeout: 0);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->describe())->endsWith("Since the mark came more than 1 events, matching or not:\n  - smtp x: other");
            Assert::same($this->transport->calls()[1]['query'], ['since' => 'e.1:0', 'limit' => '50', 'order' => 'oldest']);
            Assert::string($waitTimeout->describe())->endsWith('Reading the events since the mark failed: `GET /api/events` failed: Server down.');
        }
    }

    public function clearDeletesTheMatchingEventsInOneRequest(): void
    {
        $api = $this->client(FakeTransport::json(['removed' => 5, 'kept_pinned' => 1]));

        $result = $api->events()->since('e.1:0')->type('var-dump')->clear();

        Assert::same([$result->removed, $result->keptPinned], [5, 1]);
        Assert::same($this->transport->calls(), [[
            'method' => 'DELETE',
            'path' => '/api/events',
            'query' => ['type' => 'var-dump', 'since' => 'e.1:0'],
            'body' => ['keep_pinned' => true],
        ]]);
        // The client's timeout plus the server's scan limit
        Assert::same($this->transport->requests[1]->timeout, 15.0);
    }

    public function clearSendsEveryFilterButPageAndOrder(): void
    {
        $api = $this->client(FakeTransport::json(['removed' => 0]));

        $api->events()
            ->project('shop')
            ->where(['level' => ['error', 'critical']])
            ->match('pay.*')
            ->to(1765102242.5)
            ->clear(includePinned: true);

        Assert::same($this->transport->calls()[0]['query'], [
            'project' => 'shop',
            'where[level]' => ['error', 'critical'],
            'to' => '1765102242.5',
            'match' => 'pay.*',
        ]);
        Assert::same($this->transport->calls()[0]['body'], ['keep_pinned' => false]);
    }

    public function clearAllSendsNoFilter(): void
    {
        $api = $this->client(FakeTransport::json(['removed' => 4]));

        $result = $api->events()->clear(all: true);

        Assert::same([$result->removed, $result->keptPinned], [4, 0]);
        Assert::same($this->transport->calls(), [
            ['method' => 'DELETE', 'path' => '/api/events', 'query' => [], 'body' => ['keep_pinned' => true]],
        ]);
    }

    public function clearAnswerWithoutRemovedIsAProtocolError(): never
    {
        $api = $this->client(FakeTransport::json(['kept_pinned' => 0]));

        Expect::exception(Api\Exception\ProtocolError::class)->withMessageContaining('`removed` of the answer of `DELETE /api/events`');

        $api->events()->clear(all: true);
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
     */
    private static function page(array $events, string $cursor, bool $hasMore = false): Response
    {
        return FakeTransport::page($events, $cursor, $hasMore);
    }

    /**
     * One parameter of the query of every call.
     *
     * @return list<string|list<string>>
     */
    private static function column(FakeTransport $transport, string $name): array
    {
        return \array_column(\array_column($transport->calls(), 'query'), $name);
    }

    /**
     * @param \Closure(Request): Response|Response|\Throwable ...$answers After the settings.
     */
    private function client(\Closure|Response|\Throwable ...$answers): Api
    {
        $this->transport = new FakeTransport(FakeTransport::settings(), ...$answers);

        return Api::create(transport: $this->transport);
    }
}
