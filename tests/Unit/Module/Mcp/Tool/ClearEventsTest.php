<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\Tool\ClearEvents;
use Buggregator\Trap\Module\Mcp\Tool\Cursor;
use Buggregator\Trap\Module\Mcp\Tool\EventFilter;
use Buggregator\Trap\Module\Mcp\Tool\ListEvents;
use Buggregator\Trap\Module\Mcp\Tool\Scan;
use Buggregator\Trap\Module\Tracing\Mcp\ListTraces;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Buggregator\Trap\Tests\Unit\Server\Event\Stub\RecordingListener;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ClearEvents::class)]
#[Covers(EventFilter::class)]
#[Covers(Cursor::class)]
final class ClearEventsTest
{
    public function testClearsAll(): void
    {
        $trap = self::trap();
        $listener = new RecordingListener();
        $trap->store->listen($listener);

        $result = $trap->get(ClearEvents::class)->call([]);

        Assert::same($result, ['removed' => 3]);
        Assert::count($trap->store, 0);
        Assert::same($listener->calls, ['cleared']);
    }

    #[DataSet([['type' => 'var-dump'], 2, ['monolog@default']], 'type')]
    #[DataSet([['type' => ['var-dump', 'monolog']], 3, []], 'types')]
    #[DataSet([['project' => 'shop'], 1, ['monolog@default', 'var-dump@default']], 'project')]
    #[DataSet([['type' => 'var-dump', 'project' => 'default'], 1, ['monolog@default', 'var-dump@shop']], 'type and project')]
    #[DataSet([['type' => 'smtp'], 0, ['monolog@default', 'var-dump@default', 'var-dump@shop']], 'nothing matches')]
    #[DataSet([['search' => 'SHOP'], 1, ['monolog@default', 'var-dump@default']], 'search')]
    #[DataSet([['where' => ['level' => 'error']], 1, ['var-dump@default', 'var-dump@shop']], 'field')]
    #[DataSet([['to' => '2023-11-15T00:00:00Z'], 2, ['monolog@default']], 'caught before a time')]
    #[DataSet([['project' => ['shop', 'default'], 'search' => 'dump'], 2, ['monolog@default']], 'projects and search')]
    public function testDeletesMatchingEvents(array $arguments, int $removed, array $left): void
    {
        $trap = self::trap();

        $result = $trap->get(ClearEvents::class)->call($arguments);

        Assert::same($result, ['removed' => $removed]);
        Assert::same(self::types($trap), $left);
    }

    public function testDeletionReachesListeners(): void
    {
        $trap = self::trap();
        $listener = new RecordingListener();
        $trap->store->listen($listener);

        $trap->get(ClearEvents::class)->call(['type' => 'monolog']);

        Assert::count($listener->calls, 1);
        Assert::string((string) $listener->calls[0])->startsWith('removed:');
    }

    public function testClearOfAllButPinnedForgetsThePushedOutEventsAndAFilteredOneDoesNot(): void
    {
        $trap = self::trap();
        self::pin($trap, 'monolog');
        $forgot = 0;
        $trap->store->watchPushOut(static fn() => null, static function () use (&$forgot): void {
            ++$forgot;
        });

        $trap->get(ClearEvents::class)->call(['type' => 'var-dump', 'project' => 'shop']);
        Assert::same($forgot, 0);

        $trap->get(ClearEvents::class)->call([]);
        Assert::same($forgot, 1);
    }

    public function testKeepsPinnedEvents(): void
    {
        $trap = self::trap();
        $pinned = self::pin($trap, 'monolog');
        $listener = new RecordingListener();
        $trap->store->listen($listener);

        $result = $trap->get(ClearEvents::class)->call([]);

        Assert::same($result, ['removed' => 2, 'kept_pinned' => 1]);
        Assert::same(self::types($trap), ['monolog@default']);
        Assert::true($trap->store->isPinned($pinned));
        Assert::count($listener->calls, 2);
        Assert::false(\in_array('cleared', $listener->calls, true));
    }

    #[DataSet([['type' => 'monolog'], ['removed' => 0, 'kept_pinned' => 1], 3], 'pinned matches')]
    #[DataSet([['type' => 'var-dump'], ['removed' => 2], 1], 'pinned does not match')]
    public function testKeepsMatchingPinnedEvents(array $arguments, array $expected, int $left): void
    {
        $trap = self::trap();
        self::pin($trap, 'monolog');

        $result = $trap->get(ClearEvents::class)->call($arguments);

        Assert::same($result, $expected);
        Assert::count($trap->store, $left);
    }

    #[DataSet([[], ['cleared']], 'all')]
    #[DataSet([['type' => 'monolog'], ['removed']], 'filtered')]
    public function testIncludePinnedDeletesPinnedEvents(array $arguments, array $calls): void
    {
        $trap = self::trap();
        $pinned = self::pin($trap, 'monolog');
        $listener = new RecordingListener();
        $trap->store->listen($listener);

        $result = $trap->get(ClearEvents::class)->call([...$arguments, 'include_pinned' => true]);

        Assert::same($result, ['removed' => $arguments === [] ? 3 : 1]);
        Assert::null($trap->store->get($pinned));
        Assert::same(\array_map(static fn(string $call): string => \explode(':', $call)[0], $listener->calls), $calls);
    }

    public function testNonBooleanIncludePinnedDeletesNothing(): void
    {
        $trap = self::trap();
        self::pin($trap, 'monolog');

        try {
            $trap->get(ClearEvents::class)->call(['include_pinned' => 'yes']);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), '`include_pinned` must be a boolean.');
        }

        Assert::count($trap->store, 3);
    }

    public function testRepeatedCallRemovesNothing(): void
    {
        $trap = self::trap();
        $tool = $trap->get(ClearEvents::class);
        $tool->call(['type' => 'var-dump']);

        Assert::same($tool->call(['type' => 'var-dump']), ['removed' => 0]);
    }

    public function testUnknownTypeFails(): never
    {
        $trap = self::trap();

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('Unknown event type `nope`');

        $trap->get(ClearEvents::class)->call(['type' => 'nope']);
    }

    #[DataSet([['type' => []], '`type` must be a string or a non-empty list of strings.'], 'no types')]
    #[DataSet([['project' => []], '`project` must be a string or a non-empty list of strings.'], 'no projects')]
    #[DataSet([['where' => []], '`where` must be an object of at least one field name and value'], 'no fields')]
    #[DataSet([['regex' => true], '`regex` needs `search`, the pattern to match.'], 'regex without search')]
    public function testEmptyConditionDeletesNothing(array $arguments, string $message): void
    {
        $trap = self::trap();

        try {
            $trap->get(ClearEvents::class)->call($arguments);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->startsWith($message);
        }

        Assert::count($trap->store, 3);
    }

    #[DataSet(['typo'], 'no separator')]
    #[DataSet(['abc:x1'], 'not a number')]
    #[DataSet([':'], 'separator only')]
    #[DataSet([5], 'number')]
    #[DataSet([true], 'boolean')]
    #[DataSet([[]], 'array')]
    public function testMalformedCursorDeletesNothing(mixed $since): void
    {
        $trap = self::trap();

        try {
            $trap->get(ClearEvents::class)->call(['since' => $since]);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->startsWith('`since` must be a `cursor`');
        }

        Assert::count($trap->store, 3);
    }

    public function testCursorOfThisStoreDeletesOnlyNewerEvents(): void
    {
        $trap = self::trap();
        $cursor = $trap->get(ListEvents::class)->call(['order' => 'newest', 'limit' => 1])['cursor'];
        $new = $trap->add(Trap::log('new'));

        $result = $trap->get(ClearEvents::class)->call(['since' => $cursor]);

        Assert::same($result, ['removed' => 1]);
        Assert::count($trap->store, 3);
        Assert::null($trap->store->record($new->event->uuid));
    }

    public function testCursorAtTheStartDeletesAllUnpinned(): void
    {
        $trap = self::trap();
        self::pin($trap, 'monolog');

        $result = $trap->get(ClearEvents::class)->call(['since' => Cursor::encode(Cursor::EVENTS, $trap->store->id, 0)]);

        Assert::same($result, ['removed' => 2, 'kept_pinned' => 1]);
        Assert::same(self::types($trap), ['monolog@default']);
    }

    public function testCursorWithLeadingSpaceDeletesNothing(): void
    {
        $trap = self::trap();

        self::assertFailsOnCursor($trap, ' e.' . $trap->store->id . ':1');
    }

    public function testExactCursorAcceptsTheLatestChangeOnly(): void
    {
        Assert::same(Cursor::exact('e.abc:7', Cursor::EVENTS, 'abc', 7), 7);
        Assert::null(Cursor::exact('e.abc:8', Cursor::EVENTS, 'abc', 7));
    }

    public function testCursorOfTracesDeletesNothing(): void
    {
        $trap = self::trap();
        $cursor = $trap->get(ListTraces::class)->call([])['cursor'];

        try {
            $trap->get(ClearEvents::class)->call(['since' => $cursor]);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->startsWith('`since` is a cursor of the traces, of `traces_list`');
        }

        Assert::count($trap->store, 3);
    }

    public function testCursorOfEarlierRunDeletesNothing(): void
    {
        $earlier = self::trap();
        $cursor = $earlier->get(ListEvents::class)->call([])['cursor'];
        $trap = self::trap();

        self::assertFailsOnCursor($trap, $cursor);
    }

    public function testCursorAheadOfStoreDeletesNothing(): void
    {
        $trap = self::trap();

        self::assertFailsOnCursor($trap, 'e.' . $trap->store->id . ':' . ($trap->store->cursor() + 1));
    }

    public function testEmptyCursorDeletesNothing(): void
    {
        self::assertFailsOnCursor(self::trap(), '');
    }

    #[DataSet(['since'])]
    #[DataSet(['type'])]
    #[DataSet(['project'])]
    #[DataSet(['from'])]
    #[DataSet(['to'])]
    #[DataSet(['search'])]
    #[DataSet(['regex'])]
    #[DataSet(['where'])]
    #[DataSet(['include_pinned'])]
    public function testNullArgumentDeletesNothing(string $name): void
    {
        $trap = self::trap();

        try {
            $trap->get(ClearEvents::class)->call([$name => null]);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), "`$name` is null: leave the argument out instead.");
        }

        Assert::count($trap->store, 3);
    }

    #[DataSet([['type' => ''], '`type` has an empty string'], 'type')]
    #[DataSet([['project' => ''], '`project` has an empty string'], 'project')]
    #[DataSet([['search' => ''], '`search` must be a non-empty string.'], 'search')]
    #[DataSet([['where' => ['level' => '']], '`where.level` has an empty string'], 'where')]
    public function testEmptyStringDeletesNothing(array $arguments, string $message): void
    {
        $trap = self::trap();

        try {
            $trap->get(ClearEvents::class)->call($arguments);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->startsWith($message);
        }

        Assert::count($trap->store, 3);
    }

    public function testTooLongDurationDeletesNothing(): void
    {
        $trap = self::trap();

        try {
            $trap->get(ClearEvents::class)->call(['to' => '100000000w']);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->startsWith('`to` must be a duration of at most 100 years');
        }

        Assert::count($trap->store, 3);
    }

    public function testFailingRegexDeletesNothing(): void
    {
        $trap = self::trap();
        $trap->add(Trap::dump(\str_repeat('a', 40) . 'b'));
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        // Without JIT the limit is of backtracking: the error is the same on every platform
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');

        try {
            $trap->get(ClearEvents::class)->call(['search' => '(a+)+$', 'regex' => true]);
            Assert::fail('The call must fail.');
        } catch (PatternFailed $e) {
            Assert::same(ErrorKind::of($e), ErrorKind::LimitExceeded);
            Assert::string($e->getMessage())->contains('Backtrack limit exhausted');
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }

        Assert::count($trap->store, 4);
    }

    public function testIsDestructiveAndIdempotent(): void
    {
        $tool = (new Trap())->get(ClearEvents::class);

        Assert::same($tool->name(), 'events_clear');
        Assert::same($tool->oldRoute()->name, 'clear_events');
        Assert::same($tool->title(), 'Clear events');
        Assert::same($tool->annotations(), [
            'readOnlyHint' => false,
            'destructiveHint' => true,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ]);
        Assert::same(
            \array_keys($tool->inputSchema()['properties']),
            ['since', 'type', 'project', 'from', 'to', 'search', 'regex', 'where', 'include_pinned'],
        );
    }

    #[DataSet([null, 'after 5 seconds'], 'default budget')]
    #[DataSet([0.25, 'after 0.25 seconds'], 'custom budget')]
    #[DataSet([1 / 3, 'after 0.333 seconds'], 'rounded budget')]
    public function testDescriptionStatesTheScanBudget(?float $budget, string $sentence): void
    {
        $trap = new Trap();
        $budget === null or $trap->container->set(new Scan($budget));

        $description = $trap->get(ClearEvents::class)->description();

        Assert::string($description)->contains("A call stops checking events $sentence")->contains('`incomplete: true`');
    }

    #[DataSet([[]], 'all')]
    #[DataSet([['type' => 'smtp']], 'none')]
    #[DataSet([['type' => 'monolog']], 'pinned kept')]
    public function testResultConformsToOutputSchema(array $arguments): void
    {
        $trap = self::trap();
        self::pin($trap, 'monolog');
        $tool = $trap->get(ClearEvents::class);

        $result = $tool->call($arguments);

        Assert::same(JsonSchema::errors($result, $tool->outputSchema()), []);
    }

    private static function assertFailsOnCursor(Trap $trap, string $cursor): void
    {
        try {
            $trap->get(ClearEvents::class)->call(['since' => $cursor]);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())
                ->startsWith('`since` must be a `cursor` of this run of Trap')
                ->contains('take a fresh one from `events_list`')
                ->contains('leave `since` out');
        }

        Assert::count($trap->store, 3);
    }

    private static function trap(): Trap
    {
        $trap = new Trap();
        $trap->add(Trap::dump('dump'));
        $trap->add(Trap::log('log'));
        $trap->add(Trap::dump('shop dump', ['project' => 'shop']));

        return $trap;
    }

    /**
     * @return non-empty-string The UUID of the pinned event.
     */
    private static function pin(Trap $trap, string $type): string
    {
        foreach ($trap->store as $uuid => $event) {
            if ($event->type === $type) {
                $trap->store->pin($uuid);
                return $uuid;
            }
        }

        throw new \LogicException("No `$type` event.");
    }

    /**
     * @return list<string>
     */
    private static function types(Trap $trap): array
    {
        $types = \array_map(
            static fn(Event $event): string => "$event->type@{$event->projectKey()}",
            \iterator_to_array($trap->store, false),
        );
        \sort($types);

        return $types;
    }
}
