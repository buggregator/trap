<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend;

use Buggregator\Trap\Module\Frontend\EventViewApi;
use Buggregator\Trap\Module\Frontend\LongPoll;
use Buggregator\Trap\Module\Frontend\Message\Answer;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\UiEvent;
use Buggregator\Trap\Module\Frontend\TestingApi;
use Buggregator\Trap\Module\Monolog\Frontend\Failure as MonologFailure;
use Buggregator\Trap\Module\Monolog\Module as MonologModule;
use Buggregator\Trap\Module\Sentry\Frontend\Failure as SentryFailure;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Config\Events as EventsConfig;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\ServerRequest;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(TestingApi::class)]
#[Covers(LongPoll::class)]
#[Covers(Answer::class)]
#[Covers(SentryFailure::class)]
#[Covers(MonologFailure::class)]
#[Covers(EventStore::class)]
#[Covers(Since::class)]
#[Test]
final class TestingApiTest
{
    private EventStore $events;
    private Streams $streams;
    private TestingApi $api;

    #[BeforeTest]
    public function createStores(): void
    {
        $this->events = new EventStore();
        $telemetry = new TelemetryStore();
        $this->streams = new Streams($this->events, $telemetry, new LogJournal($this->events, $telemetry));
        $this->api = self::api($this->events, $this->streams, (new ObjectContainer())->get(Modules::class));
    }

    public function testWaitAnswersAStoredEventAtOnce(): void
    {
        $this->events->add(new Event('m1', 'smtp', ['subject' => 'Hi'], 1.0));

        $answer = $this->api->eventsWait(self::request('/api/events/wait?type=smtp'));

        Assert::instanceOf($answer, UiEvent::class);
        Assert::same(self::json($answer)['uuid'], 'm1');
    }

    public function testWaitWithCountAnswersTheNewestEventsTheFirstStoredFirst(): void
    {
        foreach (['a', 'b', 'c'] as $uuid) {
            $this->events->add(new Event($uuid, 'smtp', [], 1.0));
        }
        $this->events->add(new Event('dump', 'var-dump', [], 1.0));

        $answer = $this->api->eventsWait(self::request('/api/events/wait?type=smtp&count=2'));

        Assert::instanceOf($answer, Answer::class);
        Assert::same(\array_column(self::json($answer)['data'], 'uuid'), ['b', 'c']);
    }

    public function testWaitTakesAnyTypeTheFiltersAndTheSearch(): void
    {
        $this->events->add(new Event('info', 'monolog', ['message' => 'Paid'], 1.0, facets: [Facets::LEVEL => ['info']]));
        $this->events->add(new Event('error', 'monolog', ['message' => 'Disk full'], 1.0, 'shop', facets: [Facets::LEVEL => ['error']]));
        $this->events->add(new Event('dump', 'var-dump', [], 1.0));
        $uuid = fn(string $query): string => self::json($this->api->eventsWait(self::request("/api/events/wait?{$query}")))['uuid'];

        Assert::same($uuid('type=*'), 'dump');
        Assert::same($uuid('type=monolog&level=info'), 'info');
        Assert::same($uuid('type=monolog&not.level=info'), 'error');
        Assert::same($uuid('type=*&project=shop'), 'error');
        Assert::same($uuid('type=monolog&q=disk'), 'error');
    }

    public function testWaitTakesTrapsOwnConditionsAndAnswersTheView(): void
    {
        $this->events->add(self::monolog('disk', 'ERROR', 'Disk full'));
        $this->events->add(self::monolog('cache', 'WARNING', 'Cache miss'));
        $this->events->add(new Event('mail', 'smtp', ['subject' => 'Order confirmed'], 1.0));
        $wait = fn(string $query): object => $this->api->eventsWait(self::request("/api/events/wait?{$query}"));

        $answer = self::json($wait('type=smtp&type=monolog&where%5Blevel%5D=error'));
        Assert::same($answer['uuid'], 'disk');
        Assert::same($answer['fields'], ['level' => 'ERROR', 'channel' => 'app']);
        Assert::string($answer['summary'])->contains('Disk full');
        Assert::same(self::json($wait('type=smtp&type=monolog&search=cache'))['uuid'], 'cache');
        Assert::same(self::json($wait('type=smtp&type=var-dump'))['uuid'], 'mail');
        Assert::same(self::json($wait('type=*&match=disk%5Cs%2Bfull'))['uuid'], 'disk');
        Assert::same($wait('type=monolog&where%5Bcolour%5D=red')->httpCode(), 400);
        Assert::same($wait('type=monolog&search=a&match=b')->httpCode(), 400);
    }

    /**
     * Trap's own, as on `/api/events`: the time the events were caught at.
     */
    #[DataSet(['from=1.5', 'late'])]
    #[DataSet(['to=1.5', 'early'])]
    #[DataSet(['from=1970-01-01T00:00:02Z&to=1970-01-01T00:00:03Z', 'late'], 'RFC 3339')]
    public function testWaitTakesTheTimeOfTheEvents(string $query, string $uuid): void
    {
        $this->events->add(new Event('early', 'smtp', [], 1.0));
        $this->events->add(new Event('late', 'smtp', [], 2.0));

        $answer = $this->api->eventsWait(self::request("/api/events/wait?type=smtp&{$query}"));

        Assert::same(self::json($answer)['uuid'], $uuid);
    }

    public function testWaitWithAPatternThatHitsALimitIsRefused(): void
    {
        $this->events->add(self::monolog('long', 'ERROR', \str_repeat('a', 40) . 'b'));

        $answer = self::withBacktrackLimit(fn(): object => $this->api->eventsWait(
            self::request('/api/events/wait?type=monolog&match=(a%2B)%2B$'),
        ));

        Assert::same($answer->httpCode(), 400);
        Assert::string(self::json($answer)['message'])->contains('Backtrack limit exhausted');
        Assert::same(self::json($answer)['kind'], 'limit_exceeded');
    }

    public function testWaitTakesOnlyTheEventsAfterTheCursor(): void
    {
        $this->events->add(new Event('before', 'smtp', [], 1.0));
        $cursor = \rawurlencode($this->streams->cursor()->encode());

        Assert::same($this->api->eventsWait(self::request("/api/events/wait?type=smtp&since={$cursor}"))->httpCode(), 408);

        $this->events->add(new Event('after', 'smtp', [], 1.0));
        Assert::same(self::json($this->api->eventsWait(self::request("/api/events/wait?type=smtp&since={$cursor}")))['uuid'], 'after');
    }

    public function testWaitSuspendsItsFiberUntilTheEventsCome(): void
    {
        $fiber = new \Fiber(fn(): object => $this->api->eventsWait(self::request('/api/events/wait?type=smtp&count=2')));
        $fiber->start();
        $this->events->add(new Event('first', 'smtp', [], 1.0));
        $fiber->resume();
        Assert::false($fiber->isTerminated());

        $this->events->add(new Event('second', 'smtp', [], 1.0));
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same(\array_column(self::json($fiber->getReturn())['data'], 'uuid'), ['first', 'second']);
    }

    public function testWaitEndsWhenTheClientIsGone(): void
    {
        $gone = false;
        $request = self::request('/api/events/wait?type=smtp')
            ->withAttribute(Middleware::DISCONNECTED, static function () use (&$gone): bool {
                return $gone;
            });
        $fiber = new \Fiber(fn(): object => $this->api->eventsWait($request));
        $fiber->start();
        $gone = true;
        $fiber->resume();

        Assert::true($fiber->isTerminated());
        Assert::same($fiber->getReturn()->httpCode(), 408);
    }

    #[DataSet(['', '0 of 1 matching events after 15s'], 'by default')]
    #[DataSet(['&timeout=500ms&count=3', '0 of 3 matching events after 0.5s'])]
    #[DataSet(['&timeout=2', '0 of 1 matching events after 2s'], 'seconds')]
    #[DataSet(['&timeout=1m', '0 of 1 matching events after 60s'])]
    #[DataSet(['&timeout=2h', '0 of 1 matching events after 60s'], 'at most a minute')]
    public function testWaitTimesOutWith408(string $query, string $message): void
    {
        $answer = $this->api->eventsWait(self::request("/api/events/wait?type=smtp{$query}"));

        Assert::instanceOf($answer, Error::class);
        Assert::same(self::json($answer), ['message' => "timeout: {$message}", 'code' => 408, 'kind' => 'timeout']);
    }

    #[DataSet(['', 'type: required, an event type or * for any'])]
    #[DataSet(['type=smtp&limit=1', 'limit: unknown parameter'])]
    #[DataSet(['type=smtp&not.type=x', 'not.type: unknown parameter'])]
    #[DataSet(['type=smtp&project=', 'project: empty, leave it out instead'])]
    #[DataSet(['type=smtp&tag=release', 'tag: "release" is not name:value'])]
    #[DataSet(['type=smtp&not.tag=:x', 'not.tag: ":x" is not name:value'])]
    #[DataSet(['type=smtp&count=0', 'count: a number from 1 to 100'])]
    #[DataSet(['type=smtp&count=101', 'count: a number from 1 to 100'])]
    #[DataSet(['type=smtp&count=2x', 'count: a number from 1 to 100'])]
    #[DataSet(['type=smtp&timeout=0s', 'timeout: a duration like "15s" or "500ms"'])]
    #[DataSet(['type=smtp&timeout=soon', 'timeout: a duration like "15s" or "500ms"'])]
    #[DataSet(["type=smtp&q=%E4", 'q: not UTF-8'])]
    #[DataSet(['type=smtp&since=soon', 'since: not a cursor or a time: "soon" (a cursor, RFC 3339 or Unix seconds)'])]
    #[DataSet(['type=smtp&order=first', 'order: newest or oldest'])]
    #[DataSet(['type=smtp&order=oldest&order=oldest', 'order: newest or oldest'])]
    #[DataSet(['type=smtp&from=soon', 'from: once, as Unix seconds above 0 or an RFC 3339 time, as 2026-12-25T10:00:00Z'])]
    #[DataSet(['type=smtp&to=0', 'to: once, as Unix seconds above 0 or an RFC 3339 time, as 2026-12-25T10:00:00Z'])]
    #[DataSet(['type=smtp&to=1&to=2', 'to: once, as Unix seconds above 0 or an RFC 3339 time, as 2026-12-25T10:00:00Z'])]
    public function testWaitRefusesWhatItCannotRead(string $query, string $message): void
    {
        $answer = $this->api->eventsWait(self::request("/api/events/wait?{$query}"));

        Assert::same(self::json($answer), ['message' => $message, 'code' => 400, 'kind' => 'invalid_argument']);
    }

    public function testWaitForTheOldestChangesGoesOnFromTheLastEventOfTheAnswer(): void
    {
        $this->events->add(new Event('before', 'smtp', [], 9.0));
        $cursor = \rawurlencode($this->streams->cursor()->encode());
        foreach (['late' => 3.0, 'dump' => 2.0, 'early' => 1.0, 'mid' => 2.0] as $uuid => $time) {
            $this->events->add(new Event($uuid, $uuid === 'dump' ? 'var-dump' : 'smtp', [], $time));
        }
        $wait = fn(string $query): array => self::json($this->api->eventsWait(self::request("/api/events/wait?type=smtp&order=oldest&{$query}")));

        $first = $wait("since={$cursor}&count=2");
        Assert::same(\array_column($first['data'], 'uuid'), ['late', 'early']);
        Assert::same(\array_keys($first['data'][0]), \array_keys(self::json($this->api->eventsWait(self::request('/api/events/wait?type=smtp')))));
        Assert::true($first['meta']['has_more']);
        $second = $wait('since=' . \rawurlencode($first['meta']['cursor']));
        Assert::same(\array_column($second['data'], 'uuid'), ['mid']);
        Assert::false($second['meta']['has_more']);
        Assert::same($wait('count=3')['meta']['has_more'], true);
    }

    public function testWaitForTheOldestChangesCarriesTheEventsThatCameIntoIts408(): void
    {
        $cursor = \rawurlencode($this->streams->cursor()->encode());
        $this->events->add(new Event('one', 'smtp', [], 1.0));
        $this->events->add(new Event('gone', 'smtp', [], 1.0));
        $fiber = new \Fiber(fn(): object => $this->api->eventsWait(self::request("/api/events/wait?type=smtp&order=oldest&count=3&timeout=10ms&since={$cursor}")));
        $fiber->start();
        $this->events->delete('gone');
        \usleep(20_000);
        $fiber->resume();
        $answer = $fiber->getReturn();

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 408);
        $body = self::json($answer);
        Assert::same([$body['message'], $body['code']], ['timeout: 1 of 3 matching events after 0.01s', 408]);
        Assert::same(\array_column($body['data'], 'uuid'), ['one']);
        Assert::false($body['meta']['has_more']);
        Assert::same(Cursor::parse($body['meta']['cursor'])->events, $this->events->cursor());
    }

    public function testWaitTellsTheMatchingEventsLeftAtTheTimeout(): void
    {
        $this->events->add(new Event('gone', 'smtp', [], 1.0));
        $fiber = new \Fiber(fn(): object => $this->api->eventsWait(self::request('/api/events/wait?type=smtp&count=2&timeout=10ms')));
        $fiber->start();
        $this->events->delete('gone');
        \usleep(20_000);
        $fiber->resume();

        Assert::same(self::json($fiber->getReturn())['message'], 'timeout: 0 of 2 matching events after 0.01s');
    }

    public function testWaitTakesTagsAndTheirExclusion(): void
    {
        $this->events->add(new Event('beta', 'sentry', [], 1.0, facets: [Facets::TAG_PREFIX . 'release' => ['beta']]));

        Assert::same(self::json($this->api->eventsWait(self::request('/api/events/wait?type=sentry&tag=release:beta')))['uuid'], 'beta');
        Assert::same($this->api->eventsWait(self::request('/api/events/wait?type=sentry&not.tag=release:beta'))->httpCode(), 408);
    }

    public function testNoErrorsIsOkWithoutFailures(): void
    {
        $this->events->add(new Event('warn', 'sentry', ['level' => 'warning', 'message' => 'Slow'], 1.0));
        $this->events->add(new Event('txn', 'sentry', ['type' => 'transaction', 'spans' => []], 1.0));
        $this->events->add(new Event('log', 'monolog', ['level_name' => 'ERROR', 'message' => 'Boom'], 1.0));

        $answer = $this->api->noErrors(self::request('/api/assert/no-errors'));

        Assert::same($answer->httpCode(), 200);
        Assert::same(self::json($answer), ['ok' => true, 'error_count' => 0, 'violations' => []]);
    }

    public function testNoErrorsReportsTheFailuresOfTheKindsAsked(): void
    {
        $this->events->add(new Event('exc', 'sentry', [
            'exception' => ['values' => [['type' => 'LogicException', 'value' => 'Root'], ['type' => 'RuntimeException', 'value' => 'Boom']]],
        ], 1.5, 'shop'));
        $this->events->add(new Event('msg', 'sentry', ['level' => 'fatal', 'message' => 'Out of memory'], 2.0));
        $this->events->add(new Event('log', 'monolog', ['level' => 500, 'channel' => 'app', 'message' => 'Disk full'], 3.0));
        $this->events->add(new Event('info', 'monolog', ['level_name' => 'INFO', 'level' => 200, 'message' => 'Paid'], 4.0));

        $answer = $this->api->noErrors(self::request('/api/assert/no-errors?include=monolog_error,sentry&fail_status=422'));

        Assert::same($answer->httpCode(), 422);
        $json = self::json($answer);
        Assert::same([$json['ok'], $json['error_count']], [false, 3]);
        Assert::same(\array_column($json['violations'], 'message', 'uuid'), [
            'log' => 'app.ERROR: Disk full',
            'msg' => 'Out of memory',
            'exc' => 'RuntimeException: Boom',
        ]);
        Assert::same($json['violations'][2], [
            'source' => 'sentry',
            'uuid' => 'exc',
            'type' => 'sentry',
            'project' => 'shop',
            'timestamp' => 1.5,
            'message' => 'RuntimeException: Boom',
        ]);
        Assert::same(self::json($this->api->noErrors(self::request('/api/assert/no-errors?project=shop')))['error_count'], 1);
    }

    public function testNoErrorsTakesTheFailuresBetweenTheCursors(): void
    {
        $this->events->add(new Event('before', 'sentry', ['message' => 'Old'], 1.0));
        $since = \rawurlencode($this->streams->cursor()->encode());
        $this->events->add(new Event('within', 'sentry', ['message' => 'New'], 1.0));
        $until = \rawurlencode($this->streams->cursor()->encode());
        $this->events->add(new Event('after', 'sentry', ['message' => 'Later'], 1.0));
        $uuids = fn(string $query): array => \array_column(
            self::json($this->api->noErrors(self::request("/api/assert/no-errors?{$query}")))['violations'],
            'uuid',
        );

        Assert::same($uuids("since={$since}&until={$until}"), ['within']);
        Assert::same($uuids("since={$since}"), ['after', 'within']);
        Assert::same($uuids("until={$until}"), ['within', 'before']);
    }

    public function testNoErrorsTakesUntilWithTheEventsStoredAtIt(): void
    {
        $events = new EventStore(clock: static fn(): float => 1_000_000_000.0);
        $telemetry = new TelemetryStore();
        $streams = new Streams($events, $telemetry, new LogJournal($events, $telemetry), static fn(): float => 1_000_000_010.0);
        $api = self::api($events, $streams, (new ObjectContainer())->get(Modules::class));
        $events->add(new Event('at', 'sentry', ['message' => 'Boom'], 1.0));

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors?until=1000000000')))['error_count'], 1);
        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors?until=999999999.9')))['error_count'], 0);
    }

    public function testNoErrorsRefusesUntilBeforeSinceByTheirPlaces(): void
    {
        $until = \rawurlencode($this->streams->cursor()->encode());
        $this->events->add(new Event('e', 'smtp', [], 1.0));
        $since = \rawurlencode($this->streams->cursor()->encode());

        Assert::same(self::json($this->api->noErrors(self::request("/api/assert/no-errors?since={$since}&until={$until}"))), [
            'message' => 'until: earlier than since',
            'code' => 400,
            'kind' => 'invalid_argument',
        ]);
    }

    public function testNoErrorsFindsTheFailuresOfEventsPushedOutByTheLimit(): void
    {
        [$events, $streams, $api] = self::limited(3);
        $uuids = static fn(string $query): array => \array_column(
            self::json($api->noErrors(self::request("/api/assert/no-errors{$query}")))['violations'],
            'uuid',
        );

        $events->add(new Event('pinned', 'smtp', [], 100.0));
        $events->pin('pinned');
        $events->add(new Event('before', 'smtp', [], 101.0));
        $since = '?since=' . \rawurlencode($streams->cursor()->encode());
        // Older than the stored ones: the first to go
        $events->add(new Event('early', 'sentry', ['message' => 'Early'], 50.0));
        $events->add(new Event('error', 'sentry', ['message' => 'Boom'], 102.0));
        $until = '&until=' . \rawurlencode($streams->cursor()->encode());
        foreach (\range(1, 5) as $i) {
            $events->add(new Event("later{$i}", 'smtp', [], 200.0 + $i));
        }
        $events->pin('pinned', false);
        $events->add(new Event('last', 'smtp', [], 300.0));

        Assert::null($events->get('error'));
        Assert::same($uuids($since . $until), ['error', 'early']);
        Assert::same($uuids($since), ['error', 'early']);
        Assert::same($uuids(''), ['error', 'early']);
        Assert::same($uuids('?since=' . \rawurlencode($streams->cursor()->encode())), []);
    }

    public function testNoErrorsRefusesToAnswerWhenTheFailuresOfThePeriodWereTooManyToKeep(): void
    {
        [$events, $streams, $api] = self::limited(1);
        for ($i = 0; $i <= TestingApi::MAX_PUSHED_OUT + 1; ++$i) {
            $events->add(new Event("e{$i}", 'sentry', ['message' => 'Boom'], (float) $i));
        }
        $since = '?since=' . \rawurlencode($streams->cursor()->encode());
        $events->add(new Event('new', 'sentry', ['message' => 'Boom'], 5000.0));

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors'))), [
            'message' => 'more than 1000 failures of events pushed out by the events limit, some of them in the period: '
                . 'raise maxEvents in trap.xml, or check a shorter period',
            'code' => 409,
            'kind' => 'limit_exceeded',
        ]);
        Assert::same(self::json($api->noErrors(self::request("/api/assert/no-errors{$since}")))['error_count'], 1);
    }

    public function testNoErrorsForgetsTheKeptFailuresOnAClearOfAllEvents(): void
    {
        [$events, , $api] = self::limited(1);
        for ($i = 0; $i <= TestingApi::MAX_PUSHED_OUT + 1; ++$i) {
            $events->add(new Event("e{$i}", 'sentry', ['message' => 'Boom'], (float) $i));
        }
        Assert::same($api->noErrors(self::request('/api/assert/no-errors'))->httpCode(), 409);

        $events->clear();

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors'))), [
            'ok' => true,
            'error_count' => 0,
            'violations' => [],
        ]);
    }

    public function testNoErrorsCountsOnceAFailureThatComesAgainAndIsPushedOutAtOnce(): void
    {
        [$events, , $api] = self::limited(1);
        $events->add(new Event('again', 'sentry', ['message' => 'Boom'], 1.0));
        $events->add(new Event('dump', 'var-dump', [], 2.0));
        $events->add(new Event('again', 'sentry', ['message' => 'Boom'], 0.5));

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors')))['error_count'], 1);
    }

    public function testNoErrorsForgetsTheKeptFailuresOnAClearOfAllButPinnedEvents(): void
    {
        [$events, , $api] = self::limited(2);
        $events->add(new Event('pinned', 'smtp', [], 10.0));
        $events->pin('pinned');
        $events->add(new Event('error', 'sentry', ['message' => 'Boom'], 1.0));
        $events->add(new Event('dump', 'var-dump', [], 2.0));
        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors')))['error_count'], 1);

        $events->forgetPushedOut();

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors')))['error_count'], 0);
    }

    public function testNoErrorsCountsOnceAPushedOutFailureThatComesAgain(): void
    {
        [$events, , $api] = self::limited(1);
        $events->add(new Event('again', 'sentry', ['message' => 'Boom'], 1.0));
        $events->add(new Event('dump', 'var-dump', [], 2.0));
        $events->add(new Event('again', 'sentry', ['message' => 'Boom'], 3.0));

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors')))['error_count'], 1);
    }

    public function testNoErrorsRefusesOnlyTheKindsWhoseFailuresWereDropped(): void
    {
        [$events, , $api] = self::limited(1);
        for ($i = 0; $i <= TestingApi::MAX_PUSHED_OUT + 1; ++$i) {
            $events->add(new Event("e{$i}", 'monolog', ['level_name' => 'ERROR', 'message' => 'Disk full'], (float) $i + 1));
        }
        // Older than the stored one: pushed out as it comes, the last kept
        $events->add(new Event('sentry', 'sentry', ['message' => 'Boom'], 0.5));

        Assert::same($api->noErrors(self::request('/api/assert/no-errors?include=monolog_error'))->httpCode(), 409);
        Assert::same(\array_column(
            self::json($api->noErrors(self::request('/api/assert/no-errors')))['violations'],
            'uuid',
        ), ['sentry']);
    }

    public function testFailingWatcherDoesNotStopTheStore(): void
    {
        $config = new EventsConfig();
        $config->maxEvents = 1;
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERY_VERBOSE);
        $events = new EventStore($config, new Logger($output));
        $events->watchPushOut(
            static fn(): never => throw new \RuntimeException('Odd payload'),
            static fn(): never => throw new \RuntimeException('Odd forget'),
        );
        $events->add(new Event('first', 'smtp', [], 1.0));
        $events->add(new Event('second', 'smtp', [], 2.0));
        $events->clear();
        $logged = $output->fetch();

        Assert::same(\count($events), 0);
        Assert::string($logged)->contains('Event store push out watcher failed');
        Assert::string($logged)->contains('Odd payload');
        Assert::string($logged)->contains('Odd forget');
    }

    #[DataSet(['WARNING'])]
    #[DataSet(['Info'])]
    public function testNoErrorsTakesTheCleanLevelsOfSentryInAnyCase(string $level): void
    {
        $this->events->add(new Event('e', 'sentry', ['level' => $level, 'message' => 'Slow'], 1.0));

        Assert::same(self::json($this->api->noErrors(self::request('/api/assert/no-errors')))['ok'], true);
    }

    public function testNoErrorsTakesTheMessageOfASentryErrorWithAnEmptyException(): void
    {
        $this->events->add(new Event('e', 'sentry', [
            'exception' => ['values' => [['type' => '', 'value' => '']]],
            'message' => 'Payment failed',
        ], 1.0));
        $this->events->add(new Event('bare', 'sentry', ['exception' => ['values' => [['type' => '']]]], 1.0));

        Assert::same(\array_column(self::json($this->api->noErrors(self::request('/api/assert/no-errors')))['violations'], 'message'), [
            'Sentry error without a message',
            'Payment failed',
        ]);
    }

    public function testNoErrorsListsAtMostHundredViolationsAndCutsTheirMessages(): void
    {
        for ($i = 0; $i < 101; ++$i) {
            $this->events->add(new Event("e{$i}", 'sentry', ['message' => \str_repeat('я', 501)], 1.0));
        }

        $json = self::json($this->api->noErrors(self::request('/api/assert/no-errors')));

        Assert::same([$json['error_count'], \count($json['violations'])], [101, 100]);
        Assert::same($json['violations'][0]['message'], \str_repeat('я', 500) . '…');
    }

    #[DataSet(['include=sentry,proxy', 'include: "proxy" is not one of sentry, monolog_error, proxy_5xx'])]
    #[DataSet(['include=proxy_5xx', 'include: proxy_5xx cannot be checked, Trap has no HTTP proxy'])]
    #[DataSet(['include=', 'include: empty, leave it out instead'])]
    #[DataSet(['window=1h', 'window: unknown parameter'])]
    #[DataSet(['fail_status=200', 'fail_status: an HTTP status from 400 to 599'])]
    #[DataSet(['fail_status=600', 'fail_status: an HTTP status from 400 to 599'])]
    #[DataSet(['fail_status=4xx', 'fail_status: an HTTP status from 400 to 599'])]
    #[DataSet(['until=soon', 'until: not a cursor or a time: "soon" (a cursor, RFC 3339 or Unix seconds)'])]
    #[DataSet(['since=1000000002&until=1000000001', 'until: earlier than since'])]
    public function testNoErrorsRefusesWhatItCannotRead(string $query, string $message): void
    {
        $answer = $this->api->noErrors(self::request("/api/assert/no-errors?{$query}"));

        Assert::same(self::json($answer), ['message' => $message, 'code' => 400, 'kind' => 'invalid_argument']);
    }

    public function testNoErrorsRefusesAKindWhoseModuleIsOff(): void
    {
        $container = new ObjectContainer();
        $api = self::api($this->events, $this->streams, $container->make(Modules::class, ['list' => [MonologModule::class]]));

        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors'))), [
            'message' => 'include: sentry cannot be checked, its module is off',
            'code' => 400,
            'kind' => 'invalid_argument',
        ]);
        Assert::same(self::json($api->noErrors(self::request('/api/assert/no-errors?include=monolog_error')))['ok'], true);
    }

    /**
     * @param positive-int $maxEvents
     * @return array{EventStore, Streams, TestingApi}
     */
    private static function limited(int $maxEvents): array
    {
        $config = new EventsConfig();
        $config->maxEvents = $maxEvents;
        $events = new EventStore($config);
        $telemetry = new TelemetryStore();
        $streams = new Streams($events, $telemetry, new LogJournal($events, $telemetry));

        return [$events, $streams, self::api($events, $streams, (new ObjectContainer())->get(Modules::class))];
    }

    private static function api(EventStore $events, Streams $streams, Modules $modules): TestingApi
    {
        return new TestingApi($events, $streams, new ObjectContainer(), $modules, self::views($events, $modules));
    }

    private static function monolog(string $uuid, string $level, string $message): Event
    {
        return new Event($uuid, 'monolog', [
            'message' => $message,
            'level_name' => $level,
            'channel' => 'app',
            'context' => [],
            'extra' => [],
        ], 1.0);
    }

    /**
     * Without JIT the limit is of backtracking: the error is the same on every platform.
     */
    private static function withBacktrackLimit(\Closure $call): mixed
    {
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');
        try {
            return $call();
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }
    }

    private static function views(EventStore $events, Modules $modules): EventViewApi
    {
        $container = new ObjectContainer();
        $container->set($events);
        $container->set($modules);

        return $container->get(EventViewApi::class);
    }

    private static function request(string $uri): ServerRequest
    {
        return new ServerRequest('GET', $uri);
    }

    private static function json(\JsonSerializable $message): array
    {
        return \json_decode(\json_encode($message, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
    }
}
