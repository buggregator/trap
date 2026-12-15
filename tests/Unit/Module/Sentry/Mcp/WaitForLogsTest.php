<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Caller;
use Buggregator\Trap\Module\Mcp\Protocol\McpServer;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Mcp\WaitingTool;
use Buggregator\Trap\Module\Sentry\Mcp\ListLogs;
use Buggregator\Trap\Module\Sentry\Mcp\LogLineFilter;
use Buggregator\Trap\Module\Sentry\Mcp\WaitForLogs;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(WaitForLogs::class)]
final class WaitForLogsTest
{
    private const TRACE = '5b8efff798038103d269b633813fc60c';

    public function testReturnsTheLineArrivingWhileItWaits(): void
    {
        $trap = new Trap();
        self::log($trap, 'a');
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since]);

        $waiting = $fiber->isSuspended();
        self::record($trap, 'm1');
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::true($waiting);
        Assert::same(self::ids($result), ['m1']);
        Assert::false($result['timed_out']);
        Assert::false($result['has_more']);
        Assert::same($result['total'], 2);
        Assert::same(JsonSchema::errors($result, $trap->get(WaitForLogs::class)->outputSchema()), []);
        self::assertListed($trap, ['since' => $since], $result);
    }

    public function testLinesShortOfTheFilterDoNotEndTheWait(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'trace_id' => \strtoupper(self::TRACE), 'level' => ['error', 'fatal']]);

        self::log($trap, 'info', 'info', self::TRACE);
        self::log($trap, 'other', 'error');
        $fiber->resume();
        $waiting = $fiber->isSuspended();
        self::log($trap, 'error', 'error', self::TRACE);
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::true($waiting);
        Assert::same(self::ids($result), ['error']);
    }

    public function testWaitsForTheCountAcrossBothStoresAndLeavesTheRestToTheCursor(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 2]);

        self::log($trap, 'a');
        $fiber->resume();
        $waiting = $fiber->isSuspended();
        self::record($trap, 'm1');
        self::log($trap, 'b');
        $fiber->resume();
        $result = $fiber->getReturn();
        $next = $trap->get(ListLogs::class)->call(['since' => $result['cursor']]);

        Assert::true($waiting);
        Assert::same(self::ids($result), ['a', 'm1']);
        Assert::true($result['has_more']);
        Assert::same(self::ids($next), ['b']);
    }

    public function testRecordReplacedInPlaceCountsOnceAtItsLatestChange(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 2]);

        self::record($trap, 'm1', 'starting', 'health');
        $fiber->resume();
        self::record($trap, 'm2', 'ok', 'health');
        $fiber->resume();
        $waiting = $fiber->isSuspended();
        self::log($trap, 'a');
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::true($waiting);
        Assert::same(self::ids($result), ['m1', 'a']);
        Assert::same($result['logs'][0]['body'], 'ok');
    }

    public function testDeletedRecordDoesNotCount(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 2]);

        self::record($trap, 'm1');
        $fiber->resume();
        $trap->store->delete('m1');
        self::log($trap, 'a');
        $fiber->resume();
        $waiting = $fiber->isSuspended();
        self::log($trap, 'b');
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::true($waiting);
        Assert::same(self::ids($result), ['a', 'b']);
    }

    public function testTimeoutReturnsWhatArrivedWithoutTheLinesGoneMeanwhile(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 3, 'timeout' => 0.05]);

        self::record($trap, 'm1');
        self::log($trap, 'a');
        $fiber->resume();
        $trap->store->delete('m1');
        while (!$fiber->isTerminated()) {
            \usleep(1_000);
            $fiber->resume();
        }
        $result = $fiber->getReturn();

        Assert::same(self::ids($result), ['a']);
        Assert::same($result['total'], 1);
        Assert::true($result['timed_out']);
        self::assertListed($trap, ['since' => $since, 'count' => 3], $result);
    }

    public function testRecordReplacedInPlaceAtTheTimeoutStaysListed(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        $fiber = self::wait($trap, ['since' => $since, 'count' => 3, 'timeout' => 0.02]);

        self::record($trap, 'm1', 'starting', 'health');
        self::log($trap, 'a');
        $fiber->resume();
        \usleep(30_000);
        self::record($trap, 'm2', 'ok', 'health');
        $fiber->resume();
        $result = $fiber->getReturn();

        Assert::same(self::ids($result), ['m1', 'a'], 'The record moved past the listed change, and is still there.');
        Assert::same($result['logs'][0]['body'], 'starting');
        Assert::same($result['total'], 2);
        Assert::true($result['timed_out']);
    }

    public function testWithoutSinceOnlyTheLinesAddedAfterTheCallCount(): void
    {
        $trap = new Trap();
        self::log($trap, 'a');

        $result = $trap->get(WaitForLogs::class)->call(['timeout' => 0]);

        Assert::same($result['logs'], []);
        Assert::true($result['timed_out']);
        Assert::same($result['cursor'], self::cursor($trap));
    }

    public function testOutsideFiberChecksOnce(): void
    {
        $trap = new Trap();
        $since = self::cursor($trap);
        self::log($trap, 'a');

        $result = $trap->get(WaitForLogs::class)->call(['since' => $since, 'count' => 2]);

        Assert::same(self::ids($result), ['a']);
        Assert::true($result['timed_out']);
    }

    public function testStopsWhenTheClientDisconnects(): void
    {
        $trap = new Trap();
        $tool = $trap->get(WaitForLogs::class);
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

    #[DataSet(['e.00000000:0', 'the events'], 'events')]
    #[DataSet(['t.00000000:0', 'the traces'], 'traces')]
    public function testCursorOfAnotherStreamFails(string $since, string $stream): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining("`since` is a cursor of $stream");

        (new Trap())->get(WaitForLogs::class)->call(['since' => $since, 'timeout' => 0]);
    }

    #[DataSet([['count' => 0], '`count` must be an integer from 1 to 200.'], 'no count')]
    #[DataSet([['count' => 201], '`count` must be an integer from 1 to 200.'], 'count above maximum')]
    #[DataSet([['timeout' => 51], '`timeout` must be a number from 0 to 50.'], 'timeout above maximum')]
    #[DataSet([['timeout' => -1], '`timeout` must be a number of at least 0.'], 'negative timeout')]
    #[DataSet([['channel' => ''], '`channel` is an empty string, which takes nothing: leave the argument out to take any.'], 'a filter argument')]
    public function testInvalidArgumentsFail(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        (new Trap())->get(WaitForLogs::class)->call($arguments + ['timeout' => 0]);
    }

    public function testIsAReadOnlyWaitWithTheFilterOfTheList(): void
    {
        $tool = (new Trap())->get(Tools::class)->get('logs_wait');

        Assert::instanceOf($tool, WaitForLogs::class);
        Assert::instanceOf($tool, WaitingTool::class);
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
        Assert::string($tool->description())->contains('`logs_list`')->contains('`limit: 0`');
        Assert::same(\array_keys($tool->inputSchema()['properties']), ['since', ...LogLineFilter::ARGUMENTS, 'count', 'timeout']);
        Assert::same($tool->outputSchema()['required'], ['logs', 'total', 'cursor', 'has_more', 'timed_out']);
    }

    public function testFailsInABatch(): void
    {
        $server = new McpServer((new Trap())->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'logs_wait'], batch: true);

        Assert::true($result['isError']);
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     */
    private static function assertListed(Trap $trap, array $arguments, array $result): void
    {
        $count = $arguments['count'] ?? 1;
        unset($arguments['count']);
        $listed = $trap->get(ListLogs::class)->call($arguments + ['limit' => $count]);

        Assert::same(self::ids($result), self::ids($listed));
        Assert::same($result['cursor'], $listed['cursor']);
        Assert::same($result['total'], $listed['total']);
    }

    private static function wait(Trap $trap, array $arguments): \Fiber
    {
        $tool = $trap->get(WaitForLogs::class);
        $fiber = new \Fiber(static fn(): array => $tool->call($arguments));
        $fiber->start();

        return $fiber;
    }

    private static function cursor(Trap $trap): string
    {
        return $trap->get(ListLogs::class)->call(['limit' => 0])['cursor'];
    }

    /**
     * @param non-empty-string $id
     */
    private static function log(Trap $trap, string $id, string $level = 'info', ?string $trace = null): void
    {
        $batch = new Batch('default');
        $batch->logs[] = new Log($id, 'default', $level, "Line $id", 1_700_000_000.0, Source::Otel, $trace);
        $trap->get(TelemetryStore::class)->add($batch);
    }

    /**
     * @param non-empty-string $uuid
     */
    private static function record(Trap $trap, string $uuid, string $message = 'Record', ?string $replaceKey = null): void
    {
        $trap->store->add(new Event($uuid, 'monolog', [
            'message' => $message,
            'level_name' => 'INFO',
            'channel' => 'app',
            'context' => [],
            'extra' => [],
        ], 1_700_000_000.0, facets: [Facets::LEVEL => ['info']], replaceKey: $replaceKey));
    }

    /**
     * @return list<string>
     */
    private static function ids(array $result): array
    {
        return \array_column($result['logs'], 'id');
    }
}
