<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Telemetry;

use Buggregator\Trap\Server\Config\Telemetry as Config;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Feedback;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryListener;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(TelemetryStore::class)]
#[Test]
final class TelemetryStoreTest
{
    public function testStoresTransactionsAndSpansByTrace(): void
    {
        $store = new TelemetryStore();

        $store->add(self::batch('default', transactions: [self::transaction('t1', 'a')], spans: [self::span('t1', 's1')]));

        $trace = $store->trace('t1');
        Assert::notBlank($trace);
        Assert::same(\array_keys($trace->transactions), ['a']);
        Assert::same(\array_keys($trace->spans), ['s1']);
        Assert::null($store->trace('t2'));
    }

    public function testSpanWithStoredIdReplacesIt(): void
    {
        $store = new TelemetryStore(self::config(maxSpans: 2));

        $store->add(self::batch('default', spans: [self::span('t1', 's1'), self::span('t1', 's1', 'again')]));
        $store->add(self::batch('default', spans: [self::span('t2', 's2')]));

        Assert::same($store->trace('t1')?->spans['s1']->description, 'again');
        Assert::notBlank($store->trace('t2'));
    }

    public function testDropsLeastRecentlyUpdatedTracesAboveTheLimit(): void
    {
        $store = new TelemetryStore(self::config(maxSpans: 2));

        $store->add(self::batch('default', spans: [self::span('t1', 's1')]));
        $store->add(self::batch('default', spans: [self::span('t2', 's2')]));
        $store->add(self::batch('default', spans: [self::span('t1', 's3')]));
        $store->add(self::batch('default', spans: [self::span('t3', 's4')]));

        Assert::same(\array_keys($store->traces()), ['t3']);
    }

    public function testSingleTraceAboveTheLimitKeepsItsNewestSpans(): void
    {
        $store = new TelemetryStore(self::config(maxSpans: 10));
        $spans = \array_map(static fn(int $i): Span => self::span('t1', "s$i"), \range(1, 12));

        $store->add(self::batch('default', spans: $spans));

        Assert::same(\array_keys($store->trace('t1')?->spans ?? []), ['s4', 's5', 's6', 's7', 's8', 's9', 's10', 's11', 's12']);
    }

    public function testDropsOldestLogsAndMetricsAboveTheLimits(): void
    {
        $store = new TelemetryStore(self::config(maxLogs: 10, maxMetrics: 1));

        $store->add(self::batch('default', logs: \array_map(self::log(...), \range(1, 11))));
        $store->add(self::batch('default', metrics: [self::metric('m1'), self::metric('m2')]));

        Assert::same(\array_map(static fn(Log $log): string => $log->body, $store->logs()), \array_map('strval', \range(3, 11)));
        Assert::same(\array_map(static fn(Metric $metric): string => $metric->name, $store->metrics()), ['m2']);
    }

    public function testDropsOldestFeedbackAboveItsLimit(): void
    {
        $store = new TelemetryStore();
        $batch = new Batch('default');
        foreach (\range(1, TelemetryStore::MAX_FEEDBACK + 1) as $i) {
            $batch->feedback[] = self::feedback("f$i");
        }

        $store->add($batch);

        Assert::count($store->feedback(), TelemetryStore::MAX_FEEDBACK - \intdiv(TelemetryStore::MAX_FEEDBACK, 10));
        Assert::same(\array_slice($store->feedback(), -1)[0]->id, 'f' . (TelemetryStore::MAX_FEEDBACK + 1));
    }

    public function testClearKeepsFeedbackOfOtherProjectsAndOnKeptErrors(): void
    {
        $store = new TelemetryStore();
        $batch = new Batch('a');
        $batch->feedback = [self::feedback('f1', 'a', 'E1-E1'), self::feedback('f2', 'a', 'e2'), self::feedback('f3', 'b')];
        $store->add($batch);

        $store->clear('a', keepFeedbackOn: ['e1e1']);

        Assert::same(\array_map(static fn(Feedback $f): string => $f->id, $store->feedback()), ['f1', 'f3']);
        $store->clear();
        Assert::same($store->feedback(), []);
    }

    public function testInvalidLimitsFallBackToDefaults(): void
    {
        $store = new TelemetryStore(self::config(maxSpans: 0, maxLogs: -1, maxMetrics: 0));

        $store->add(self::batch('default', logs: \array_map(self::log(...), \range(1, 100))));

        Assert::count($store->logs(), 100);
    }

    public function testClearsOneProject(): void
    {
        $store = new TelemetryStore();
        $store->add(self::batch('a', transactions: [self::transaction('t1', 'x', 'a')], logs: [self::log(1, 'a')], metrics: [self::metric('m', 'a')]));
        $store->add(self::batch('b', spans: [self::span('t1', 's', 'b', 'b')], logs: [self::log(2, 'b')]));
        $store->add(self::batch('a', spans: [self::span('t2', 's2', '', 'a')]));

        $store->clear('a');

        Assert::same(\array_keys($store->traces()), ['t1']);
        Assert::same($store->trace('t1')?->transactions, []);
        Assert::same(\array_keys($store->trace('t1')?->spans ?? []), ['s']);
        Assert::count($store->logs(), 1);
        Assert::same($store->metrics(), []);
    }

    public function testClearsWhatCameUntilAMomentByTheClockOfTrap(): void
    {
        $now = 100.0;
        $store = new TelemetryStore(clock: static function () use (&$now): float {
            return $now;
        });
        // The times of the senders are far in the past: the clock of Trap decides
        $early = self::batch('a', transactions: [self::transaction('t1', 'x', 'a')], spans: [self::span('t1', 's1', '', 'a')], logs: [self::log(1, 'a')], metrics: [self::metric('m1', 'a')]);
        $early->feedback = [self::feedback('f1', 'a', time: 100.0)];
        $store->add($early);
        $store->add(self::batch('b', logs: [self::log(2, 'b')]));
        $now = 200.0;
        $late = self::batch('a', spans: [self::span('t1', 's2', '', 'a')], logs: [self::log(3, 'a')], metrics: [self::metric('m2', 'a')]);
        $late->feedback = [self::feedback('f2', 'a', time: 200.0)];
        $store->add($late);

        $store->clear('a', until: 150.0);

        Assert::same($store->trace('t1')?->transactions, []);
        Assert::same(\array_keys($store->trace('t1')?->spans ?? []), ['s2']);
        Assert::same(\array_map(static fn(Log $log): string => $log->id, $store->logs()), ['l2', 'l3']);
        Assert::same(\array_map(static fn(Metric $metric): string => $metric->name, $store->metrics()), ['m2']);
        Assert::same(\array_map(static fn(Feedback $feedback): string => $feedback->id, $store->feedback()), ['f2']);

        $store->clear(until: 200.0);

        Assert::same($store->traces(), []);
        Assert::same($store->logs(), []);
        Assert::same($store->feedback(), []);
    }

    public function testClearsEverything(): void
    {
        $store = new TelemetryStore();
        $store->add(self::batch('a', spans: [self::span('t1', 's')], logs: [self::log(1)]));

        $store->clear();

        Assert::same($store->traces(), []);
        Assert::same($store->logs(), []);
    }

    public function testTellsListenersTheStoredKinds(): void
    {
        $store = new TelemetryStore();
        $listener = new class implements TelemetryListener {
            public array $calls = [];

            public function stored(string $project, array $kinds): void
            {
                $this->calls[] = [$project, $kinds];
            }
        };
        $store->listen($listener);

        $store->add(self::batch('shop', spans: [self::span('t1', 's')], metrics: [self::metric('m')]));
        $store->add(self::batch('shop'));
        $store->add(self::batch('default', logs: [self::log(1)]));
        $batch = new Batch('shop');
        $batch->feedback[] = self::feedback('f1', 'shop');
        $store->add($batch);

        Assert::same($listener->calls, [['shop', ['trace', 'metric']], ['default', ['log']], ['shop', ['feedback']]]);
    }

    public function testFailingListenerIsLoggedAndTheNextOneIsTold(): void
    {
        $log = new BufferedOutput();
        $store = new TelemetryStore(logger: new Logger($log));
        $store->listen(new class implements TelemetryListener {
            public function stored(string $project, array $kinds): void
            {
                throw new \RuntimeException('closed socket');
            }
        });
        $listener = new class implements TelemetryListener {
            public array $calls = [];

            public function stored(string $project, array $kinds): void
            {
                $this->calls[] = [$project, $kinds];
            }
        };
        $store->listen($listener);

        $store->add(self::batch('shop', logs: [self::log(1)]));

        Assert::same($listener->calls, [['shop', ['log']]]);
        Assert::string($log->fetch())->contains('Telemetry: a listener failed')->contains('closed socket');
    }

    public function testEveryChangeOfATraceTakesTheNextSequenceNumber(): void
    {
        $now = 100.0;
        $store = new TelemetryStore(clock: static function () use (&$now): float {
            return $now;
        });

        $store->add(self::batch('default', transactions: [self::transaction('t1', 'a')], spans: [self::span('t2', 's1')]));
        $now = 105.0;
        $store->add(self::batch('default', spans: [self::span('t1', 's2')], logs: [self::log(1)]));
        $store->add(self::batch('default', logs: [self::log(2)]));

        Assert::same($store->cursor(), 3);
        Assert::same(\array_keys($store->traces()), ['t2', 't1']);
        Assert::same($store->trace('t2')?->seq, 2);
        Assert::same($store->trace('t2')?->updatedAt, 100.0);
        Assert::same($store->trace('t1')?->seq, 3);
        Assert::same($store->trace('t1')?->updatedAt, 105.0);
    }

    public function testErrorLinePushedOutOrClearedChangesTheCountsNotTheTrace(): void
    {
        $now = 100.0;
        $store = new TelemetryStore(self::config(maxLogs: 3), static function () use (&$now): float {
            return $now;
        });
        $error = static fn(string $id, string $project): Log => new Log($id, $project, 'error', 'x', 1.0, Source::Sentry, 'tr');
        $store->add(self::batch('default', spans: [self::span('tr', 's1')]));
        $store->add(self::batch('shop', logs: [$error('e1', 'shop')]));
        $store->add(self::batch('billing', logs: [$error('e2', 'billing')]));
        $seq = $store->trace('tr')?->seq;
        $now = 200.0;

        $store->add(self::batch('default', logs: [self::log(1), self::log(2)]));
        $pushedOut = $store->traceLogs('tr');
        $store->clear('billing');

        Assert::same($pushedOut, ['billing' => [1, 1]]);
        Assert::same($store->traceLogs('tr'), []);
        Assert::same($store->trace('tr')?->seq, $seq);
        Assert::same($store->trace('tr')?->updatedAt, 100.0);
    }

    public function testStoresHaveDifferentIds(): void
    {
        Assert::notSame((new TelemetryStore())->id, (new TelemetryStore())->id);
    }

    public function testDurationsAreBoundedToAYear(): void
    {
        Assert::same(Span::durationBetween(-9e15, 9e15), Span::MAX_DURATION_MS);
        Assert::same(Span::durationBetween(2.0, 1.0), 0);
        Assert::same(Span::durationBetween(1.0, 1.25), 250);
        Assert::null(Span::durationBetween(null, 1.0));
    }

    private static function config(int $maxSpans = 10_000, int $maxLogs = 5_000, int $maxMetrics = 5_000): Config
    {
        $config = new Config();
        $config->maxSpans = $maxSpans;
        $config->maxLogs = $maxLogs;
        $config->maxMetrics = $maxMetrics;

        return $config;
    }

    /**
     * @param non-empty-string $project
     */
    private static function batch(
        string $project,
        array $transactions = [],
        array $spans = [],
        array $logs = [],
        array $metrics = [],
    ): Batch {
        $batch = new Batch($project);
        $batch->transactions = $transactions;
        $batch->spans = $spans;
        $batch->logs = $logs;
        $batch->metrics = $metrics;

        return $batch;
    }

    private static function transaction(string $traceId, string $id, string $project = 'default'): Transaction
    {
        return new Transaction($id, $project, $traceId, null, null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, null);
    }

    private static function span(string $traceId, string $spanId, string $description = '', string $project = 'default'): Span
    {
        return new Span($project, $traceId, $spanId, null, null, 'db', $description, 'ok', 1.0, 2.0, Source::Otel, null);
    }

    private static function log(int $i, string $project = 'default'): Log
    {
        return new Log("l$i", $project, 'info', (string) $i, (float) $i, Source::Sentry);
    }

    private static function metric(string $name, string $project = 'default'): Metric
    {
        return new Metric("id-$name", $project, $name, 'counter', 1.0, 1.0, Source::Sentry);
    }

    /**
     * @param non-empty-string $id
     * @param non-empty-string $project
     */
    private static function feedback(string $id, string $project = 'default', string $eventId = '', float $time = 1.0): Feedback
    {
        return new Feedback($id, $project, $eventId, '', '', '', 'Hi', '', Feedback::SOURCE_FEEDBACK, $time);
    }
}
