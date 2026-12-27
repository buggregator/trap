<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend;

use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Frontend\EventViewApi;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\View\EventMatch;
use Buggregator\Trap\Server\Event\View\EventViews;
use Buggregator\Trap\Support\Match\FieldValue;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Internal\Container\ObjectContainer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(EventViewApi::class)]
#[Covers(EventMatch::class)]
#[Covers(FieldValue::class)]
#[Test]
final class EventViewApiTest
{
    private EventStore $events;
    private EventViewApi $api;

    #[BeforeTest]
    public function createStore(): void
    {
        $this->events = new EventStore();
        $container = new ObjectContainer();
        $container->set($this->events);
        $this->api = $container->get(EventViewApi::class);

        $this->events->add(self::record('disk', 'ERROR', 'app', 'Disk full on /dev/sda1'));
        $this->events->add(self::record('cache', 'WARNING', 'cache', 'Cache miss for user 42'));
        $this->events->add(self::record('login', 'INFO', 'security', 'User logged in'));
        $this->events->add(new Event('mail', 'smtp', [
            'subject' => 'Order confirmed',
            'from' => [['email' => 'shop@example.com', 'name' => 'Shop']],
            'to' => [['email' => 'ann@example.com', 'name' => 'Ann'], ['email' => 'bob@example.com', 'name' => '']],
        ], 4.0));
    }

    public function testDescribesAnEventByItsSummaryAndFields(): void
    {
        $view = $this->api->describe($this->events->get('disk'));

        Assert::same($view['summary'], (new ObjectContainer())->get(EventViews::class)->summary($this->events->get('disk')));
        Assert::same((array) $view['fields'], ['level' => 'ERROR', 'channel' => 'app']);
    }

    public function testDescribesAnEventOutOfTheStoreToo(): void
    {
        $gone = self::record('gone', 'ERROR', 'app', 'Gone');

        Assert::same((array) $this->api->describe($gone)['fields'], ['level' => 'ERROR', 'channel' => 'app']);
        Assert::notSame($this->api->describe($gone)['summary'], '');
    }

    public function testStoreKeepsTheFramesForTheTextView(): void
    {
        $this->events->add(new Event('dumped', 'var-dump', [], 6.0), Trap::dump('secret value'));

        Assert::count($this->events->record('dumped')->frames, 1);
    }

    public function testFieldsOfNoFieldAreAnObject(): void
    {
        $dump = new Event('other', 'no-such-type', [], 5.0);

        Assert::same(\json_encode($this->api->describe($dump)['fields']), '{}');
    }

    #[DataSet(['where%5Blevel%5D=error', ['disk']], 'a field in any case')]
    #[DataSet(['where%5Blevel%5D=error&where%5Blevel%5D=warning', ['disk', 'cache']], 'any of the values')]
    #[DataSet(['where%5Blevel%5D%5B%5D=error&where%5Blevel%5D%5B%5D=warning', ['disk', 'cache']], 'a list as PHP writes it')]
    #[DataSet(['where%5Blevel%5D=error&where%5Blevel%5D%5B%5D=warning', ['disk', 'cache']], 'both forms')]
    #[DataSet(['type=monolog&whereabouts=x', ['disk', 'cache', 'login']], 'another parameter')]
    #[DataSet(['where%5Blevel%5D=error&where%5Bchannel%5D=cache', []], 'every field')]
    #[DataSet(['where%5Bchannel%5D=c*', ['cache']], 'a wildcard')]
    #[DataSet(['where%5Bto%5D=bob@*', ['mail']], 'any value of a list')]
    #[DataSet(['search=user', ['cache', 'login']], 'words in any case')]
    #[DataSet(['search=%22user+42%22', ['cache']], 'a phrase')]
    #[DataSet(['search=42+cache', ['cache']], 'every word, in any order')]
    #[DataSet(['match=sd[a-z]%5Cd', ['disk']], 'a pattern')]
    #[DataSet(['match=DISK%5Cs%2BFULL', ['disk']], 'a pattern in any case')]
    #[DataSet(['search=ann%40example.com', ['mail']], 'the text view, past the summary')]
    #[DataSet(['type=monolog', ['disk', 'cache', 'login']], 'no condition of its own')]
    public function testTakesTheEventsOfItsConditions(string $query, array $uuids): void
    {
        $params = EventQuery::params($query);
        $match = $this->api->take($params);

        $taken = [];
        foreach ($this->events->changedSince(0) as $record) {
            ($match === null || $match($record->event)) and $taken[] = $record->event->uuid;
        }
        Assert::same(\array_values(\array_intersect($taken, $uuids)), $uuids);
        Assert::same(\count($taken), $match === null ? 4 : \count($uuids));
    }

    public function testLeavesTheOtherParameters(): void
    {
        $params = EventQuery::params('type=monolog&where%5Blevel%5D=error&search=disk&q=full&limit=5');

        $this->api->take($params);

        Assert::same($params, ['type' => ['monolog'], 'q' => ['full'], 'limit' => ['5']]);
    }

    public function testAnEventOutOfTheStoreMatchesNothing(): void
    {
        $params = EventQuery::params('where%5Blevel%5D=error');
        $match = $this->api->take($params);

        Assert::false($match(self::record('gone', 'ERROR', 'app', 'Gone')));
    }

    #[DataSet(['where%5Bcolour%5D=red', 'where[colour]: no event has the field `colour`; the fields: '], 'an unknown field')]
    #[DataSet(['where%5B%5D=red', 'where[]: no event has the field ``'], 'no field name')]
    #[DataSet(['where=red', 'where: name the field, as where[level]=error'], 'no brackets')]
    #[DataSet(['where%5Blevel=red', 'where[level: name the field'], 'no closing bracket')]
    #[DataSet(['where%5Bto%5D%5B0%5D=red', 'where[to][0]: name the field'], 'an index')]
    #[DataSet(["where%5Blevel%5D%0A=red", 'name the field'], 'a line break after the brackets')]
    #[DataSet(['where%5Blevel%5D=+', 'where[level]: empty, leave it out instead'], 'an empty value')]
    #[DataSet(['search=+', 'search: empty, leave it out instead'], 'an empty search')]
    #[DataSet(['search=%22%22', '`search` holds no words: leave it out to take any text.'], 'a search of no word')]
    #[DataSet(['search=a&search=b', 'search: given more than once'], 'two searches')]
    #[DataSet(['match=(a', '`match` is not a valid regular expression: '], 'a pattern that does not compile')]
    #[DataSet(['match=a&match=b', 'match: given more than once'], 'two patterns')]
    #[DataSet(['search=a&match=b', 'search, match: give one of them'], 'a search and a pattern')]
    public function testRefusesWhatWouldWidenTheQuery(string $query, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        $params = EventQuery::params($query);
        $this->api->take($params);
    }

    public function testUnknownFieldListsEachKnownFieldOnce(): void
    {
        $params = EventQuery::params('where%5Bcolour%5D=red');
        try {
            $this->api->take($params);
            Assert::fail('An unknown field must be refused.');
        } catch (\InvalidArgumentException $e) {
            $known = \explode(', ', \explode('the fields: ', $e->getMessage(), 2)[1]);
            Assert::same($known, \array_values(\array_unique($known)));
            Assert::true(\in_array('level', $known, true));
        }
    }

    public function testPatternThatHitsALimitFails(): void
    {
        $this->events->add(self::record('long', 'ERROR', 'app', \str_repeat('a', 40) . 'b'));
        $params = EventQuery::params('match=(a%2B)%2B$');
        $match = $this->api->take($params);
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');

        try {
            $match($this->events->get('long'));
            Assert::fail('The match must fail.');
        } catch (PatternFailed $e) {
            Assert::same($e->getMessage(), 'The regular expression in `match` failed: Backtrack limit exhausted. Simplify it, as by avoiding nested quantifiers.');
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }
    }

    private static function record(string $uuid, string $level, string $channel, string $message): Event
    {
        return new Event($uuid, 'monolog', [
            'message' => $message,
            'level_name' => $level,
            'channel' => $channel,
            'context' => [],
            'extra' => [],
        ], 1.0);
    }
}
