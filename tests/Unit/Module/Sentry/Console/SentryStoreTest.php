<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Console;

use Buggregator\Trap\Module\Sentry\Console\Header;
use Buggregator\Trap\Module\Sentry\Console\SentryStore;
use Buggregator\Trap\Module\Sentry\Console\TraceLine;
use Buggregator\Trap\Module\Sentry\Frame\SentryStore as SentryStoreFrame;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(SentryStore::class)]
#[Covers(Header::class)]
#[Covers(TraceLine::class)]
#[Test]
final class SentryStoreTest
{
    public function testRendersTransactionAsTraceLine(): void
    {
        $output = self::render([
            'type' => 'transaction',
            'transaction' => 'GET /',
            'contexts' => ['trace' => ['trace_id' => 'aaaabbbbccccdddd']],
            'spans' => [],
        ]);

        Assert::string($output)->contains("Trace aaaabbbbccccdddd: GET /, 1 span\n");
    }

    public function testRendersTransactionWithoutTraceIdAsItsLine(): void
    {
        $output = self::render(['type' => 'transaction', 'transaction' => 'GET /', 'spans' => []]);

        Assert::string($output)->contains("Transaction without a trace ID: GET /, 1 span\n")->notContains('Trace ');
    }

    public function testRendersErrorExceptions(): void
    {
        $output = self::render(['exception' => ['values' => [['type' => 'RuntimeException', 'value' => 'Boom']]]]);

        Assert::string($output)->contains('RuntimeException')->contains('Boom')->notContains('trace ID');
    }

    /**
     * sentry-go and the short form of the protocol send the exceptions as a bare list.
     */
    public function testRendersBareListOfExceptions(): void
    {
        $output = self::render(['exception' => [['type' => 'RuntimeException', 'value' => 'Boom']]]);

        Assert::string($output)->contains('RuntimeException')->contains('Boom');
    }

    #[DataSet([['logentry' => ['message' => 'Disk %s', 'formatted' => 'Disk full']], 'Disk full'], 'log entry')]
    #[DataSet([['logentry' => ['message' => 'Disk %s', 'params' => ['full']]], 'Disk %s'], 'log entry template')]
    #[DataSet([['message' => ['message' => 'Hello %s', 'params' => ['x'], 'formatted' => 'Hello x']], 'Hello x'], 'message object')]
    #[DataSet([['message' => 'Hello <b>x</b>'], 'Hello <b>x</b>'], 'message string')]
    public function testRendersMessage(array $message, string $expected): void
    {
        Assert::string(self::render($message))->contains('Message')->contains("\n$expected\n");
    }

    public function testRendersMessageAndExceptions(): void
    {
        $output = self::render([
            'message' => 'Order failed',
            'exception' => ['values' => [['type' => 'RuntimeException', 'value' => 'Boom']]],
        ]);

        Assert::string($output)->contains("\nOrder failed\n")->contains('RuntimeException');
    }

    private static function render(array $message): string
    {
        $output = new BufferedOutput();
        (new SentryStore())->render($output, new SentryStoreFrame($message));

        return \str_replace("\r\n", "\n", $output->fetch());
    }
}
