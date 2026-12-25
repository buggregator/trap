<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Monolog\Traffic;

use Buggregator\Trap\Module\Monolog\Frame;
use Buggregator\Trap\Module\Monolog\Traffic\Dispatcher;
use Buggregator\Trap\Test\Mock\StreamClientMock;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(Dispatcher::class)]
final class DispatcherTest
{
    public static function detectProvider(): iterable
    {
        yield 'empty' => ['', null];
        yield 'opening brace' => ['{', null];
        yield 'prefix of the key' => ['{"mess', null];
        yield 'key without colon' => ['{"message"', null];
        yield 'whole key' => ['{"message":', true];
        yield 'record' => ['{"message":"hello","context":{}}' . "\n", true];
        yield 'other json' => ['{"level":200}', false];
        yield 'other short data' => ['GE', false];
    }

    public function testRecordsOfOneConnectionTakeTheTimeTheyCameAt(): void
    {
        $opened = new \DateTimeImmutable('-1 hour');
        $stream = StreamClientMock::createFromGenerator((static function (): \Generator {
            yield '{"message":"first"}' . "\n";
            \usleep(10_000);
            yield '{"message":"second"}' . "\n";
        })(), createdAt: $opened);

        // Not FiberTrait: the class is a test as a whole, so the public methods of the trait would be tests too
        $fiber = new \Fiber(static fn(): array => \iterator_to_array((new Dispatcher())->dispatch($stream), false));
        $fiber->start();
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }
        /** @var list<Frame> $frames */
        $frames = $fiber->getReturn();

        Assert::same(\array_map(static fn(Frame $frame): mixed => $frame->message['message'], $frames), ['first', 'second']);
        Assert::true($frames[0]->time > $opened->modify('+59 minutes'), 'A record takes the time it came at');
        Assert::true($frames[1]->time > $frames[0]->time, 'Each record takes its own time');
    }

    #[DataProvider('detectProvider')]
    public function testDetect(string $data, ?bool $expected): void
    {
        $dispatcher = new Dispatcher();

        Assert::same($dispatcher->detect($data, 0.0), $expected);
    }
}
