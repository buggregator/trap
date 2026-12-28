<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend;

use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Html\Frontend\Payload as HtmlPayload;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\Record;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(EventQuery::class)]
#[Test]
final class EventQueryTest
{
    private const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

    public function testReadsRepeatedNegatedAndTagFilters(): void
    {
        $query = EventQuery::fromQueryString(
            'type=monolog&project=shop&level=ERROR&level=warning&not.channel=doctrine&tag=feature%3Acheckout'
            . '&q=Order+Failed&limit=5&offset=2&foo=bar&tag=broken',
        );

        Assert::same($query->types, ['monolog']);
        Assert::same($query->projects, ['shop']);
        Assert::same($query->filters, [
            ['key' => 'level', 'values' => ['error', 'warning'], 'not' => false],
            ['key' => 'channel', 'values' => ['doctrine'], 'not' => true],
            ['key' => 'tag:feature', 'values' => ['checkout'], 'not' => false],
        ]);
        Assert::same($query->words, ['order', 'failed']);
        Assert::same($query->limit, 5);
        Assert::same($query->offset, 2);
    }

    public function testReadsTheParametersAsWritten(): void
    {
        Assert::same(EventQuery::params('a=1&&b=x%3Dy=z&flag&0=n&=e&not.level=error&a=2'), [
            'a' => ['1', '2'],
            'b' => ['x=y=z'],
            'flag' => [''],
            'not.level' => ['error'],
        ]);
    }

    #[DataSet(['limit=-5', 0, 0])]
    #[DataSet(['limit=2000000', 1_000_000, 0], 'a limit up to a million')]
    #[DataSet(['limit=10&page=3', 10, 20])]
    #[DataSet(['limit=10&page=-3', 10, 0])]
    #[DataSet(['limit=10&page=5000000', 10, 9_999_990], 'a page up to a million')]
    #[DataSet(['limit=10&page=3&offset=4', 10, 4], 'an offset wins over a page')]
    #[DataSet(['limit=10&page=3&offset=-4', 10, 0])]
    public function testPagesAsBuggregatorServer(string $query, int $limit, int $offset): void
    {
        $query = EventQuery::fromQueryString($query);

        Assert::same([$query->limit, $query->offset], [$limit, $offset]);
    }

    #[DataSet(['from=1000000002.5', 1_000_000_002.5], 'Unix seconds')]
    #[DataSet(['from=2001-09-09T01:46:43.5Z', 1_000_000_003.5], 'RFC 3339')]
    #[DataSet(['from=2001-09-09T04:46:43%2B03:00', 1_000_000_003.0], 'an offset')]
    #[DataSet(['from=2001-09-09T01:46:43', 1_000_000_003.0], 'a time in UTC')]
    #[DataSet(['from=%202001-09-09%20', 999_993_600.0], 'a date')]
    #[DataSet(['from=2001-09-09Z', null], 'a zone without a time')]
    #[DataSet(['from=on+2001-09-09', null], 'text before')]
    #[DataSet(['from=2001-09-09+on', null], 'text after')]
    #[DataSet(['from=2001-02-29', null], 'a day that does not exist')]
    #[DataSet(['from=1960-01-01', null], 'before 1970')]
    #[DataSet(['from=-5', null])]
    #[DataSet(['from=0', null])]
    #[DataSet(['from=yesterday', null])]
    public function testReadsBoundsAsBuggregatorServer(string $query, ?float $since): void
    {
        $since === null
            ? Assert::null(EventQuery::fromQueryString($query)->since)
            : Assert::same(EventQuery::fromQueryString($query)->since, $since);
    }

    public function testBoundsTurnTheWindowOff(): void
    {
        $query = EventQuery::fromQueryString('to=1000000003&window=1h');

        Assert::null($query->since);
        Assert::same($query->until, 1_000_000_003.0);
        Assert::null(EventQuery::fromQueryString('from=1000000002&window=1h')->until);
        Assert::notNull(EventQuery::fromQueryString('from=soon&window=1h')->since);
    }

    public function testSelectsTheEventsBetweenTheBounds(): void
    {
        $events = \array_map(
            static fn(int $i): Event => new Event("e{$i}", 'smtp', [], 1_000_000_000.0 + $i),
            [5, 4, 3, 2, 1],
        );
        $uuids = static fn(string $query): array => \array_map(
            static fn(Event $event): string => $event->uuid,
            EventQuery::fromQueryString($query)->select($events),
        );

        Assert::same($uuids('from=1000000002&to=1000000004'), ['e4', 'e3', 'e2']);
        Assert::same($uuids('to=1000000002'), ['e2', 'e1']);
    }

    public function testRepeatedTypeAndProjectTakeAnyOfTheirValues(): void
    {
        $events = [
            new Event('a', 'smtp', [], 3.0, 'shop'),
            new Event('b', 'monolog', [], 2.0),
            new Event('c', 'var-dump', [], 1.0, 'shop'),
        ];
        $uuids = static fn(EventQuery $query): array => \array_column(
            \array_map(static fn(Event $event): array => ['uuid' => $event->uuid], $query->select($events)),
            'uuid',
        );

        Assert::same($uuids(EventQuery::fromQueryString('type=smtp&type=monolog&type=smtp&type=')), ['a', 'b']);
        Assert::same(EventQuery::fromQueryString('type=smtp&type=monolog&type=smtp&type=')->types, ['smtp', 'monolog']);
        Assert::same(EventQuery::fromQueryString('type=smtp&type=smtp&type=monolog')->types, ['smtp', 'monolog']);
        Assert::same($uuids(EventQuery::fromQueryString('project=shop&project=default')), ['a', 'b', 'c']);
        Assert::same($uuids(EventQuery::fromQueryString('project=shop&type=var-dump&type=monolog')), ['c']);
    }

    public function testConditionOfTheCallerIsCheckedLastAndKeptForAnyType(): void
    {
        $events = [new Event('a', 'smtp', [], 2.0), new Event('b', 'monolog', [], 1.0, 'shop')];
        $asked = [];
        $match = static function (Event $event) use (&$asked): bool {
            $asked[] = $event->uuid;
            return $event->uuid === 'b';
        };

        $query = EventQuery::fromQueryString('type=monolog&project=shop', match: $match);
        Assert::same(\array_map(static fn(Event $event): string => $event->uuid, $query->select($events)), ['b']);
        Assert::same($asked, ['b']);
        $any = $query->anyType();
        Assert::same($any->types, []);
        Assert::same($any->projects, ['shop']);
        Assert::same($any->match, $match);
    }

    public function testPageTellsWhetherTheLimitLeftOutMore(): void
    {
        $events = \array_map(static fn(int $i): Event => new Event("e{$i}", 'smtp', [], (float) $i), [3, 2, 1]);
        $page = static fn(string $query): array => \array_map(
            static fn(array|bool $item): mixed => \is_array($item) ? \array_column(\array_map(
                static fn(Event $event): array => ['uuid' => $event->uuid],
                $item,
            ), 'uuid') : $item,
            EventQuery::fromQueryString($query)->page($events),
        );

        Assert::same($page('limit=2'), [['e3', 'e2'], true]);
        Assert::same($page('limit=3'), [['e3', 'e2', 'e1'], false]);
        Assert::same($page('limit=2&offset=1'), [['e2', 'e1'], false]);
        Assert::same($page(''), [['e3', 'e2', 'e1'], false]);
    }

    public function testSelectStopsAtTheLimit(): void
    {
        $events = (static function (): \Generator {
            yield new Event('e3', 'smtp', [], 3.0);
            yield new Event('e2', 'smtp', [], 2.0);
            throw new \LogicException('Read past the limit');
        })();

        Assert::same(
            \array_map(static fn(Event $event): string => $event->uuid, EventQuery::fromQueryString('limit=2')->select($events)),
            ['e3', 'e2'],
        );
    }

    public function testOldestTakesTheMatchingChangesInTheirOrder(): void
    {
        $store = new EventStore();
        $store->add(new Event('late', 'smtp', [], 3.0));
        $store->add(new Event('dump', 'var-dump', [], 2.0));
        $store->add(new Event('early', 'smtp', [], 1.0));
        $store->add(new Event('mid', 'smtp', [], 2.0));
        $oldest = static fn(string $query): array => [
            \array_map(
                static fn(Record $record): string => $record->event->uuid,
                EventQuery::fromQueryString($query)->oldest($store->changedSince(0))[0],
            ),
            EventQuery::fromQueryString($query)->oldest($store->changedSince(0))[1],
        ];

        Assert::same($oldest('type=smtp&limit=2'), [['late', 'early'], true]);
        Assert::same($oldest('type=smtp&limit=3'), [['late', 'early', 'mid'], false]);
        Assert::same($oldest('type=smtp'), [['late', 'early', 'mid'], false]);
    }

    public function testLimitedKeepsTheRestOfTheQuery(): void
    {
        $query = EventQuery::fromQueryString('type=smtp&type=sentry&project=shop&from=5&to=9&level=error&q=disk&limit=2&offset=1');
        $limited = $query->limited(7);

        Assert::same($limited->limit, 7);
        Assert::same(
            [$limited->types, $limited->projects, $limited->since, $limited->until, $limited->filters, $limited->words, $limited->offset],
            [$query->types, $query->projects, $query->since, $query->until, $query->filters, $query->words, $query->offset],
        );
    }

    public function testFilterValueIsCutAsTheEventKeepsIt(): void
    {
        $long = \str_repeat('h', 250);
        $event = new Event('e1', 'monolog', [], 1.0, facets: (new Facets())->add(Facets::HOST, $long)->toArray());

        Assert::true(EventQuery::fromQueryString("host={$long}")->matches($event));
        Assert::false(EventQuery::fromQueryString("not.host={$long}")->matches($event));
    }

    public function testWindowOfQuerySetsSinceUpToHundredYears(): void
    {
        Assert::true(\abs(EventQuery::fromQueryString('window=3h')->since - (\microtime(true) - 10800)) < 5);
        Assert::null(EventQuery::fromQueryString('window=all')->since);
        Assert::null(EventQuery::fromQueryString('window=0d')->since);
        Assert::null(EventQuery::since('0m'));

        $since = EventQuery::fromQueryString('window=99999999999999999999d')->since;
        Assert::true(\abs($since - (\microtime(true) - 100 * 366 * 86400)) < 5);
    }

    public function testHistogramOfHugeWindowKeepsAnIntegerBucket(): void
    {
        $histogram = EventQuery::fromQueryString('window=99999999999999999999d')
            ->histogram([new Event('a', 'monolog', [], \microtime(true))], 60);

        Assert::true(\is_int($histogram['bucket']));
        Assert::true($histogram['bucket'] <= 100 * 366 * 86400);
        Assert::count($histogram['data'], 1);
    }

    public function testWidenedBucketIsCappedAtHundredYears(): void
    {
        $events = [new Event('b', 'monolog', [], 1e15), new Event('a', 'monolog', [], 0.0)];

        Assert::same(EventQuery::fromQueryString('')->histogram($events, 60)['bucket'], 100 * 366 * 86400);
    }

    public function testSearchFoldsTheCaseOfAnyLetter(): void
    {
        $events = [new Event('a', 'monolog', ['message' => 'Ошибка оплаты', 'channel' => 'app'], 1.0)];

        Assert::same(self::uuids(EventQuery::fromQueryString('q=' . \urlencode('ОШИБКА'))->select($events)), ['a']);
    }

    /**
     * PHP `captureMessage()` with params sends a `message` object, Python a `logentry`: both are found by their
     * text and by their template.
     */
    public function testSearchFindsSentryMessageObjects(): void
    {
        $events = [
            new Event('l', 'sentry', ['logentry' => ['message' => 'Disk %s on %s', 'params' => ['full', 'db-1']]], 2.0),
            new Event('m', 'sentry', ['message' => ['message' => 'User %s failed', 'formatted' => 'User 42 failed']], 1.0),
        ];

        foreach (['DISK %s' => ['l'], 'user 42 failed' => ['m'], 'user %s' => ['m'], 'failed' => ['m']] as $q => $expected) {
            Assert::same(self::uuids(EventQuery::fromQueryString('q=' . \urlencode($q))->select($events)), $expected, $q);
        }
    }

    public function testSearchFindsSecurityReportsByTheirFields(): void
    {
        $events = [new Event('c', 'csp', ['format' => 'reports+json', 'reports' => [
            ['type' => 'csp-violation', 'url' => 'https://shop.test/', 'directive' => 'script-src-elem', 'blocked' => 'https://cdn.test/x.js', 'body' => []],
            ['type' => 'deprecation', 'url' => 'https://shop.test/', 'message' => 'Unload is deprecated', 'body' => []],
        ]], 1.0)];

        foreach (['cdn.test', 'SCRIPT-SRC', 'unload', 'deprecation'] as $q) {
            Assert::same(self::uuids(EventQuery::fromQueryString('q=' . \urlencode($q))->select($events)), ['c'], $q);
        }
        Assert::same(self::uuids(EventQuery::fromQueryString('q=nothing')->select($events)), []);
    }

    /**
     * The feed leaves the markup of a large page out: the search still finds the page by its text past the preview.
     */
    public function testSearchFindsLargeHtmlPageByTextPastItsPreview(): void
    {
        $markup = '<p>' . \str_repeat('filler ', 5_000) . 'needle</p>';
        $events = [new Event('h', 'html', new HtmlPayload('', $markup), 1.0)];

        Assert::same(self::uuids(EventQuery::fromQueryString('q=NEEDLE')->select($events)), ['h']);
    }

    public function testSearchUsesSearchTextOfPayload(): void
    {
        $events = [new Event('s', 'monolog', new SearchableStub(), 1.0)];

        Assert::same(self::uuids(EventQuery::fromQueryString('q=kept')->select($events)), ['s']);
        Assert::same(self::uuids(EventQuery::fromQueryString('q=card')->select($events)), []);
    }

    public function testSearchFindsHtmlPagesByTitleAndVisibleText(): void
    {
        $markup = '<style>.secret{}</style><h1>Nightly report</h1><p>All 214 checks passed</p><script>tracker()</script>';
        $events = [new Event('h', 'html', new HtmlPayload('Build #42', $markup), 1.0)];

        foreach (['build #42', 'NIGHTLY', '214 checks'] as $q) {
            Assert::same(self::uuids(EventQuery::fromQueryString('q=' . \urlencode($q))->select($events)), ['h'], $q);
        }
        foreach (['tracker', 'secret', '<h1>'] as $q) {
            Assert::same(self::uuids(EventQuery::fromQueryString('q=' . \urlencode($q))->select($events)), [], $q);
        }
    }

    public function testWindowCountsFromNow(): void
    {
        Assert::null(EventQuery::since(null));
        Assert::null(EventQuery::since('all'));
        Assert::true(\abs(EventQuery::since('15m') - (\microtime(true) - 900)) < 5);
        Assert::true(\abs(EventQuery::since('7d') - (\microtime(true) - 604800)) < 5);
    }

    public function testSelectsByTypeFiltersAndSearch(): void
    {
        $events = self::events();

        Assert::same(self::uuids(EventQuery::fromQueryString('type=monolog')->select($events)), ['m3', 'm2', 'm1']);
        Assert::same(self::uuids(EventQuery::fromQueryString('level=error')->select($events)), ['m3', 's1']);
        Assert::same(self::uuids(EventQuery::fromQueryString('type=monolog&not.channel=app')->select($events)), ['m2']);
        Assert::same(self::uuids(EventQuery::fromQueryString('q=PAYMENT+42')->select($events)), ['m3']);
        Assert::same(self::uuids(EventQuery::fromQueryString('q=user_id')->select($events)), ['m1']);
        Assert::same(self::uuids(EventQuery::fromQueryString('trace=' . self::TRACE)->select($events)), ['m3', 'h1']);
        Assert::same(self::uuids(EventQuery::fromQueryString('type=monolog&offset=1&limit=1')->select($events)), ['m2']);
    }

    public function testFacetCountsLeaveOutTheirOwnFilter(): void
    {
        $counts = EventQuery::fromQueryString('type=monolog&level=error')->facetCounts(self::events());

        Assert::same($counts['level'], [
            ['value' => 'debug', 'count' => 1],
            ['value' => 'error', 'count' => 1],
            ['value' => 'info', 'count' => 1],
        ]);
        Assert::same($counts['channel'], [['value' => 'app', 'count' => 1]]);
    }

    public function testFacetCountsUnderExclusionLeaveOutOnlyTheExcludedKey(): void
    {
        $counts = EventQuery::fromQueryString('type=monolog&not.channel=doctrine')->facetCounts(self::events());

        Assert::same($counts['channel'], [['value' => 'app', 'count' => 2], ['value' => 'doctrine', 'count' => 1]]);
        Assert::same($counts['level'], [['value' => 'error', 'count' => 1], ['value' => 'info', 'count' => 1]]);
    }

    public function testFacetCountsKeepNumericValuesAsStrings(): void
    {
        $counts = EventQuery::fromQueryString('')->facetCounts([
            new Event('a', 'sentry', [], 1.0, facets: ['release' => ['42']]),
            new Event('b', 'sentry', [], 2.0, facets: ['release' => ['42', '7']]),
        ]);

        Assert::same($counts, ['release' => [['value' => '42', 'count' => 2], ['value' => '7', 'count' => 1]]]);
    }

    public function testHistogramCountsLevelsPerBucket(): void
    {
        $histogram = EventQuery::fromQueryString('type=monolog')->histogram(self::events(), 60);

        Assert::same($histogram['bucket'], 60);
        Assert::same(\json_decode(\json_encode($histogram['data']), true), [
            ['t' => 1200, 'count' => 2, 'levels' => ['debug' => 1, 'info' => 1]],
            ['t' => 1320, 'count' => 1, 'levels' => ['error' => 1]],
        ]);
    }

    public function testHistogramWidensBucketsOfLongSpan(): void
    {
        $events = [
            new Event('b', 'monolog', [], 1_000_000.0),
            new Event('a', 'monolog', [], 0.0),
        ];

        Assert::same(EventQuery::fromQueryString('')->histogram($events, 60)['bucket'], 720);
    }

    /**
     * @return list<Event> The newest first.
     */
    private static function events(): array
    {
        return [
            new Event('m3', 'monolog', [
                'message' => 'Payment failed for order 42',
                'channel' => 'app',
            ], 1330.0, facets: ['channel' => ['app'], 'level' => ['error'], 'trace' => [self::TRACE]]),
            new Event('s1', 'sentry', ['message' => 'Payment'], 1300.0, facets: ['level' => ['error']]),
            new Event('h1', 'http-dump', [], 1250.0, facets: ['trace' => [self::TRACE]]),
            new Event('m2', 'monolog', ['message' => 'SELECT', 'channel' => 'doctrine'], 1220.0, facets: [
                'channel' => ['doctrine'],
                'level' => ['debug'],
            ]),
            new Event('m1', 'monolog', [
                'message' => 'Logged in',
                'channel' => 'app',
                'context' => ['user' => ['user_id' => 7]],
            ], 1210.0, facets: ['channel' => ['app'], 'level' => ['info']]),
        ];
    }

    /**
     * @param list<Event> $events
     * @return list<string>
     */
    private static function uuids(array $events): array
    {
        return \array_map(static fn(Event $event): string => $event->uuid, $events);
    }
}
