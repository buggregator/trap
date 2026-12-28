<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Event;

use Buggregator\Trap\Module\Profiler\Frame as ProfilerFrame;
use Buggregator\Trap\Module\Profiler\Frame\Payload;
use Buggregator\Trap\Module\Profiler\Frame\Type;
use Buggregator\Trap\Module\Profiler\InterimFrame;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileBuilder;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Server\Config\Events as Config;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\StoreListener;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Frame\Binary;
use Buggregator\Trap\Support\Uuid;
use Buggregator\Trap\Tests\Unit\Server\Event\Stub\RecordingListener;
use Nyholm\Psr7\Stream;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(EventStore::class)]
final class EventStoreTest
{
    public function testGivesTheEventsInTheOrderOfTheirChanges(): void
    {
        $store = new EventStore();
        $store->add(new Event('a', 'smtp', [], 3.0));
        $store->add(new Event('b', 'smtp', [], 1.0));
        $store->add(new Event('c', 'smtp', [], 2.0));
        $store->add(new Event('a', 'smtp', ['updated' => true], 3.0));
        $store->delete('c');

        Assert::same(\array_map(static fn(Record $record): string => $record->event->uuid, $store->inChangeOrder()), ['b', 'a']);
    }

    public function testMaxEventsLimit(): void
    {
        $storage = self::store(maxEvents: 2);

        $storage->add($e1 = $this->createEvent());
        $storage->add($e2 = $this->createEvent());
        $storage->add($e3 = $this->createEvent());

        Assert::count($storage, 2);
        // In an ordered event sequence of adding events, the first event should be removed
        Assert::null($storage->get($e1->uuid));
        Assert::notNull($storage->get($e2->uuid));
        Assert::notNull($storage->get($e3->uuid));
    }

    public function testMaxEventsLimitWithSort(): void
    {
        $storage = self::store(maxEvents: 2);

        $storage->add($e1 = $this->createEvent());
        $storage->add($e2 = $this->createEvent());
        $storage->add($e3 = $this->createEvent(timestamp: \microtime(true) - 1));

        Assert::count($storage, 2);
        // new event should be added in order of timestamp, and then the first event should be removed
        Assert::null($storage->get($e3->uuid));
        Assert::notNull($storage->get($e1->uuid));
        Assert::notNull($storage->get($e2->uuid));
        // Check order of events
        $events = \iterator_to_array($storage->getIterator(), false);
        Assert::same($events[0]->uuid, $e2->uuid);
        Assert::same($events[1]->uuid, $e1->uuid);
    }

    public function testEveryChangeTakesTheNextSeq(): void
    {
        $store = self::store();

        $a = $store->add($this->createEvent('a'));
        $b = $store->add($this->createEvent('b'));
        $updated = $store->add($this->createEvent('a'));

        Assert::same([$a->seq, $b->seq, $updated->seq], [1, 2, 3]);
        Assert::same($store->cursor(), 3);
        Assert::same($store->record('a'), $updated);
    }

    public function testCursorIsZeroWhenNothingChanged(): void
    {
        Assert::same(self::store()->cursor(), 0);
    }

    public function testUpdateAddsFramesToTheStoredOnes(): void
    {
        $store = self::store();
        $store->keepFrames();
        [$first, $second] = [self::frame(), self::frame()];

        $store->add($this->createEvent('a'), $first);
        $record = $store->add($this->createEvent('a', payload: ['merged' => true]), $second);

        Assert::same($record->frames, [$first, $second]);
        Assert::same($store->get('a')?->payload, ['merged' => true]);
        Assert::count($store, 1);
    }

    public function testEventWithReplaceKeyUpdatesTheStoredOneInPlace(): void
    {
        $store = self::store();
        $store->keepFrames();
        $listener = new RecordingListener();
        $store->listen($listener);
        [$first, $second] = [self::frame(), self::frame()];
        $store->add(self::keyed('a', 'health', ['n' => 1]), $first);
        $store->pin('a');

        $record = $store->add(self::keyed('b', 'health', ['n' => 2]), $second);

        Assert::same($record->event->uuid, 'a');
        Assert::same($record->event->payload, ['n' => 2]);
        Assert::same($record->frames, [$second]);
        Assert::count($store, 1);
        Assert::true($store->isPinned('a'));
        Assert::same($listener->calls, ['added:a', 'updated:a']);
    }

    public function testUuidOfTheReplacingEventLeadsToTheStoredOne(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health', ['n' => 1]));
        $store->add(self::keyed('b', 'health', ['n' => 2]));

        Assert::same($store->get('b')?->uuid, 'a');
        Assert::same($store->record('b')?->event->payload, ['n' => 2]);
        Assert::true($store->pin('b'));
        Assert::true($store->isPinned('a'));
    }

    public function testNextRequestOfTheReplacingEventAddsToTheStoredOne(): void
    {
        $store = self::store();
        $store->keepFrames();
        [$first, $second, $third] = [self::frame(), self::frame(), self::frame()];
        $store->add(self::keyed('a', 'health', sticky: true), $first);
        $store->add(self::keyed('b', 'health'), $second);

        $record = $store->add($this->createEvent('b', type: 'monolog', payload: ['more' => true]), $third);

        Assert::same($record->event->uuid, 'a');
        Assert::same($record->frames, [$second, $third]);
        Assert::same($record->event->replaceKey, 'health');
        Assert::true($record->event->sticky);
        Assert::count($store, 1);
    }

    public function testStoredEventOfTheUuidWinsOverAnAlias(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        $store->add(self::keyed('b', 'health'));
        $store->add($this->createEvent('b', type: 'sentry'));

        Assert::same($store->get('b')?->type, 'sentry');
        Assert::same($store->get('a')?->type, 'monolog');
    }

    public function testEventKeepsTheStickinessItCameWith(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health', sticky: true));

        $record = $store->add($this->createEvent('a', type: 'monolog'));

        Assert::true($record->event->sticky);
        Assert::same($record->event->replaceKey, 'health');
    }

    public function testReplaceKeyMatchesWithinProjectAndType(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));

        $store->add(self::keyed('b', 'health', type: 'sentry'));
        $store->add(self::keyed('c', 'health', project: 'other'));
        $store->add(self::keyed('d', 'other key'));

        Assert::count($store, 4);
    }

    public function testDeletedEventIsNotReplaced(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        $store->add(self::keyed('b', 'health'));
        $store->delete('b');

        $store->add(self::keyed('c', 'health'));

        Assert::null($store->get('a'));
        Assert::null($store->get('b'));
        Assert::same($store->get('c')?->uuid, 'c');
    }

    public function testClearForgetsTheKeys(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        $store->clear();

        $store->add(self::keyed('b', 'health'));

        Assert::same($store->get('b')?->uuid, 'b');
    }

    public function testEveryReplacingUuidLeadsToTheEvent(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        $store->add(self::keyed('b', 'health'));
        $store->add(self::keyed('c', 'health'));

        Assert::same($store->get('b')?->uuid, 'a');
        Assert::same($store->get('c')?->uuid, 'a');
    }

    public function testOldestAliasGoesPastTheLimit(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        for ($i = 0; $i <= EventStore::MAX_ALIASES; ++$i) {
            $store->add(self::keyed("r$i", 'health'));
        }

        Assert::null($store->get('r0'));
        Assert::same($store->get('r1')?->uuid, 'a');
    }

    /**
     * The payload of the event has the UUID it came with in its links, as of the attachments of a mail.
     */
    public function testLastUuidOfAStoredEventStaysPastTheLimit(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'report'));
        $store->add(self::keyed('c', 'report'));
        $store->add(self::keyed('h', 'health'));
        for ($i = 0; $i <= EventStore::MAX_ALIASES; ++$i) {
            $store->add(self::keyed("h$i", 'health'));
        }

        Assert::same($store->get('c')?->uuid, 'a');
        Assert::null($store->get('h0'));
    }

    public function testDigitsOnlyUuidIsPushedOut(): void
    {
        $store = self::store(maxEvents: 1);
        $store->add($this->createEvent('123', timestamp: 1.0));

        $store->add($this->createEvent('b', timestamp: 2.0));

        Assert::null($store->get('123'));
        Assert::same($store->get('b')?->uuid, 'b');
    }

    public function testEventOfAnotherTypeUnderTheUuidTakesTheKeyToIt(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'k', type: 'ray'));
        $store->add(self::keyed('a', 'k'));

        $store->add(self::keyed('b', 'k'));

        Assert::same($store->get('b')?->uuid, 'a');
        Assert::count($store, 1);
    }

    public function testEventOfAnotherTypeTakesTheUuidOfAnAliasForItself(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'k'));
        $store->add(self::keyed('b', 'k'));
        $store->add($this->createEvent('b', type: 'sentry'));

        $store->delete('b');
        $store->delete('b');

        Assert::same($store->get('a')?->type, 'monolog');
        Assert::null($store->get('b'));
    }

    public function testDeletedEventTakesItsUuidsAlong(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        $store->add(self::keyed('b', 'health'));
        $store->add(self::keyed('c', 'health'));

        $store->delete('c');

        Assert::null($store->get('a'));
        Assert::null($store->get('b'));
        Assert::count($store, 0);
    }

    public function testRequestOfAnotherTypeIsNotTakenByTheAlias(): void
    {
        $store = self::store();
        $store->add(self::keyed('a', 'health'));
        $store->add(self::keyed('b', 'health'));

        $record = $store->add($this->createEvent('b', type: 'sentry'));

        Assert::same($record->event->uuid, 'b');
        Assert::count($store, 2);
    }

    public function testNextRequestTakesNoKeyOfItsOwn(): void
    {
        $store = self::store();
        $store->add(self::keyed('c', 'health'));
        $store->add($this->createEvent('a', type: 'monolog'));

        $record = $store->add(self::keyed('a', 'health'));
        $store->add(self::keyed('d', 'health'));

        Assert::null($record->event->replaceKey);
        Assert::same($store->get('d')?->uuid, 'c');
    }

    public function testSnapshotReplacesTheStoredFrames(): void
    {
        $store = self::store();
        $store->keepFrames();
        $built = (new ProfileBuilder())->phpspy("0 a /x:1\n\n");
        $profile = static fn(): Profile => $built;
        [$first, $second] = [
            new InterimFrame(Payload::new(Type::Phpspy, $profile)),
            new ProfilerFrame(Payload::new(Type::Phpspy, $profile)),
        ];

        $store->add($this->createEvent('a'), $first);
        $record = $store->add($this->createEvent('a'), $second);

        Assert::same($record->frames, [$second]);
    }

    public function testSnapshotTakesItsOwnReplaceKey(): void
    {
        $store = self::store();
        $built = (new ProfileBuilder())->phpspy("0 a /x:1\n\n");
        $payload = Payload::new(Type::Phpspy, static fn(): Profile => $built);
        $store->add(self::keyed('a', 'live'), new InterimFrame($payload));

        $record = $store->add($this->createEvent('a', type: 'monolog'), new ProfilerFrame($payload));
        $store->add(self::keyed('b', 'live'));

        Assert::null($record->event->replaceKey);
        Assert::count($store, 2);
    }

    public function testChangedSinceListsChangesAfterTheCursorInOrder(): void
    {
        $store = self::store();
        $store->add($this->createEvent('a'));
        $store->add($this->createEvent('b'));
        $cursor = $store->cursor();
        $store->add($this->createEvent('c'));
        $store->add($this->createEvent('a'));

        Assert::same(self::uuids($store->changedSince($cursor)), ['c', 'a']);
        Assert::same(self::uuids($store->changedSince(0)), ['b', 'c', 'a']);
        Assert::same($store->changedSince($store->cursor()), []);
    }

    public function testChangedSinceSkipsDeletedEvents(): void
    {
        $store = self::store();
        $store->add($this->createEvent('a'));
        $store->add($this->createEvent('b'));

        $store->delete('a');

        Assert::same(self::uuids($store->changedSince(0)), ['b']);
    }

    public function testListenersGetEveryChange(): void
    {
        $store = self::store();
        $store->listen($listener = new RecordingListener());

        $store->add($this->createEvent('a'));
        $store->add($this->createEvent('a'));
        $store->delete('a');
        $store->delete('missing');
        $store->clear();

        Assert::same($listener->calls, ['added:a', 'updated:a', 'deleted:a', 'cleared']);
    }

    public function testListenersGetTheEventPushedOutByLimit(): void
    {
        $store = self::store(maxEvents: 1);
        $store->listen($listener = new RecordingListener());

        $store->add($this->createEvent('a', timestamp: 1.0));
        $store->add($this->createEvent('b', timestamp: 2.0));

        // The store is within the limit by the time the listeners learn of the new event
        Assert::same($listener->calls, ['added:a', 'removed:a', 'added:b']);
    }

    public function testEventOlderThanAllKeptOnesIsNotKeptAtTheLimit(): void
    {
        $store = self::store(maxEvents: 1);
        $store->listen($listener = new RecordingListener());

        $store->add($this->createEvent('new', timestamp: 2.0));
        $store->add($this->createEvent('old', timestamp: 1.0));

        Assert::same(self::uuids($store->changedSince(0)), ['new']);
        Assert::same($listener->calls, ['added:new']);
    }

    public function testLimitPushesOutTheOldestEventNotPinned(): void
    {
        $store = self::store(maxEvents: 2);
        $store->add($this->createEvent('a', timestamp: 1.0));
        $store->add($this->createEvent('b', timestamp: 2.0));
        Assert::true($store->pin('a'));

        $store->add($this->createEvent('c', timestamp: 3.0));

        Assert::same(\array_keys(\iterator_to_array($store)), ['c', 'a']);
        Assert::true($store->isPinned('a'));
    }

    public function testLimitPushesOutTheOldestPinnedEventWhenAllArePinned(): void
    {
        $store = self::store(maxEvents: 1);
        $store->add($this->createEvent('a', timestamp: 1.0));
        $store->pin('a');

        $store->add($this->createEvent('b', timestamp: 2.0));

        Assert::same(\array_keys(\iterator_to_array($store)), ['b']);
        Assert::false($store->isPinned('a'));
    }

    public function testPinOfMissingEventFails(): void
    {
        $store = self::store();

        Assert::false($store->pin('missing'));
        Assert::false($store->isPinned('missing'));
    }

    public function testHasPinnedTillTheLastPinnedEventGoes(): void
    {
        $store = self::store();
        $store->add($this->createEvent('a'));
        Assert::false($store->hasPinned());

        $store->pin('a');
        Assert::true($store->hasPinned());

        $store->delete('a');
        Assert::false($store->hasPinned());
    }

    public function testFailingListenerIsLoggedAndTheOthersGetTheChange(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERY_VERBOSE);
        $store = self::store(logger: new Logger($output));
        $store->listen(new class implements StoreListener {
            public function added(Record $record): void
            {
                throw new \RuntimeException('Listener broke.');
            }

            public function updated(Record $record, Record $previous): void {}

            public function deleted(Record $record, bool $bulk = false): void {}

            public function cleared(): void {}
        });
        $store->listen($listener = new RecordingListener());

        $record = $store->add($this->createEvent('a'));

        Assert::same($store->record('a'), $record);
        Assert::same($listener->calls, ['added:a']);
        Assert::string($output->fetch())->contains('Event store listener ')->contains('Listener broke.');
    }

    public function testFramesAreDroppedUnlessKept(): void
    {
        $store = self::store();

        $record = $store->add($this->createEvent('a'), self::frame());

        Assert::same($record->frames, []);
    }

    public function testEveryStoreHasItsOwnId(): void
    {
        $id = self::store()->id;

        Assert::string($id)->matchesRegex('/^[0-9a-f]{8}$/');
        Assert::notSame(self::store()->id, $id);
    }

    /**
     * @param int<1, max> $maxEvents
     */
    private static function store(int $maxEvents = 200, Logger $logger = new Logger()): EventStore
    {
        $config = new Config();
        $config->maxEvents = $maxEvents;

        return new EventStore($config, $logger);
    }

    private static function frame(): Binary
    {
        return new Binary(Stream::create('data'));
    }

    /**
     * @param list<Record> $records
     * @return list<non-empty-string>
     */
    private static function uuids(array $records): array
    {
        return \array_map(static fn(Record $record): string => $record->event->uuid, $records);
    }

    /**
     * @param non-empty-string $uuid
     * @param non-empty-string $key
     */
    private static function keyed(
        string $uuid,
        string $key,
        array $payload = [],
        string $type = 'monolog',
        ?string $project = null,
        bool $sticky = false,
    ): Event {
        return new Event($uuid, $type, $payload, \microtime(true), $project, replaceKey: $key, sticky: $sticky);
    }

    /**
     * @param non-empty-string|null $uuid
     */
    private function createEvent(
        ?string $uuid = null,
        ?string $type = null,
        ?array $payload = null,
        ?float $timestamp = null,
    ): Event {
        return new Event(
            uuid: $uuid ?? Uuid::uuid4(),
            type: $type ?? 'var-dump',
            payload: $payload ?? [],
            timestamp: $timestamp ?? \microtime(true),
        );
    }
}
