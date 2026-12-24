<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mailer\Mcp;

use Buggregator\Trap\Module\Mailer\Mcp\ExtractFromMail;
use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(ExtractFromMail::class)]
#[Test]
final class ExtractFromMailTest
{
    public function testExtractsLinksAndCodesOfAMail(): void
    {
        $result = self::tool()->call(['uuid' => 'm1']);

        Assert::same($result, [
            'uuid' => 'm1',
            'subject' => 'Confirm your address',
            'links' => [['url' => 'https://shop.test/c?t=1&u=2', 'text' => 'Confirm', 'source' => 'html']],
            'codes' => ['482913'],
        ]);
    }

    public function testTakesACodePattern(): void
    {
        Assert::same(self::tool()->call(['uuid' => 'm1', 'code_pattern' => '[A-Z]{3}-\d+'])['codes'], ['ABC-7']);
        Assert::same(self::tool()->call(['uuid' => 'm1', 'code_pattern' => ''])['codes'], ['482913'], 'Empty is the default.');
    }

    #[DataSet(['nope'], 'unknown')]
    #[DataSet(['d1'], 'not a mail')]
    public function testAnotherEventIsNotFound(string $uuid): void
    {
        try {
            self::tool()->call(['uuid' => $uuid]);
        } catch (ToolError $e) {
            Assert::same($e->kind, ErrorKind::NotFound);
            Assert::string($e->getMessage())->contains("`$uuid`");
            return;
        }

        Assert::fail('No error.');
    }

    #[DataSet([['uuid' => ''], '`uuid` must be a non-empty string.'], 'empty uuid')]
    #[DataSet([['uuid' => 'm1', 'code_pattern' => 7], '`code_pattern` must be a string.'], 'not a string')]
    #[DataSet([['uuid' => 'm1', 'code_pattern' => '('], '`code_pattern` is not a valid regular expression'], 'bad pattern')]
    public function testRejectsBadArguments(array $arguments, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        self::tool()->call($arguments);
    }

    private static function tool(): ExtractFromMail
    {
        $store = new EventStore();
        $store->add(new Event('m1', 'smtp', [
            'subject' => 'Confirm your address',
            'text' => 'Your code: 482913, ref ABC-7',
            'html' => '<a href="https://shop.test/c?t=1&amp;u=2">Confirm</a>',
        ], 1.0));
        $store->add(new Event('d1', 'var-dump', ['value' => '123456'], 2.0));

        return new ExtractFromMail($store);
    }
}
