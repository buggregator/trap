<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend;

use Buggregator\Trap\Module\Frontend\Config\Frontend;
use Buggregator\Trap\Module\Frontend\EventViewApi;
use Buggregator\Trap\Module\Frontend\Http\Router;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\UiEvent;
use Buggregator\Trap\Module\Frontend\Service;
use Buggregator\Trap\Module\Frontend\UiControllers;
use Buggregator\Trap\Module\HttpDump\Frame as HttpFrame;
use Buggregator\Trap\Module\HttpDump\Frontend\Mapper as HttpDumpMapper;
use Buggregator\Trap\Module\HttpDump\Frontend\Payload as HttpDumpPayload;
use Buggregator\Trap\Module\XDebug\Debugger;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Config\TcpPorts;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Previewable;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\StoreListener;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Cron\CheckInMessage;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(Service::class)]
#[Covers(UiEvent::class)]
#[Covers(Event::class)]
#[Test]
final class ServiceTest
{
    public function testEventWithoutProjectBelongsToDefaultOne(): void
    {
        $event = new Event('a1', 'smtp', [], 1.0);

        Assert::same($event->jsonSerialize()['project'], 'default');
        Assert::same((new Event('a2', 'smtp', [], 1.0, project: ''))->projectKey(), 'default');
        Assert::same((new Event('a3', 'smtp', [], 1.0, project: 'shop'))->projectKey(), 'shop');
    }

    public function testProjectsListDefaultFirstAndProjectsOfEvents(): void
    {
        [$service] = self::service();

        Assert::same(self::json($service->projects())['data'], [
            ['name' => 'Default', 'key' => 'default', 'is_default' => true],
            ['name' => 'shop', 'key' => 'shop', 'is_default' => false],
        ]);
    }

    public function testProjectsListProjectsOfCronMonitorsToo(): void
    {
        $telemetry = new TelemetryStore();
        $batch = new Batch('jobs');
        $batch->checkIns[] = new CheckInMessage('jobs', 'backup', '', 'ok', 1.0);
        $telemetry->add($batch);
        $service = new Service(new Logger(), new EventStore(), self::modules(), new Frontend(), new TcpPorts(), new ObjectContainer(), $telemetry);

        Assert::same(\array_column(self::json($service->projects())['data'], 'key'), ['default', 'jobs']);
    }

    public function testPreviewFiltersEventsByProject(): void
    {
        [$service] = self::service();

        Assert::same(self::uuids($service->eventsList('shop')), ['s1']);
        Assert::same(self::uuids($service->eventsList('default')), ['d2', 'd1']);
        Assert::same(self::uuids($service->eventsList()), ['d2', 's1', 'd1']);
    }

    public function testPreviewTakesEventsOfWindowAndLimit(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('old', 'smtp', [], \microtime(true) - 7200));
        $storage->add(new Event('new', 'smtp', [], \microtime(true) - 60));
        $storage->add(new Event('newest', 'smtp', [], \microtime(true)));
        $service = self::create($storage);

        Assert::same(self::uuids($service->eventsList('default', '1h')), ['newest', 'new']);
        Assert::same(self::uuids($service->eventsList('default', 'all')), ['newest', 'new', 'old']);
        Assert::same(self::uuids($service->eventsList('default', limit: '1')), ['newest']);
    }

    public function testPreviewOfHttpRequestTakesTheFiltersOfItsQuery(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('l1', 'monolog', [], 1.0, facets: ['level' => ['info']]));
        $storage->add(new Event('l2', 'monolog', [], 2.0, facets: ['level' => ['error']]));
        $storage->add(new Event('d1', 'smtp', [], 3.0));
        $service = self::create($storage);
        $request = static fn(string $query): ServerRequest => new ServerRequest('GET', "/api/events/preview?{$query}");

        Assert::same(self::uuids($service->eventsList(__request: $request('type=monolog'))), ['l2', 'l1']);
        Assert::same(self::uuids($service->eventsList(__request: $request('level=info&level=error'))), ['l2', 'l1']);
        Assert::same(self::uuids($service->eventsList(__request: $request('not.level=error'))), ['d1', 'l1']);
        Assert::same(self::json($service->eventsList(__request: $request('type=monolog&limit=1')))['data'][0]['facets'], [
            'level' => ['error'],
        ]);
        Assert::same(self::json($service->eventsFacets($request('type=monolog'))), [
            'data' => ['level' => [['value' => 'error', 'count' => 1], ['value' => 'info', 'count' => 1]]],
            'keys' => ['level'],
        ]);
        Assert::same(self::json($service->eventsHistogram(60, $request('type=monolog')))['data'][0]['count'], 2);
        Assert::same($service->eventsHistogram(0)->httpCode(), 400);

        $container = new ObjectContainer();
        $container->set($service);
        $container->set($container->make(Modules::class, ['list' => []]));
        $router = new Router(new Logger(), $container->get(UiControllers::class));
        $response = $router->handle(
            new ServerRequest('GET', '/api/events/histogram?type=monolog&bucket=31622401'),
            static fn(): never => throw new \LogicException('Not routed'),
        );
        Assert::same($response->getStatusCode(), 400);
        Assert::string((string) $response->getBody())->contains('bucket');
    }

    public function testListTakesTheEventsAfterACursorAndAnswersTheNextOne(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('before', 'smtp', [], \microtime(true)));
        $service = self::create($storage);
        $cursor = $service->eventsCursor();
        $storage->add(new Event('after', 'smtp', [], \microtime(true) - 3600));
        $list = static fn(string $query): mixed => $service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}"));

        Assert::same(\preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z~[0-9a-f]{8}\.1\.0\.0$/', $cursor['cursor']), 1);
        Assert::true(\abs($cursor['timestamp'] - \microtime(true)) < 5.0);
        Assert::same(self::uuids($list('since=' . \rawurlencode($cursor['cursor']))), ['after']);
        $next = self::json($list(''))['meta']['cursor'];
        Assert::same(self::uuids($list('since=' . \rawurlencode($next))), []);
        // By time, what the store took since then, whatever the time of the event
        Assert::same(self::uuids($list('since=' . (\time() - 60))), ['before', 'after']);
        Assert::same(self::uuids($list('since=' . (\time() - 60) . '&type=none')), []);
    }

    public function testCursorIsOfTheStreamsOfTrapWithItsTimeInMicroseconds(): void
    {
        $events = new EventStore();
        $telemetry = new TelemetryStore();
        $streams = new Streams($events, $telemetry, new LogJournal($events, $telemetry), static fn(): float => 1_000_000_000.1234567);
        $service = new Service(new Logger(), $events, self::modules(), new Frontend(), new TcpPorts(), new ObjectContainer(), $telemetry, $streams);

        Assert::same($service->eventsCursor(), [
            'cursor' => "2001-09-09T01:46:40.123457Z~{$streams->process}.0.0.0",
            'timestamp' => 1_000_000_000.123457,
        ]);
    }

    public function testListAnswersTheSummaryAndFieldsAndTakesTrapsOwnConditions(): void
    {
        $storage = new EventStore();
        $storage->add(self::monolog('disk', 'ERROR', 'Disk full'));
        $storage->add(self::monolog('cache', 'WARNING', 'Cache miss'));
        $storage->add(new Event('mail', 'smtp', ['subject' => 'Order confirmed'], 1.0));
        $service = self::withViews($storage);
        $list = static fn(string $query, string $path = '/api/events'): array => self::json(
            $service->eventsList(__request: new ServerRequest('GET', "{$path}?{$query}")),
        );

        $disk = $list('where%5Blevel%5D=error')['data'];
        Assert::same(\array_column($disk, 'uuid'), ['disk']);
        Assert::same($disk[0]['fields'], ['level' => 'ERROR', 'channel' => 'app']);
        Assert::string($disk[0]['summary'])->contains('Disk full');
        Assert::same(\array_column($list('search=cache')['data'], 'uuid'), ['cache']);
        Assert::same(\array_column($list('match=disk%5Cs%2Bfull')['data'], 'uuid'), ['disk']);
        $all = \array_column($list('type=smtp&type=monolog&project=default&project=shop')['data'], 'uuid');
        \sort($all);
        Assert::same($all, ['cache', 'disk', 'mail']);
        Assert::false(isset($list('', '/api/events/preview')['data'][0]['summary']));
        Assert::false(isset(self::json($service->eventsList())['data'][0]['summary']));
        Assert::string(self::json($service->eventShow('disk'))['summary'])->contains('Disk full');
    }

    public function testListRefusesConditionsItCannotRead(): void
    {
        $storage = new EventStore();
        $storage->add(self::monolog('long', 'ERROR', \str_repeat('a', 40) . 'b'));
        $service = self::withViews($storage);
        $list = static fn(string $query): object => $service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}"));

        Assert::same($list('where%5Bcolour%5D=red')->httpCode(), 400);
        Assert::same($list('where%5Bcolour%5D=red')->jsonSerialize()['kind'], 'invalid_argument');
        Assert::same($list('search=a&match=b')->httpCode(), 400);
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');
        try {
            $failed = $list('match=(a%2B)%2B$');
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }
        Assert::same($failed->httpCode(), 400);
        Assert::same($failed->jsonSerialize()['kind'], 'limit_exceeded');
    }

    public function testListOfTheOldestChangesGoesOnFromTheLastListedEvent(): void
    {
        $storage = new EventStore();
        foreach (['late' => 3.0, 'early' => 1.0, 'mid' => 2.0] as $uuid => $time) {
            $storage->add(new Event($uuid, 'smtp', [], $time));
        }
        $service = self::create($storage);
        $list = static fn(string $query): array => self::json($service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}")));

        $first = $list('order=oldest&limit=2');
        Assert::same(\array_column($first['data'], 'uuid'), ['late', 'early']);
        Assert::true($first['meta']['has_more']);
        $second = $list('order=oldest&limit=2&since=' . \rawurlencode($first['meta']['cursor']));
        Assert::same(\array_column($second['data'], 'uuid'), ['mid']);
        Assert::false($second['meta']['has_more']);

        $storage->add(new Event('late', 'smtp', ['updated' => true], 3.0));
        $third = $list('order=oldest&since=' . \rawurlencode($second['meta']['cursor']));
        Assert::same(\array_column($third['data'], 'uuid'), ['late']);
    }

    public function testListOfTheOldestChangesThatTakesThemAllAnswersTheCursorOfNow(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('mail', 'smtp', [], 1.0));
        $storage->add(new Event('dump', 'var-dump', [], 2.0));
        $service = self::create($storage);
        $list = static fn(string $query): array => self::json($service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}")));

        $all = $list('order=oldest&type=smtp&limit=5');
        Assert::same(\array_column($all['data'], 'uuid'), ['mail']);
        Assert::same(Cursor::parse($all['meta']['cursor'])->events, $storage->cursor());
        $none = $list('order=oldest&since=' . \rawurlencode($all['meta']['cursor']));
        Assert::same([$none['data'], $none['meta']['has_more']], [[], false]);
        Assert::same(Cursor::parse($none['meta']['cursor'])->events, $storage->cursor());
    }

    public function testListTellsWhetherTheLimitLeftOutMore(): void
    {
        [$service] = self::service();
        $list = static fn(string $query): array => self::json($service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}")))['meta'];

        Assert::true($list('limit=2')['has_more']);
        Assert::false($list('limit=3')['has_more']);
        Assert::false($list('order=newest')['has_more']);
        // The feed tells of no more: it would check every other event for one
        Assert::same(\array_keys(self::json($service->eventsList(__request: new ServerRequest('GET', '/api/events/preview?limit=1')))['meta']), ['cursor', 'grid']);
        Assert::same(self::uuids($service->eventsList(__request: new ServerRequest('GET', '/api/events/preview?limit=2'))), ['d2', 's1']);
    }

    #[DataSet(['order=first', 'order: newest or oldest'])]
    #[DataSet(['order=oldest&order=newest', 'order: newest or oldest'])]
    #[DataSet(['order=oldest&page=2', 'not by offset or page'])]
    #[DataSet(['order=oldest&offset=0', 'not by offset or page'])]
    public function testListRefusesAnOrderItCannotTake(string $query, string $message): void
    {
        [$service] = self::service();
        $answer = $service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}"));

        Assert::instanceOf($answer, Error::class);
        Assert::same($answer->httpCode(), 400);
        Assert::string($answer->message)->contains($message);
    }

    public function testListRefusesSinceItCannotRead(): void
    {
        $service = self::create(new EventStore());

        foreach (['since=', 'since[]=1', 'since=soon', 'since=' . (\time() + 3600)] as $query) {
            $answer = $service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}"));
            Assert::instanceOf($answer, Error::class);
            Assert::same($answer->httpCode(), 400);
        }
    }

    public function testListTakesBoundsAndPagesAsBuggregatorServer(): void
    {
        $storage = new EventStore();
        foreach ([1, 2, 3, 4] as $i) {
            $storage->add(new Event("e{$i}", 'smtp', [], 1_000_000_000.0 + $i));
        }
        $service = self::create($storage);
        $list = static fn(string $query): array => self::uuids($service->eventsList(__request: new ServerRequest('GET', "/api/events?{$query}")));

        Assert::same($list('from=1000000002&to=1000000003'), ['e3', 'e2']);
        Assert::same($list('from=2001-09-09T01:46:43Z'), ['e4', 'e3']);
        Assert::same($list('to=1000000002&window=1h'), ['e2', 'e1']);
        Assert::same($list('limit=1&page=3'), ['e2']);
        Assert::same($list('limit=1&page=3&offset=0'), ['e4']);
        // Not read as a time, as in buggregator/server: the bound stays unset
        Assert::same($list('from=yesterday&limit=1'), ['e4']);
        Assert::same($list('from=2001-02-30&limit=1'), ['e4']);
        Assert::same($list('from=z&to=now&limit=1'), ['e4']);
        Assert::same($list('page=3&limit=9223372036854775807'), []);
    }

    public function testEventsHaveTheirPinState(): void
    {
        [$service] = self::service();
        $service->eventPin('d1');

        Assert::same(\array_column(self::json($service->eventsList())['data'], 'is_pinned', 'uuid'), [
            'd2' => false,
            's1' => false,
            'd1' => true,
        ]);

        $service->eventUnpin('d1');
        Assert::false(self::json($service->eventShow('d1'))['is_pinned']);
    }

    public function testPinOfMissingEventIsNotFound(): void
    {
        [$service] = self::service();

        Assert::same($service->eventPin('missing')->httpCode(), 404);
        Assert::same($service->eventUnpin('missing')->httpCode(), 404);
    }

    public function testSentryErrorIsFoundByItsSentryEventId(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('0198c2d4-7a54-7b81-9b8e-3cf7c6c3a6b1', 'sentry', ['event_id' => '5a9d3b2c1e4f4a6b8c7d0e1f2a3b4c5d'], 1.0));
        $service = self::create($storage);

        $event = self::json($service->eventShow('5A9D3B2C-1E4F-4A6B-8C7D-0E1F2A3B4C5D'));

        Assert::same($event['uuid'], '0198c2d4-7a54-7b81-9b8e-3cf7c6c3a6b1');
    }

    public function testSentryErrorIsPinnedAndDeletedByItsSentryEventId(): void
    {
        $storage = new EventStore();
        $uuid = '0198c2d4-7a54-7b81-9b8e-3cf7c6c3a6b1';
        $storage->add(new Event($uuid, 'sentry', ['event_id' => '5a9d3b2c1e4f4a6b8c7d0e1f2a3b4c5d'], 1.0));
        $storage->add(new Event('0198c2d4-0000-7b81-9b8e-3cf7c6c3a6b1', 'sentry', ['event_id' => 'ffff0000ffff0000ffff0000ffff0000'], 2.0));
        $service = self::create($storage);

        Assert::same($service->eventPin('5a9d3b2c-1e4f-4a6b-8c7d-0e1f2a3b4c5d')->httpCode(), 200);
        Assert::true($storage->isPinned($uuid));
        Assert::same($service->eventUnpin('5a9d3b2c1e4f4a6b8c7d0e1f2a3b4c5d')->httpCode(), 200);
        Assert::false($storage->isPinned($uuid));

        $service->eventDelete('5A9D3B2C1E4F4A6B8C7D0E1F2A3B4C5D');
        Assert::null($storage->get($uuid));

        $service->eventsDelete(uuids: ['ffff0000ffff0000ffff0000ffff0000']);
        Assert::count($storage, 0);
    }

    public function testEmptySentryEventIdFindsNoEvent(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('0198c2d4-7a54-7b81-9b8e-3cf7c6c3a6b1', 'sentry', ['event_id' => ''], 1.0));

        Assert::same(self::create($storage)->eventShow('--')->httpCode(), 404);
    }

    public function testMissingEventIsNotFound(): void
    {
        [$service] = self::service();

        Assert::instanceOf($service->eventShow('missing'), Error::class);
        Assert::same($service->eventShow('missing')->httpCode(), 404);
    }

    public function testClearOfAllButPinnedForgetsThePushedOutEventsAndAFilteredOneDoesNot(): void
    {
        [$service, $storage] = self::service();
        $storage->pin('d1');
        $forgot = 0;
        $storage->watchPushOut(static fn() => null, static function () use (&$forgot): void {
            ++$forgot;
        });

        $service->eventsDelete(type: 'smtp', keep_pinned: true);
        Assert::same($forgot, 0);
        $service->eventsDelete(keep_pinned: true);
        Assert::same($forgot, 1);
        $service->eventsDelete();
        Assert::same($forgot, 2);
    }

    public function testDeletesEventsOfProject(): void
    {
        [$service, $storage] = self::service();

        $service->eventsDelete(project: 'default');

        Assert::same(\array_keys(\iterator_to_array($storage)), ['s1']);
    }

    public function testDeletesEventsOfTypeInProject(): void
    {
        [$service, $storage] = self::service();

        $service->eventsDelete(type: 'smtp', project: 'default');

        Assert::same(\array_keys(\iterator_to_array($storage)), ['d2', 's1']);
    }

    public function testDeletesListedEventsWhateverTheProject(): void
    {
        [$service, $storage] = self::service();

        $service->eventsDelete(uuids: ['s1', 'd1'], project: 'default');

        Assert::same(\array_keys(\iterator_to_array($storage)), ['d2']);
    }

    public function testClearKeepsPinnedEventsWhenAsked(): void
    {
        [$service, $storage] = self::service();
        $service->eventPin('d1');
        $service->eventPin('s1');

        $service->eventsDelete(project: 'default', keep_pinned: true);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['s1', 'd1']);

        $service->eventsDelete(keep_pinned: true);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['s1', 'd1']);

        $service->eventsDelete(project: 'default');
        Assert::same(\array_keys(\iterator_to_array($storage)), ['s1']);
    }

    public function testPinAndUnpinTellTheEventAsTheStoreKeepsIt(): void
    {
        [$service] = self::service();

        Assert::same(self::json($service->eventPin('d1')), ['code' => 200, 'status' => true, 'uuid' => 'd1', 'is_pinned' => true]);
        Assert::same(self::json($service->eventUnpin('d1'))['is_pinned'], false);
        Assert::same($service->eventPin('gone')->httpCode(), 404);
    }

    public function testDeleteOfAnEventTellsWhetherItWasThere(): void
    {
        [$service] = self::service();

        Assert::same(self::json($service->eventDelete('d1')), ['code' => 200, 'status' => true, 'deleted' => 1]);
        Assert::same(self::json($service->eventDelete('d1'))['deleted'], 0);
    }

    public function testDeleteOfEventsTellsTheRemovedAndTheKeptPinned(): void
    {
        [$service, $storage] = self::service();
        $service->eventPin('d1');

        Assert::same(self::cleared($service->eventsDelete(project: 'default', keep_pinned: true)), [1, 1]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['s1', 'd1']);
        Assert::same(self::cleared($service->eventsDelete()), [2, 0]);
        Assert::same(\count($storage), 0);
    }

    public function testDeleteOfListedEventsKeepsThePinnedWhenAsked(): void
    {
        [$service, $storage] = self::service();
        $service->eventPin('d1');

        Assert::same(self::cleared($service->eventsDelete(['d1', 's1', 'gone'], keep_pinned: true)), [1, 1]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['d2', 'd1']);
    }

    public function testDeleteOfEventsTakesTheFiltersOfTheQuery(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('info', 'monolog', [], 1.0, facets: ['level' => ['info']]));
        $storage->add(new Event('error', 'monolog', [], 2.0, facets: ['level' => ['error']]));
        $storage->add(new Event('mail', 'smtp', [], 3.0));
        $service = self::create($storage);
        $delete = static fn(string $query, string $body = ''): mixed => $service->eventsDelete(
            __request: new ServerRequest('DELETE', "/api/events?{$query}", [], $body),
        );

        Assert::same(self::cleared($delete('level=error')), [1, 0]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['mail', 'info']);

        $cursor = $service->eventsCursor()['cursor'];
        $storage->add(new Event('later', 'smtp', [], 0.5));
        Assert::same(self::cleared($delete('since=' . \rawurlencode($cursor))), [1, 0]);
        Assert::same(self::cleared($delete('type=smtp&type=monolog', '{"keep_pinned":true}')), [2, 0]);
        Assert::same(\count($storage), 0);
    }

    public function testDeleteOfEventsOverHttpReadsTheBody(): void
    {
        $request = static fn(string $body): ServerRequest => new ServerRequest('DELETE', '/api/events', [], $body);
        [$service, $storage] = self::service();

        Assert::same(self::cleared($service->eventsDelete(__request: $request('{"type":"smtp"}'))), [2, 0]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['d2']);

        [$service, $storage] = self::service();
        $service->eventPin('d1');
        Assert::same(self::cleared($service->eventsDelete(__request: $request(" {}\n"))), [3, 0]);

        [$service] = self::service();
        Assert::same(self::cleared($service->eventsDelete(__request: $request(" \n"))), [3, 0]);
    }

    public function testDeleteOfEventsUntilAMomentKeepsWhatTrapStoredLater(): void
    {
        $now = 100.0;
        $storage = new EventStore(clock: static function () use (&$now): float {
            return $now;
        });
        // The times of the events are older still: the time Trap stored them decides
        $storage->add(new Event('a', 'smtp', [], 1.0));
        $now = 200.0;
        $storage->add(new Event('b', 'smtp', [], 1.0));
        $now = 300.0;
        $storage->add(new Event('c', 'var-dump', [], 1.0));
        $service = self::create($storage);
        $request = static fn(string $body): ServerRequest => new ServerRequest('DELETE', '/api/events', [], $body);

        Assert::same(self::cleared($service->eventsDelete(__request: $request('{"uuids":["a","c"],"until":250}'))), [1, 0]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['b', 'c']);
        Assert::same(self::cleared($service->eventsDelete(__request: $request('{"keep_pinned":true,"until":250.5}'))), [1, 0]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['c']);
        Assert::same(self::cleared($service->eventsDelete(__request: $request('{"until":"1970-01-01T00:05:00Z"}'))), [1, 0]);
        Assert::same(\count($storage), 0);
    }

    public function testDeleteOfAllClearsTheStoreAndOfTheRestDeletesEachListedOneOnItsOwn(): void
    {
        [$service, $storage] = self::service();
        $listener = new class implements StoreListener {
            /** @var list<string> */
            public array $calls = [];

            public function added(Record $record): void {}

            public function updated(Record $record, Record $previous): void {}

            public function deleted(Record $record, bool $bulk = false): void
            {
                $this->calls[] = ($bulk ? 'bulk ' : 'one ') . $record->event->uuid;
            }

            public function cleared(): void
            {
                $this->calls[] = 'cleared';
            }
        };
        $storage->listen($listener);
        $forgot = 0;
        $storage->watchPushOut(static function (): void {}, static function () use (&$forgot): void {
            ++$forgot;
        });

        $service->eventsDelete(['s1']);
        $service->eventsDelete(__request: new ServerRequest('DELETE', '/api/events?type=var-dump'));
        Assert::same([$listener->calls, $forgot], [['one s1', 'bulk d2'], 0]);

        $service->eventsDelete(keep_pinned: true);
        Assert::same([$listener->calls, $forgot], [['one s1', 'bulk d2', 'bulk d1'], 1]);

        $storage->add(new Event('d3', 'smtp', [], 4.0));
        $service->eventsDelete();
        Assert::same(\end($listener->calls), 'cleared');
    }

    public function testDeleteOfEventsRefusesAPatternThatHitsALimit(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('long', 'monolog', [
            'message' => \str_repeat('a', 40) . 'b',
            'level_name' => 'ERROR',
            'channel' => 'app',
            'context' => [],
            'extra' => [],
        ], 1.0));
        $container = new ObjectContainer();
        $container->set($storage);
        $service = new Service(new Logger(), $storage, self::modules(), new Frontend(), new TcpPorts(), $container);
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');

        try {
            $answer = $service->eventsDelete(__request: new ServerRequest('DELETE', '/api/events?match=(a%2B)%2B$'));
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }

        Assert::same($answer->httpCode(), 400);
        Assert::same($answer->jsonSerialize()['kind'], 'limit_exceeded');
        Assert::same(\count($storage), 1);
    }

    public function testDeleteOfEventsTakesAWindowAndExclusions(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('old', 'monolog', [], \microtime(true) - 7200, facets: ['level' => ['error']]));
        $storage->add(new Event('new', 'monolog', [], \microtime(true), facets: ['level' => ['info']]));
        $storage->add(new Event('mail', 'smtp', [], \microtime(true)));
        $service = self::create($storage);
        $delete = static fn(string $query): mixed => $service->eventsDelete(
            __request: new ServerRequest('DELETE', "/api/events?{$query}"),
        );

        Assert::same(self::cleared($delete('window=1h&type=none')), [0, 0]);
        Assert::same(self::cleared($delete('window=1h&not.level=info')), [1, 0]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['new', 'old']);
        Assert::same(self::cleared($delete('window=1h')), [1, 0]);
        Assert::same(\array_keys(\iterator_to_array($storage)), ['old']);
        Assert::same(self::cleared($delete('window=all')), [1, 0]);
        Assert::same(\count($storage), 0);
    }

    #[DataSet(['limit=1', ''], 'a page')]
    #[DataSet(['order=oldest', ''], 'an order')]
    #[DataSet(['foo=bar', ''], 'an unknown filter')]
    #[DataSet(['since=soon', ''], 'a since of no time')]
    #[DataSet(['since=1&since=2', ''], 'since twice')]
    #[DataSet(['', '{"since":"x"}'], 'a filter in the body')]
    #[DataSet(['', '{"type":5}'], 'a type of a number')]
    #[DataSet(['', '{"project":[]}'], 'a project of a list')]
    #[DataSet(['', '{"uuids":"d1"}'], 'uuids of a string')]
    #[DataSet(['', '{"uuids":[]}'], 'uuids of an empty list')]
    #[DataSet(['', '{"uuids":{"a":"d1"}}'], 'uuids of an object')]
    #[DataSet(['', '5'], 'a body of a number')]
    #[DataSet(['not.type=smtp', ''], 'not. before no feed filter')]
    #[DataSet(['not.since=1', ''], 'not. before since')]
    #[DataSet(['level=', ''], 'an empty value')]
    #[DataSet(['type=', ''], 'an empty type')]
    #[DataSet(['tag=checkout', ''], 'a tag of no name:value')]
    #[DataSet(['window=abc', ''], 'a window of no period')]
    #[DataSet(['window=0d', ''], 'a window of nothing')]
    #[DataSet(['from=yesterday', ''], 'a from of no time')]
    #[DataSet(['to=-5', ''], 'a to before 1970')]
    #[DataSet(['q=a&q=b', ''], 'q twice')]
    #[DataSet(['0=d1&1=d2', ''], 'a list of http_build_query()')]
    #[DataSet(['=x', ''], 'a parameter of no name')]
    #[DataSet(['level=error', '{"uuids":["d1"]}'], 'uuids with a filter of the query')]
    #[DataSet(['q=%0C', ''], 'q of a form feed')]
    #[DataSet(['q=%C2%A0', ''], 'q of a no-break space')]
    #[DataSet(['tag=a:%00', ''], 'a tag of a NUL value')]
    #[DataSet(['not.tag=%00:b', ''], 'a tag of a NUL name')]
    #[DataSet(['window=15m&to=2030-01-01', ''], 'a window with to')]
    #[DataSet(['', '{"until":null}'], 'an until of null')]
    #[DataSet(['', '{"until":0}'], 'an until of zero')]
    #[DataSet(['', '{"until":-1}'], 'a negative until')]
    #[DataSet(['', '{"until":"soon"}'], 'an until of no time')]
    #[DataSet(['', '{"until":""}'], 'an empty until')]
    #[DataSet(['', '{"until":true}'], 'an until of a boolean')]
    public function testDeleteOfEventsRefusesWhatItCannotReadAndDeletesNothing(string $query, string $body): void
    {
        [$service, $storage] = self::service();

        $answer = $service->eventsDelete(__request: new ServerRequest('DELETE', "/api/events?{$query}", [], $body));

        Assert::same($answer->httpCode(), 400);
        Assert::same(\count($storage), 3);
    }

    public function testSettingsNameTrapAfterItsVersion(): void
    {
        [$service] = self::service();

        Assert::same(self::json($service->settings())['version'], Info::version() . '-trap');
    }

    public function testSettingsTellTheVersionOfTheApi(): void
    {
        [$service] = self::service();

        Assert::same(self::json($service->settings())['api'], ['version' => '1']);
    }

    public function testSettingsListEventTypesOfTrap(): void
    {
        [$service] = self::service();

        Assert::same(
            self::json($service->settings())['events'],
            ['var-dump', 'smtp', 'monolog', 'ray', 'sentry', 'profiler', 'xdebug-trace', 'html', 'csp', 'http-dump'],
        );
    }

    public function testSettingsListPortsOfTrap(): void
    {
        [$service] = self::service();

        Assert::same(
            self::json($service->settings())['ports'],
            ['http' => 8000, 'smtp' => 1025, 'monolog' => 9913, 'var_dumper' => 9912],
        );
    }

    public function testSettingsTakeTheFirstPortForTheMissingOnes(): void
    {
        $ports = new TcpPorts();
        $ports->ports = [9912, 8000];
        $ui = new Frontend();
        $ui->port = 8080;
        $service = new Service(new Logger(), new EventStore(), self::modules(), $ui, $ports, new ObjectContainer());

        Assert::same(
            self::json($service->settings())['ports'],
            ['http' => 8000, 'smtp' => 9912, 'monolog' => 9912, 'var_dumper' => 9912],
        );
    }

    public function testSettingsListNoPortOfDebuggerWhileOff(): void
    {
        [$service] = self::service();

        Assert::false(\array_key_exists('xdebug', self::json($service->settings())['ports']));
    }

    public function testSettingsListPortOfDebuggerWhileOn(): void
    {
        $container = new ObjectContainer();
        $container->get(Debugger::class)->enable();
        $service = new Service(new Logger(), new EventStore(), self::modules(), new Frontend(), new TcpPorts(), $container);

        Assert::same(self::json($service->settings())['ports']['xdebug'] ?? null, 9003);
    }

    /**
     * The feed lists `/api/events/preview`; the page of an event gets it by `/api/event/{uuid}`.
     */
    public function testFeedListHasPreviewOfLargePayload(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('b1', 'html', new PreviewStub(), 1.0));
        $service = self::create($storage);

        $list = static fn(string $path): mixed => self::json($service->eventsList(__request: new ServerRequest('GET', $path)))['data'][0]['payload'];

        Assert::same($list('/api/events/preview'), ['html' => 'card']);
        Assert::same($list('/api/events'), ['html' => 'page']);
        Assert::same(self::json($service->eventsList())['data'][0]['payload'], ['html' => 'page']);
        Assert::same(self::json($service->eventShow('b1'))['payload'], ['html' => 'page']);
    }

    public function testFeedListCutsBodyOfHttpDumpWhileEventPageKeepsIt(): void
    {
        $body = \str_repeat('b', HttpDumpPayload::CARD_BODY_SIZE) . 'tail';
        $storage = new EventStore();
        $storage->add((new HttpDumpMapper())->map(new HttpFrame(new ServerRequest('POST', '/upload', [], $body))));
        $service = self::create($storage);
        $uuid = self::json($service->eventsList())['data'][0]['uuid'];

        $preview = self::json($service->eventsList(__request: new ServerRequest('GET', '/api/events/preview')));
        $page = self::json($service->eventShow($uuid));

        Assert::same($preview['data'][0]['payload']['request']['body'], \str_repeat('b', HttpDumpPayload::CARD_BODY_SIZE));
        Assert::true($preview['data'][0]['payload']['request']['body_truncated']);
        Assert::same($page['payload']['request']['body'], $body);
        Assert::false($page['payload']['request']['body_truncated']);
    }

    public function testSearchFindsEventByItsPreview(): void
    {
        $storage = new EventStore();
        $storage->add(new Event('b1', 'monolog', new class implements Previewable {
            public function preview(): array
            {
                return ['message' => 'card'];
            }

            public function jsonSerialize(): array
            {
                return ['message' => 'page'];
            }
        }, 1.0));
        $service = self::create($storage);

        $found = static fn(string $search): array => self::uuids(
            $service->eventsList(__request: new ServerRequest('GET', '/api/events/preview?q=' . $search)),
        );

        Assert::same($found('card'), ['b1']);
        Assert::same($found('page'), []);
    }

    /**
     * @return array{Service, EventStore} Storage with events `d1` (smtp), `s1` (smtp, project `shop`)
     *         and `d2` (var-dump), the newest first.
     */
    private static function service(): array
    {
        $storage = new EventStore();
        $storage->add(new Event('d1', 'smtp', [], 1.0));
        $storage->add(new Event('s1', 'smtp', [], 2.0, project: 'shop'));
        $storage->add(new Event('d2', 'var-dump', [], 3.0));

        return [self::create($storage), $storage];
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
     * The views of the store are passed: those of the container would read another store.
     */
    private static function withViews(EventStore $storage): Service
    {
        $views = new ObjectContainer();
        $views->set($storage);

        return new Service(
            new Logger(),
            $storage,
            self::modules(),
            new Frontend(),
            new TcpPorts(),
            new ObjectContainer(),
            views: $views->get(EventViewApi::class),
        );
    }

    private static function create(EventStore $storage): Service
    {
        return new Service(new Logger(), $storage, self::modules(), new Frontend(), new TcpPorts(), new ObjectContainer());
    }

    private static function modules(): Modules
    {
        return (new ObjectContainer())->get(Modules::class);
    }

    /**
     * @return list<string>
     */
    private static function uuids(\JsonSerializable $collection): array
    {
        return \array_column(self::json($collection)['data'], 'uuid');
    }

    /**
     * @return array{int, int} `removed` and `kept_pinned`.
     */
    private static function cleared(mixed $answer): array
    {
        $json = self::json($answer);

        return [$json['removed'], $json['kept_pinned']];
    }

    private static function json(\JsonSerializable|array $message): array
    {
        return \json_decode(\json_encode($message, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
    }
}
