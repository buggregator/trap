<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Traffic\Dispatcher;

use Buggregator\Trap\Server\Config\Lifeline as LifelineConfig;
use Buggregator\Trap\Server\Lifelines;
use Buggregator\Trap\Server\Traffic\Dispatcher\Lifeline;
use Buggregator\Trap\Test\Mock\StreamClientMock;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(Lifeline::class)]
final class LifelineTest
{
    #[DataSet(["TRAP-LIFELINE/1 f00d\n", 0.0, true], 'the line')]
    #[DataSet(['TRAP-LIFELINE/1 ', 0.0, true], 'the marker alone')]
    #[DataSet(['TRAP-LIFELINE/1 ', 5.0, true], 'the marker of a client gone silent')]
    #[DataSet(['', 0.0, null], 'nothing yet')]
    #[DataSet(['TRAP-LIFE', 0.0, null], 'a part of the marker')]
    #[DataSet(['TRAP-LIFE', 60.0, null], 'a part of the marker of a client stalled')]
    #[DataSet(["GET / HTTP/1.1\r\n", 0.0, false], 'HTTP')]
    #[DataSet(['{"message":"m"}' . "\n", 0.0, false], 'Monolog')]
    #[DataSet(["YToxOntzOjE6Im0iO30=\n", 0.0, false], 'VarDumper')]
    #[DataSet(["TRAP-LIFELINE/2 f00d\n", 0.0, false], 'another version')]
    public function detectsTheMarker(string $data, float $silence, ?bool $expected): void
    {
        Assert::same(self::dispatcher('f00d')->detect($data, $silence), $expected);
    }

    public function takesNothingWithoutAToken(): void
    {
        Assert::false(self::dispatcher('')->detect("TRAP-LIFELINE/1 f00d\n", 0.0));
    }

    /**
     * The client sends nothing after the line and keeps the connection open: Trap answers once and waits for the
     * close, and the connection makes no event.
     */
    public function holdsTheLifelineUntilTheConnectionCloses(): void
    {
        $lifelines = self::lifelines('f00d');
        $state = new \ArrayObject(['open' => true, 'received' => '']);
        $stream = StreamClientMock::createFromGenerator((static function () use ($state): \Generator {
            $state['received'] .= yield "TRAP-LIFELINE/1 f00d\n";
            while ($state['open']) {
                $state['received'] .= yield '';
            }
        })());
        $fiber = new \Fiber(static fn(): array => [...(new Lifeline($lifelines))->dispatch($stream)]);

        $fiber->start();
        for ($i = 0; $i < 10; ++$i) {
            $fiber->resume();
        }
        Assert::same($state['received'], Lifeline::ANSWER);
        Assert::false($fiber->isTerminated());
        Assert::null($lifelines->stopReason());

        $state['open'] = false;
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }
        Assert::same($fiber->getReturn(), []);
        Assert::same($lifelines->stopReason(), 'The process that started Trap is gone: stopping.');
    }

    #[DataSet(["TRAP-LIFELINE/1 beef\n"], 'another token')]
    #[DataSet(["TRAP-LIFELINE/1 f00d \n"], 'the token with a space')]
    #[DataSet(["TRAP-LIFELINE/1 f00d\r\n"], 'the token with a carriage return')]
    #[DataSet(['TRAP-LIFELINE/1 f00d'], 'no line feed before the close')]
    public function closesAConnectionOfAnotherLineUnanswered(string $line): void
    {
        $lifelines = self::lifelines('f00d');
        $state = new \ArrayObject(['received' => '']);
        $stream = StreamClientMock::createFromGenerator((static function () use ($state, $line): \Generator {
            $state['received'] .= yield $line;
        })());

        $frames = self::run(new Lifeline($lifelines), $stream);

        Assert::same($frames, []);
        Assert::same($state['received'], '');
        Assert::true($stream->isDisconnected());
        Assert::null($lifelines->stopReason());
    }

    public function closesALineTooLong(): void
    {
        $lifelines = self::lifelines('f00d');
        $stream = StreamClientMock::createFromGenerator((static function (): \Generator {
            yield 'TRAP-LIFELINE/1 ';
            while (true) {
                yield \str_repeat('f', 512);
            }
        })());

        $frames = self::run(new Lifeline($lifelines), $stream);

        Assert::same($frames, []);
        Assert::true($stream->isDisconnected());
        Assert::null($lifelines->stopReason());
    }

    private static function dispatcher(string $token): Lifeline
    {
        return new Lifeline(self::lifelines($token));
    }

    private static function lifelines(string $token): Lifelines
    {
        $config = new LifelineConfig();
        $config->token = $token;

        return new Lifelines($config);
    }

    /**
     * @return list<mixed>
     */
    private static function run(Lifeline $dispatcher, StreamClientMock $stream): array
    {
        $fiber = new \Fiber(static fn(): array => [...$dispatcher->dispatch($stream)]);
        $fiber->start();
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }

        /** @var list<mixed> */
        return $fiber->getReturn();
    }
}
