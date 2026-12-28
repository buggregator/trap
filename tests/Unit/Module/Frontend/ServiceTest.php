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

    public function testSettingsNameTrapAfterItsVersion(): void
    {
        [$service] = self::service();

        Assert::same(self::json($service->settings())['version'], Info::version() . '-trap');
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

    private static function json(\JsonSerializable|array $message): array
    {
        return \json_decode(\json_encode($message, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
    }
}
