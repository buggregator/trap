<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Log;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event\Event;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Client\Mcp\Log\LogLine;
use Buggregator\Trap\Client\Mcp\Log\LogQuery;
use Buggregator\Trap\Client\Mcp\Mark;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(LogQuery::class)]
#[Covers(LogLine::class)]
final class LogQueryTest
{
    private FakeTransport $transport;

    /**
     * @return iterable<string, array{\Closure(LogQuery): mixed}>
     */
    public static function provideRefusedFilters(): iterable
    {
        yield 'empty since' => [static fn(LogQuery $q): LogQuery => $q->since('')];
        yield 'no source' => [static fn(LogQuery $q): LogQuery => $q->source()];
        yield 'unknown source' => [static fn(LogQuery $q): LogQuery => $q->source('monolog', 'syslog')];
        yield 'comma list of sources' => [static fn(LogQuery $q): LogQuery => $q->source('monolog,sentry')];
        yield 'unknown level' => [static fn(LogQuery $q): LogQuery => $q->level('warning')];
        yield 'empty level' => [static fn(LogQuery $q): LogQuery => $q->level('')];
        yield 'empty channel' => [static fn(LogQuery $q): LogQuery => $q->channel('')];
        yield 'channel of spaces' => [static fn(LogQuery $q): LogQuery => $q->channel('  ')];
        yield 'service of spaces' => [static fn(LogQuery $q): LogQuery => $q->service(' ')];
        yield 'empty trace ID' => [static fn(LogQuery $q): LogQuery => $q->traceId('')];
        yield 'empty span ID' => [static fn(LogQuery $q): LogQuery => $q->spanId('')];
        yield 'no project' => [static fn(LogQuery $q): LogQuery => $q->project()];
        yield 'empty pattern' => [static fn(LogQuery $q): LogQuery => $q->match('')];
        yield 'limit 201' => [static fn(LogQuery $q): LogQuery => $q->limit(201)];
    }

    /**
     * @return iterable<string, array{\Closure(LogQuery): mixed}>
     */
    public static function provideRefusedTerminals(): iterable
    {
        yield 'all newest' => [static fn(LogQuery $q): array => $q->newest()->all()];
        yield 'first newest' => [static fn(LogQuery $q): ?LogLine => $q->newest()->first()];
        yield 'first limit' => [static fn(LogQuery $q): ?LogLine => $q->limit(3)->first()];
        yield 'wait newest' => [static fn(LogQuery $q): Mcp\Log\LogWaitResult => $q->newest()->wait()];
        yield 'wait limit' => [static fn(LogQuery $q): Mcp\Log\LogWaitResult => $q->limit(3)->wait()];
        yield 'waitFor newest' => [static fn(LogQuery $q): array => $q->newest()->waitFor()];
        yield 'waitFor limit' => [static fn(LogQuery $q): array => $q->limit(3)->waitFor()];
    }

    /**
     * @return iterable<string, array{\Closure(LogQuery): mixed}>
     */
    public static function provideRepeatedConditions(): iterable
    {
        yield 'source' => [static fn(LogQuery $q): LogQuery => $q->source('otel')->source('sentry')];
        yield 'level' => [static fn(LogQuery $q): LogQuery => $q->level('error')->level('info')];
        yield 'channel' => [static fn(LogQuery $q): LogQuery => $q->channel('a')->channel('b')];
        yield 'trace ID' => [static fn(LogQuery $q): LogQuery => $q->traceId('a')->traceId('b')];
        yield 'search after match' => [static fn(LogQuery $q): LogQuery => $q->match('a')->search('b')];
        yield 'to' => [static fn(LogQuery $q): LogQuery => $q->to('5m')->to(1.0)];
    }

    public function pageSendsTheWholeQueryAndReadsTheTotal(): void
    {
        $mcp = $this->client(self::logs([self::line('l1')], 'l.1:2', hasMore: true, total: 7));

        $page = $mcp->logs()
            ->since(new Mark('e.1:0', 't.1:0', 'l.1:1'))
            ->source('Monolog', 'otel')
            ->level('ERROR', 'fatal')
            ->channel('app')
            ->service('shop')
            ->traceId('5B8E')
            ->spanId('s1')
            ->project('shop')
            ->match('declin(ed|e)')
            ->from(1765102242.0)
            ->newest()
            ->limit(200)
            ->page();

        Assert::same($this->transport->toolCalls()[0], [
            'tool' => 'logs_list',
            'source' => ['monolog', 'otel'],
            'level' => ['error', 'fatal'],
            'channel' => 'app',
            'service' => 'shop',
            'trace_id' => '5B8E',
            'span_id' => 's1',
            'project' => 'shop',
            'search' => 'declin(ed|e)',
            'regex' => true,
            'from' => 1765102242.0,
            'since' => 'l.1:1',
            'order' => 'newest',
            'limit' => 200,
        ]);
        Assert::same([$page->cursor, $page->hasMore, $page->total], ['l.1:2', true, 7]);
        $line = $page->items[0];
        Assert::same(
            [$line->source, $line->id, $line->level, $line->levelName, $line->body, $line->channel, $line->serviceName],
            ['monolog', 'l1', 'error', 'ERROR', 'Payment declined', 'app', null],
        );
        Assert::same(
            [$line->traceId, $line->spanId, $line->timestamp, $line->project, $line->attributes],
            ['5b8e', null, 1765102242.0, 'default', ['context' => ['order' => 42], 'extra' => []]],
        );
        Assert::false(\array_key_exists('client', $line->__debugInfo()));
    }

    #[DataProvider('provideRepeatedConditions')]
    public function conditionGivenAgainIsRefused(\Closure $build): never
    {
        $query = Mcp::create(transport: new FakeTransport())->logs();

        Expect::exception(\LogicException::class)->withMessageContaining('already');

        $build($query);
    }

    #[DataProvider('provideRefusedFilters')]
    public function builderRefusesWhatTheServerWould(\Closure $build): never
    {
        $query = Mcp::create(transport: new FakeTransport())->logs();

        Expect::exception(\InvalidArgumentException::class);

        $build($query);
    }

    #[DataProvider('provideRefusedTerminals')]
    public function terminalRefusesStateItCantSend(\Closure $run): never
    {
        $query = Mcp::create(transport: new FakeTransport())->logs();

        Expect::exception(\LogicException::class)->withMessageContaining('logs()->');

        $run($query);
    }

    public function pageWithoutTotalIsAProtocolError(): never
    {
        $mcp = $this->client(FakeTransport::tool(['logs' => [], 'cursor' => 'l.1:0', 'has_more' => false]));

        Expect::exception(ProtocolError::class)->withMessageContaining('`total`');

        $mcp->logs()->page();
    }

    public function allAndFirstGoOnThroughPagesInTheOrderTheLinesCame(): void
    {
        $mcp = $this->client(
            self::logs([self::line('a')], 'l.1:1', hasMore: true),
            self::logs([self::line('b')], 'l.1:2'),
            self::logs([], 'l.1:3', hasMore: true),
            self::logs([self::line('c')], 'l.1:4'),
        );

        $all = $mcp->logs()->level('error')->all();
        $first = $mcp->logs()->first();

        Assert::same(\array_map(static fn(LogLine $l): string => $l->id, $all), ['a', 'b']);
        Assert::same($first?->id, 'c');
        Assert::same(\array_column($this->transport->toolCalls(), 'since'), ['l.1:1', 'l.1:3']);
        Assert::same(\array_column($this->transport->toolCalls(), 'limit'), [1, 1]);
    }

    public function waitTakesUpTo200LinesAndReadsTheTotal(): void
    {
        $mcp = $this->client(self::waited([self::line('a')], 'l.1:2', timedOut: true, total: 3));

        $result = $mcp->logs()->since('l.1:0')->level('error')->wait(count: 200, timeout: 0);

        Assert::same([$result->items[0]->id, $result->cursor, $result->hasMore, $result->timedOut, $result->total], ['a', 'l.1:2', false, true, 3]);
        Assert::same($this->transport->toolCalls()[0], [
            'tool' => 'logs_wait',
            'level' => 'error',
            'since' => 'l.1:0',
            'count' => 200,
            'timeout' => 0.0,
        ]);
    }

    public function waitRefusesMoreThan200Lines(): never
    {
        $query = Mcp::create(transport: new FakeTransport())->logs()->since('l.1:0');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`count` takes 1 to 200');

        $query->wait(count: 201);
    }

    public function waitForAsksForUpTo200LinesACall(): void
    {
        $lines = static fn(int $from, int $to): array => \array_map(static fn(int $i): array => self::line("l{$i}"), \range($from, $to));
        $mcp = $this->client(self::logs([], 'l.1:0'), self::waited($lines(1, 200), 'l.1:200'), self::waited($lines(201, 250), 'l.1:250'));

        $found = $mcp->logs()->waitFor(count: 250, timeout: 10);

        Assert::count($found, 250);
        [$mark, $first, $second] = $this->transport->toolCalls();
        Assert::same($mark, ['tool' => 'logs_list', 'limit' => 0]);
        Assert::same([$first['since'], $first['count']], ['l.1:0', 200]);
        Assert::same([$second['since'], $second['count']], ['l.1:200', 50]);
    }

    public function waitForTimesOutWithTheLinesThatCame(): void
    {
        $mcp = $this->client(self::waited([self::line('a', 'warn')], 'l.1:2', timedOut: true));

        try {
            $mcp->logs()->since('l.1:0')->traceId('t1')->waitFor(
                timeout: 0,
                until: static fn(LogLine $l): bool => $l->level === 'error',
            );
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::same($waitTimeout->matched, []);
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0 s for 1 log lines matching {"trace_id":"t1"} since the cursor l.1:0: 0 matched, 1 turned down by `until`.')
                ->endsWith("Turned down by `until`:\n  - warn a: Payment declined");
        }
    }

    public function waitForTimeoutCutsALongLine(): void
    {
        $mcp = $this->client(self::waited([['body' => \str_repeat('é', 300)] + self::line('a')], 'l.1:2', timedOut: true));

        try {
            $mcp->logs()->since('l.1:0')->waitFor(timeout: 0, until: static fn(): bool => false);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::string($waitTimeout->getMessage())
                ->endsWith("\n  - error a: " . \str_repeat('é', 200 - \strlen('error a: ')) . '…');
        }
    }

    public function eventOfAMonologLineIsReadByItsId(): void
    {
        $mcp = $this->client(
            self::logs([self::line('u1'), self::line('s1', source: 'sentry')], 'l.1:2'),
            FakeTransport::tool([
                'uuid' => 'u1',
                'type' => 'monolog',
                'project' => 'default',
                'timestamp' => 1765102242.5,
                'is_pinned' => false,
                'summary' => 'Payment declined',
                'payload' => [],
            ]),
            FakeTransport::toolError('No event u1.', 'not_found'),
        );
        [$monolog, $sentry] = $mcp->logs()->page()->items;

        $event = $monolog->event();
        $gone = $monolog->event();

        Assert::instanceOf($event, Event::class);
        Assert::same($event->summary, 'Payment declined');
        Assert::null($gone);
        Assert::null($sentry->event());
        Assert::same($this->transport->toolCalls()[1], ['tool' => 'event_get', 'uuid' => 'u1', 'format' => 'payload']);
        Assert::count($this->transport->toolCalls(), 3);
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(string $id, string $level = 'error', string $source = 'monolog'): array
    {
        return [
            'source' => $source,
            'id' => $id,
            'level' => $level,
            'level_name' => \strtoupper($level),
            'body' => 'Payment declined',
            'channel' => $source === 'monolog' ? 'app' : null,
            'service_name' => null,
            'trace_id' => '5b8e',
            'span_id' => null,
            'timestamp' => 1765102242,
            'project' => 'default',
            'attributes' => ['context' => ['order' => 42], 'extra' => []],
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return \Closure(Request): Response
     */
    private static function logs(array $lines, string $cursor, bool $hasMore = false, int $total = 0): \Closure
    {
        return FakeTransport::tool(['logs' => $lines, 'total' => $total, 'cursor' => $cursor, 'has_more' => $hasMore]);
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return \Closure(Request): Response
     */
    private static function waited(array $lines, string $cursor, bool $timedOut = false, int $total = 0): \Closure
    {
        return FakeTransport::tool(['logs' => $lines, 'total' => $total, 'cursor' => $cursor, 'has_more' => false, 'timed_out' => $timedOut]);
    }

    /**
     * @param \Closure(Request): Response|Response|\Throwable ...$answers After the handshake.
     */
    private function client(\Closure|Response|\Throwable ...$answers): Mcp
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        $this->transport->push(...$answers);

        return Mcp::create(transport: $this->transport);
    }
}
