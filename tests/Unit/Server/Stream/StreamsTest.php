<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Stream;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(Streams::class)]
#[Covers(Since::class)]
#[Covers(LogJournal::class)]
#[Covers(TelemetryStore::class)]
#[Covers(EventStore::class)]
#[Test]
final class StreamsTest
{
    private const NOW = 1_000_000_000.0;

    private EventStore $events;
    private TelemetryStore $telemetry;
    private LogJournal $journal;
    private Streams $streams;

    /** Unix time of the clock of the stores */
    private float $now = self::NOW;

    #[BeforeTest]
    public function createStores(): void
    {
        $this->now = self::NOW;
        $this->events = new EventStore(clock: fn(): float => $this->now);
        $this->telemetry = new TelemetryStore(clock: fn(): float => $this->now);
        $this->journal = new LogJournal($this->events, $this->telemetry);
        $this->streams = new Streams($this->events, $this->telemetry, $this->journal, fn(): float => $this->now);
    }

    public function testCursorOfThisProcessTakesWhatChangedAfterIt(): void
    {
        $this->store('before');
        $since = $this->streams->since($this->streams->cursor()->encode());
        $this->store('after');

        Assert::true($since->exact);
        Assert::same($this->taken($since), ['after', 'after', 'after', 'after-log']);
    }

    public function testCursorOfThisProcessTakesAnItemChangedAfterItWhateverItsTime(): void
    {
        $this->store('ray');
        $since = $this->streams->since($this->streams->cursor()->encode());
        // Updated in place: a new number, the time it came first
        $this->events->add(new Event('ray', 'monolog', [], self::NOW - 100));

        Assert::same(\array_keys(\array_filter(
            \iterator_to_array($this->events),
            $since->takesEvent(...),
        )), ['ray']);
    }

    public function testTraceWhoseErrorCountsChangedIsAfterTheCursor(): void
    {
        $this->store('before');
        $exact = $this->streams->since($this->streams->cursor()->encode());
        $this->now += 10.0;
        $byTime = $this->streams->since((string) $this->now);
        // As the trace events do for an exception of the trace
        $this->telemetry->countsChanged(\md5('before'));

        Assert::same($this->taken($exact), ['before']);
        Assert::same($this->taken($byTime), ['before']);
    }

    public function testCursorOfAnotherProcessComparesReceiveTimes(): void
    {
        $this->store('before');
        $this->now += 10.0;
        $this->store('after');
        $cursor = $this->streams->cursor();
        $other = new Cursor(self::NOW + 5.0, 'ffffffff', $cursor->events, $cursor->traces, $cursor->logs);

        $since = $this->streams->since($other->encode());

        Assert::false($since->exact);
        Assert::same($this->taken($since), ['after', 'after', 'after', 'after-log']);
    }

    public function testPlainTimeTakesWhatCameAtItOrLater(): void
    {
        $this->store('before');
        $this->now += 10.0;
        $this->store('after');

        Assert::same($this->taken($this->streams->since((string) (self::NOW + 10.0))), ['after', 'after', 'after', 'after-log']);
        Assert::same(\count($this->taken($this->streams->since(Cursor::format(self::NOW)))), 8);
    }

    public function testCursorAheadOfTheStoresIsReadByTime(): void
    {
        $this->store('before');
        $cursor = $this->streams->cursor();
        $ahead = new Cursor($cursor->time, $cursor->process, $cursor->events + 1, $cursor->traces, $cursor->logs);

        $since = $this->streams->since($ahead->encode());

        Assert::false($since->exact);
        Assert::same(\count($this->taken($since)), 4);
    }

    public function testCursorAfterAnEventGoesOnFromIt(): void
    {
        $this->store('before');
        $record = $this->events->record('before');
        \assert($record !== null);
        $this->now += 10.0;
        $this->store('after');
        $now = $this->streams->cursor();

        $cursor = $this->streams->cursorAfter($record);

        Assert::same(
            [$cursor->time, $cursor->process, $cursor->events, $cursor->traces, $cursor->logs],
            [self::NOW, $this->streams->process, $record->seq, $now->traces, $now->logs],
        );
        // The traces and log lines of now: only the events go on from the event
        Assert::same($this->taken($this->streams->since($cursor->encode())), ['after']);
    }

    public function testCursorAfterALogLineGoesOnFromItWithTheEventsAndTracesOfNow(): void
    {
        $this->store('before');
        $this->now += 5.0;
        $this->store('after');
        $this->now += 5.0;
        $this->store('later');
        $now = $this->streams->cursor();
        // before-record 1, before-log 2, after-record 3, after-log 4, later-record 5, later-log 6
        $record = $this->events->get('after-record');
        $log = $this->telemetry->logs()[1];
        \assert($record !== null);

        $afterRecord = $this->streams->cursorAfterLog(3, $record);
        $afterLog = $this->streams->cursorAfterLog(4, $log);

        Assert::same(
            [$afterRecord->time, $afterRecord->process, $afterRecord->events, $afterRecord->traces, $afterRecord->logs],
            [self::NOW + 5.0, $this->streams->process, $now->events, $now->traces, 3],
        );
        Assert::same([$afterLog->time, $afterLog->logs], [self::NOW + 5.0, 4]);
        Assert::same($this->taken($this->streams->since($afterRecord->encode())), ['after-log', 'later', 'later-log']);
        Assert::same($this->taken($this->streams->since($afterLog->encode())), ['later', 'later-log']);
    }

    public function testCursorAfterATraceTakesTheTimeOfTheNextOne(): void
    {
        $this->store('first');
        $this->now += 10.0;
        $this->store('second');
        $this->now += 10.0;
        $this->store('third');
        $this->now += 10.0;
        $first = $this->telemetry->traces()[\md5('first')];

        $after = $this->streams->cursorAfterTrace($first->seq);
        $last = $this->streams->cursorAfterTrace($this->telemetry->cursor());

        Assert::same([$after->time, $after->traces], [self::NOW + 10.0, $first->seq]);
        Assert::same([$after->events, $after->logs], [$this->events->cursor(), $this->journal->cursor()]);
        Assert::same($last->time, self::NOW + 30.0);
    }

    public function testCursorAfterALogLineGoneTakesTheTimeOfNow(): void
    {
        $this->now += 7.0;

        $cursors = [
            $this->streams->cursorAfterLog(1, new Event('gone', 'monolog', [], self::NOW)),
            $this->streams->cursorAfterLog(2, new Log('gone-log', 'default', 'info', 'Hello', 1.0, Source::Sentry)),
        ];

        Assert::same(\array_map(static fn(Cursor $c): array => [$c->time, $c->logs], $cursors), [
            [self::NOW + 7.0, 1],
            [self::NOW + 7.0, 2],
        ]);
    }

    public function testLineOutOfTheStoresIsAfterNoCursor(): void
    {
        $gone = new Event('gone', 'monolog', [], self::NOW);
        $log = new Log('gone-log', 'default', 'info', 'Hello', 1.0, Source::Sentry);

        foreach ([$this->streams->cursor()->encode(), (string) (self::NOW - 60.0)] as $since) {
            Assert::false($this->streams->since($since)->takesLog($gone));
            Assert::false($this->streams->since($since)->takesLog($log));
            Assert::false($this->streams->since($since)->takesEvent($gone));
        }
    }

    public function testUntilTakesWhatIsNotAfterItEvenWhenLaterThanTheClock(): void
    {
        $this->store('before');
        $until = $this->streams->until($this->streams->cursor()->encode());
        $this->store('after');

        Assert::true($until->exact);
        Assert::same($this->taken($until), ['after', 'after', 'after', 'after-log']);
        Assert::same($this->taken($this->streams->until((string) (self::NOW + 3600.0))), []);
    }

    #[DataSet([' ', 'empty'])]
    #[DataSet(['tomorrow', 'since: not a cursor or a time'])]
    #[DataSet(['1000000060', 'later than the clock of Trap'])]
    public function testRefusesSinceThatTakesNothingOrEverything(string $value, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        $this->streams->since($value);
    }

    /**
     * An event, a trace and a Monolog record and a log line of the telemetry store. The events have the time
     * a Monolog socket gives every record of a connection: its start, an hour ago.
     */
    private function store(string $name): void
    {
        $this->events->add(new Event($name, 'smtp', [], self::NOW - 3600));
        $this->events->add(new Event("{$name}-record", 'monolog', [], self::NOW - 3600));
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction($name, 'default', \md5($name), null, null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, null);
        $batch->logs[] = new Log("{$name}-log", 'default', 'info', 'Hello', 1.0, Source::Sentry);
        $this->telemetry->add($batch);
    }

    /**
     * @return list<string> The names of the events, the traces and the log lines after the cursor.
     */
    private function taken(Since $since): array
    {
        $names = [];
        foreach ($this->events as $event) {
            $event->type === 'smtp' && $since->takesEvent($event) and $names[] = $event->uuid;
        }
        foreach ($this->telemetry->traces() as $trace) {
            $since->takesTrace($trace) and $names[] = \array_key_first($trace->transactions);
        }
        foreach ($this->journal->entries() as $line) {
            if ($since->takesLog($line)) {
                $names[] = $line instanceof Event ? \substr($line->uuid, 0, -7) : $line->id;
            }
        }

        return $names;
    }
}
