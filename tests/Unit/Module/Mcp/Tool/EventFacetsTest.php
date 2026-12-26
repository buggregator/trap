<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool\EventFacets;
use Buggregator\Trap\Module\Mcp\Tool\EventFilterArguments;
use Buggregator\Trap\Module\Mcp\Tool\ListEvents;
use Buggregator\Trap\Module\Mcp\Tool\Scan;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\View\EventViews;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(EventFacets::class)]
final class EventFacetsTest
{
    public function testCountsTypesProjectsAndFieldsMostFrequentFirst(): void
    {
        $trap = new Trap();
        $trap->add(Trap::log('a', 'ERROR'));
        $trap->add(Trap::log('b', 'ERROR'));
        $trap->add(Trap::log('c', 'INFO'));
        $trap->add(Trap::dump('d'));

        $result = $trap->get(EventFacets::class)->call([]);

        Assert::same($result['total'], 4);
        Assert::true($result['complete']);
        Assert::same($result['facets']['type'], [
            'values' => [['value' => 'monolog', 'count' => 3], ['value' => 'var-dump', 'count' => 1]],
            'distinct' => 2,
        ]);
        Assert::same($result['facets']['project']['values'], [['value' => 'default', 'count' => 4]]);
        Assert::same($result['facets']['level']['values'], [
            ['value' => 'ERROR', 'count' => 2],
            ['value' => 'INFO', 'count' => 1],
        ]);
        Assert::same($result['facets']['channel']['values'], [['value' => 'app', 'count' => 3]]);
        Assert::same(JsonSchema::errors($result, $trap->get(EventFacets::class)->outputSchema()), []);
    }

    public function testCountsOnlyTheEventsOfTheFilter(): void
    {
        $trap = new Trap();
        $trap->add(Trap::log('payment declined', 'ERROR'));
        $trap->add(Trap::log('payment ok', 'INFO'));
        $trap->add(Trap::log('login', 'ERROR'));
        $trap->add(Trap::dump('payment'));

        $result = $trap->get(EventFacets::class)->call(['type' => 'monolog', 'search' => 'payment']);

        Assert::same($result['total'], 2);
        Assert::same($result['facets']['level']['values'], [
            ['value' => 'ERROR', 'count' => 1],
            ['value' => 'INFO', 'count' => 1],
        ]);
        Assert::same($result['facets']['type']['values'], [['value' => 'monolog', 'count' => 2]]);
    }

    public function testCountsAValueAsWhereMatchesIt(): void
    {
        $trap = new Trap();
        $trap->add(Trap::log('a', 'error'));
        $trap->add(Trap::log('b', 'ERROR'));
        $trap->add(Trap::log('c', 'ERROR'));

        $tool = $trap->get(EventFacets::class);
        $level = $tool->call(['fields' => ['level']])['facets']['level'];
        $listed = $trap->get(ListEvents::class)->call(['where' => ['level' => $level['values'][0]['value']]]);

        // The spelling most events have
        Assert::same($level, ['values' => [['value' => 'ERROR', 'count' => 3]], 'distinct' => 1]);
        Assert::count($listed['events'], 3);
    }

    #[DataSet([['error', 'ERROR']], 'case')]
    #[DataSet([['ΣΑΣ', 'σας']], 'unicode case')]
    public function testValuesWhereMatchesAlikeAreOne(array $levels): void
    {
        $trap = new Trap();
        foreach ($levels as $level) {
            $trap->add(Trap::log('x', $level));
        }

        $level = $trap->get(EventFacets::class)->call(['fields' => ['level']])['facets']['level'];
        $listed = $trap->get(ListEvents::class)->call(['where' => ['level' => $level['values'][0]['value']]]);

        Assert::same([$level['distinct'], $level['values'][0]['count']], [1, \count($levels)]);
        Assert::count($listed['events'], \count($levels));
    }

    public function testAFinalLineBreakOfAFieldIsNoOtherValue(): void
    {
        $trap = new Trap();
        // A CSP report keeps its strings as sent
        foreach (["inline\n", "inline\n", 'inline'] as $i => $blocked) {
            $trap->store->add(new Event("c$i", 'csp', ['format' => 'reports+json', 'reports' => [
                ['type' => 'csp-violation', 'url' => 'https://shop.test/', 'blocked' => $blocked, 'body' => []],
            ]], 1.0 + $i));
        }

        $blocked = $trap->get(EventFacets::class)->call(['fields' => ['blocked']])['facets']['blocked'];
        $listed = $trap->get(ListEvents::class)->call(['where' => ['blocked' => $blocked['values'][0]['value']]]);

        // The spelling most have, without the line break, which `where` takes as none
        Assert::same($blocked, ['values' => [['value' => 'inline', 'count' => 3]], 'distinct' => 1]);
        Assert::count($listed['events'], 3);
    }

    public function testProjectsAreCountedAsTheFilterTakesThemInTheirCase(): void
    {
        $trap = new Trap();
        $trap->add(Trap::dump('a', ['project' => 'Shop']));
        $trap->add(Trap::dump('b', ['project' => 'Shop']));
        $trap->add(Trap::dump('c', ['project' => 'shop']));
        $trap->add(Trap::dump('d', ['project' => "shop\n"]));

        $project = $trap->get(EventFacets::class)->call(['fields' => 'project'])['facets']['project'];
        $listed = $trap->get(ListEvents::class)->call(['project' => 'Shop']);

        Assert::same($project['values'], [
            ['value' => 'Shop', 'count' => 2],
            ['value' => 'shop', 'count' => 1],
            ['value' => "shop\n", 'count' => 1],
        ]);
        Assert::count($listed['events'], 2);
    }

    public function testCountsEveryValueOfAListAfterARepeatedOne(): void
    {
        $trap = new Trap();
        $trap->add(Trap::sentry(['exception' => ['values' => [
            ['type' => 'PDOException', 'value' => 'a'],
            ['type' => 'PDOException', 'value' => 'b'],
            ['type' => 'OrderFailed', 'value' => 'c'],
        ]]]));

        $exception = $trap->get(EventFacets::class)->call(['fields' => ['exception']])['facets']['exception'];

        Assert::same($exception['values'], [['value' => 'OrderFailed', 'count' => 1], ['value' => 'PDOException', 'count' => 1]]);
    }

    public function testCountsNumbersAsNumbers(): void
    {
        $trap = new Trap();
        foreach ([500, 500, 404] as $status) {
            $trap->add(Trap::sentry(['contexts' => ['response' => ['status_code' => $status]]]));
        }

        $status = $trap->get(EventFacets::class)->call(['fields' => ['status']])['facets']['status'];

        Assert::same($status['values'], [['value' => 500, 'count' => 2], ['value' => 404, 'count' => 1]]);
    }

    public function testFoldsTheCaseOfAValueThatIsNotUtf8AsAscii(): void
    {
        $trap = new Trap();
        // `mb_convert_case` would take the bad bytes of both `\xC0` and `\xC1` for one `?`
        foreach (["\xC0ABC", "\xC0abc", "\xC1abc"] as $i => $blocked) {
            $trap->store->add(new Event("c$i", 'csp', ['format' => 'reports+json', 'reports' => [
                ['type' => 'csp-violation', 'url' => 'https://shop.test/', 'blocked' => $blocked, 'body' => []],
            ]], 1.0 + $i));
        }

        $blocked = $trap->get(EventFacets::class)->call(['fields' => ['blocked']])['facets']['blocked'];

        Assert::same([$blocked['distinct'], \array_column($blocked['values'], 'count')], [2, [2, 1]]);
    }

    public function testTakesTheFilterOfEventsList(): void
    {
        $properties = (new Trap())->get(EventFacets::class)->inputSchema()['properties'];

        foreach (['type', 'project', 'from', 'to', 'search', 'regex', 'where', 'fields', 'limit'] as $name) {
            Assert::true(isset($properties[$name]), $name);
        }
    }

    public function testUnknownFacetNamesEachKnownOneOnce(): void
    {
        try {
            (new Trap())->get(EventFacets::class)->call(['fields' => 'nope']);
            $message = '';
        } catch (\InvalidArgumentException $e) {
            $message = $e->getMessage();
        }

        Assert::string($message)->contains('known: type, project, ');
        Assert::same(\substr_count($message, 'trace_id'), 1);
    }

    public function testCountsAnEventOnceForAValueItListsTwice(): void
    {
        $trap = new Trap();
        $trap->add(Trap::sentry(['exception' => ['values' => [
            ['type' => 'RuntimeException', 'value' => 'inner'],
            ['type' => 'RuntimeException', 'value' => 'outer'],
        ]]]));

        $exception = $trap->get(EventFacets::class)->call(['fields' => ['exception']])['facets']['exception'];

        Assert::same($exception['values'], [['value' => 'RuntimeException', 'count' => 1]]);
    }

    public function testLimitKeepsTheMostFrequentAndDistinctCountsAll(): void
    {
        $trap = new Trap();
        foreach (['B', 'A', 'C', 'A', 'B', 'A'] as $level) {
            $trap->add(Trap::log('x', $level));
        }

        $level = $trap->get(EventFacets::class)->call(['fields' => 'level', 'limit' => 2])['facets']['level'];
        $one = $trap->get(EventFacets::class)->call(['fields' => 'level', 'limit' => 1])['facets']['level'];

        Assert::same($level, [
            'values' => [['value' => 'A', 'count' => 3], ['value' => 'B', 'count' => 2]],
            'distinct' => 3,
        ]);
        Assert::same($one, ['values' => [['value' => 'A', 'count' => 3]], 'distinct' => 3]);
    }

    public function testEqualCountsGoByValue(): void
    {
        $trap = new Trap();
        $trap->add(Trap::log('x', 'WARNING'));
        $trap->add(Trap::log('x', 'ERROR'));

        $level = $trap->get(EventFacets::class)->call(['fields' => ['level']])['facets']['level'];

        Assert::same(\array_column($level['values'], 'value'), ['ERROR', 'WARNING']);
    }

    public function testEqualCountsGoByTheBytesOfTheValue(): void
    {
        $trap = new Trap();
        foreach (['9', '10', '1a'] as $level) {
            $trap->add(Trap::log('x', $level));
        }

        $level = $trap->get(EventFacets::class)->call(['fields' => ['level']])['facets']['level'];

        Assert::same(\array_map(\strval(...), \array_column($level['values'], 'value')), ['10', '1a', '9']);
    }

    public function testFieldsLeaveTheOtherFacetsOut(): void
    {
        $trap = new Trap();
        $trap->add(Trap::log('x'));

        $result = $trap->get(EventFacets::class)->call(['fields' => ['type', 'level']]);

        Assert::same(\array_keys($result['facets']), ['type', 'level']);
    }

    public function testNothingMatchingGivesNoFacets(): void
    {
        $trap = new Trap();
        $trap->add(Trap::dump('x'));

        $result = $trap->get(EventFacets::class)->call(['type' => 'monolog']);

        // An object in JSON, as the output schema declares, not an empty list
        Assert::same(\json_encode($result), '{"total":0,"facets":{},"complete":true}');
        Assert::same(JsonSchema::errors($result, $trap->get(EventFacets::class)->outputSchema()), []);
    }

    public function testOutOfTimeTellsTheCountsAreIncomplete(): void
    {
        $trap = new Trap();
        $trap->add(Trap::dump('a'));
        $trap->add(Trap::dump('b'));
        $tool = new EventFacets(
            $trap->store,
            $trap->get(EventViews::class),
            $trap->get(EventFilterArguments::class),
            new Scan(budget: 0.0),
        );

        $result = $tool->call([]);

        // The first record is checked all the same
        Assert::same([$result['total'], $result['complete']], [1, false]);
    }

    #[DataSet([['fields' => ['nope']], 'Unknown facet `nope`'], 'unknown facet')]
    #[DataSet([['fields' => []], '`fields` must be'], 'empty list')]
    #[DataSet([['limit' => 0], '`limit`'], 'limit below one')]
    #[DataSet([['where' => ['nope' => 'x']], 'Unknown field `nope`'], 'filter of events_list')]
    public function testRejectsArgumentsThatTakeNothing(array $arguments, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        (new Trap())->get(EventFacets::class)->call($arguments);
    }
}
