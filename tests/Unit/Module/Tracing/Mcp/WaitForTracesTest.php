<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\Caller;
use Buggregator\Trap\Module\Mcp\Protocol\McpServer;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Mcp\WaitingTool;
use Buggregator\Trap\Module\Tracing\Mcp\ListTraces;
use Buggregator\Trap\Module\Tracing\Mcp\TraceFilterArguments;
use Buggregator\Trap\Module\Tracing\Mcp\WaitForTraces;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(WaitForTraces::class)]
#[Covers(ListTraces::class)]
final class WaitForTracesTest
{
    public function testReturnsTheTraceArrivingWhileItWaits(): void
    {
        $trap = new Trap();
        self::span($trap, 'a', 's1');
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since]);

        $waiting = $fiber->isSuspended();
        self::span($trap, 'b', 's1');
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::true($waiting);
        Assert::same(self::ids($result), [self::traceId('b')]);
        Assert::false($result['timed_out']);
        Assert::false($result['has_more']);
        Assert::same(JsonSchema::errors($result, $trap->get(WaitForTraces::class)->outputSchema()), []);
        self::assertListed($trap, ['since' => $since], $result);
    }

    public function testABatchShortOfTheFilterDoesNotEndTheWait(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $arguments = ['since' => $since, 'trace_id' => self::traceId('a'), 'has_root' => true, 'spans' => ['op' => 'db*']];
        $fiber = self::wait($trap, $arguments);

        self::span($trap, 'a', 's1', 'db.query');
        $fiber->resume();
        $waitingForTheRoot = $fiber->isSuspended();
        self::root($trap, 'a');
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::true($waitingForTheRoot);
        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::same($result['traces'][0]['span_count'], 2);
        Assert::false($result['timed_out']);
    }

    public function testErrorAfterTheSpansEndsAWaitForErrors(): void
    {
        $trap = new Trap();
        self::span($trap, 'a', 's1');
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'has_errors' => true]);

        $trap->add(Trap::sentry(['contexts' => ['trace' => ['trace_id' => self::traceId('a')]]]));
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::same($result['traces'][0]['exceptions'], 1);
    }

    public function testWaitsForTheCountAndLeavesTheRestToTheCursor(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 2]);

        self::span($trap, 'a', 's1');
        $fiber->resume();
        $waiting = $fiber->isSuspended();
        self::span($trap, 'b', 's1');
        self::span($trap, 'c', 's1');
        $fiber->resume();
        $result = $fiber->getReturn();
        $next = $trap->get(ListTraces::class)->call(['since' => $result['cursor']]);

        Assert::true($waiting);
        Assert::same(self::ids($result), [self::traceId('a'), self::traceId('b')]);
        Assert::true($result['has_more']);
        Assert::same(self::ids($next), [self::traceId('c')]);
    }

    public function testTimeoutReturnsWhatChanged(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 3, 'timeout' => 0.05]);

        self::span($trap, 'a', 's1');
        while (!$fiber->isTerminated()) {
            \usleep(1_000);
            $fiber->resume();
        }
        $result = $fiber->getReturn();

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::true($result['timed_out']);
        self::assertListed($trap, ['since' => $since, 'count' => 3], $result);
    }

    public function testTraceGoneWhileItWaitsIsNotReturned(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 2, 'timeout' => 0.05]);

        self::span($trap, 'a', 's1');
        $fiber->resume();
        $trap->get(TelemetryStore::class)->clear();
        while (!$fiber->isTerminated()) {
            \usleep(1_000);
            $fiber->resume();
        }
        $result = $fiber->getReturn();

        Assert::same($result['traces'], []);
        Assert::true($result['timed_out']);
    }

    public function testWithoutSinceOnlyTheTracesChangedAfterTheCallCount(): void
    {
        $trap = new Trap();
        self::span($trap, 'a', 's1');

        $result = $trap->get(WaitForTraces::class)->call(['timeout' => 0]);

        Assert::same($result['traces'], []);
        Assert::true($result['timed_out']);
        Assert::same($result['cursor'], 't.' . $trap->get(TelemetryStore::class)->id . ':1');
    }

    public function testOutsideFiberChecksOnce(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        self::span($trap, 'a', 's1');

        $result = $trap->get(WaitForTraces::class)->call(['since' => $since, 'count' => 2]);

        Assert::same(self::ids($result), [self::traceId('a')]);
        Assert::true($result['timed_out']);
    }

    public function testStopsWhenTheClientDisconnects(): void
    {
        $trap = new Trap();
        $tool = $trap->get(WaitForTraces::class);
        $caller = $trap->get(Caller::class);
        $gone = false;
        $disconnected = static function () use (&$gone): bool {
            return $gone;
        };
        $fiber = new \Fiber(static fn(): array => $caller->connected($disconnected, static fn(): array => $tool->call([])));

        $fiber->start();
        $waiting = $fiber->isSuspended();
        $gone = true;
        $fiber->resume();

        Assert::true($waiting);
        Assert::true($fiber->getReturn()['timed_out']);
    }

    public function testCursorOfAnotherStreamFails(): never
    {
        $trap = new Trap();

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`since` is a cursor of the events');

        $trap->get(WaitForTraces::class)->call(['since' => 'e.' . $trap->store->id . ':0', 'timeout' => 0]);
    }

    #[DataSet([['count' => 0], '`count` must be an integer from 1 to 50.'], 'no count')]
    #[DataSet([['count' => 51], '`count` must be an integer from 1 to 50.'], 'count above maximum')]
    #[DataSet([['timeout' => 51], '`timeout` must be a number from 0 to 50.'], 'timeout above maximum')]
    #[DataSet([['timeout' => -1], '`timeout` must be a number of at least 0.'], 'negative timeout')]
    #[DataSet([['has_root' => 'yes'], '`has_root` must be a boolean.'], 'a filter argument')]
    #[DataSet([['spans' => []], '`spans` must be a condition, an object of span fields such as `{"op": "db*"}`, or a non-empty list of them.'], 'span conditions')]
    public function testInvalidArgumentsFail(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        (new Trap())->get(WaitForTraces::class)->call($arguments + ['timeout' => 0]);
    }

    public function testIsAReadOnlyWaitWithTheFilterOfTheList(): void
    {
        $tool = (new Trap())->get(Tools::class)->get('traces_wait');

        Assert::instanceOf($tool, WaitForTraces::class);
        Assert::instanceOf($tool, WaitingTool::class);
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
        Assert::string($tool->description())->contains('`has_root: true`')->contains('`trace_get`');
        Assert::same($tool->inputSchema()['type'], 'object');
        Assert::same(\array_keys($tool->inputSchema()['properties']), ['since', ...TraceFilterArguments::ARGUMENTS, 'count', 'timeout']);
        Assert::same($tool->outputSchema()['required'], ['traces', 'cursor', 'has_more', 'timed_out']);
    }

    public function testFailsInABatch(): void
    {
        $server = new McpServer((new Trap())->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'traces_wait'], batch: true);

        Assert::true($result['isError']);
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     */
    private static function assertListed(Trap $trap, array $arguments, array $result): void
    {
        $count = $arguments['count'] ?? 1;
        unset($arguments['count']);
        $listed = $trap->get(ListTraces::class)->call($arguments + ['limit' => $count]);

        Assert::same(self::ids($result), self::ids($listed));
        Assert::same($result['cursor'], $listed['cursor']);
    }

    private static function wait(Trap $trap, array $arguments): \Fiber
    {
        $tool = $trap->get(WaitForTraces::class);
        $fiber = new \Fiber(static fn(): array => $tool->call($arguments));
        $fiber->start();

        return $fiber;
    }

    private static function cursor(Trap $trap): string
    {
        return $trap->get(ListTraces::class)->call(['limit' => 0])['cursor'];
    }

    private static function span(Trap $trap, string $trace, string $id, string $op = 'function'): void
    {
        $batch = new Batch('default');
        $batch->spans[] = new Span('default', self::traceId($trace), $id, 'root', null, $op, "$op $id", 'ok', 1.1, 1.2, Source::Sentry, 'app');
        $trap->get(TelemetryStore::class)->add($batch);
    }

    private static function root(Trap $trap, string $trace): void
    {
        $batch = new Batch('default');
        $batch->transactions[] = new Transaction('t1', 'default', self::traceId($trace), 'root', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'app');
        $trap->get(TelemetryStore::class)->add($batch);
    }

    /**
     * @return list<string>
     */
    private static function ids(array $result): array
    {
        return \array_column($result['traces'], 'trace_id');
    }

    private static function traceId(string $char): string
    {
        return \str_repeat($char, 32);
    }
}
