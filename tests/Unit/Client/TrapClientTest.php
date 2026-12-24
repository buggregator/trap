<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\TrapHandle;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

#[Test]
#[Covers(TrapHandle::class)]
final class TrapClientTest extends Base
{
    #[AfterTest]
    public function clearEnvironment(): void
    {
        \putenv('TRAP_MCP_URL');
        unset($_SERVER['TRAP_MCP_URL'], $_ENV['TRAP_MCP_URL']);
    }

    public function withoutArgumentsReturnsOneClient(): void
    {
        $mcp = trap()::client();

        Assert::instanceOf($mcp, Mcp::class);
        Assert::same(trap()::client(), $mcp);
        Assert::same(TrapHandle::client(), $mcp);
    }

    public function withAnyArgumentReturnsANewClient(): void
    {
        $shared = trap()::client();

        $first = trap()::client(timeout: 5.0);
        $second = trap()::client(timeout: 5.0);

        Assert::notSame($second, $first);
        Assert::notSame($first, $shared);
        Assert::notSame(trap()::client(null), $shared);
        Assert::notSame(trap()::client(token: 'secret'), $shared);
    }

    public function sharedClientDoesNotRereadTheEnvironment(): void
    {
        $shared = trap()::client();
        $_SERVER['TRAP_MCP_URL'] = 'ftp://elsewhere.test/mcp';

        Assert::same(trap()::client(), $shared);
    }

    public function argumentsReachTheClient(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`ftp://elsewhere.test/mcp`');

        trap()::client('ftp://elsewhere.test/mcp');
    }

    public function environmentReachesAClientBuiltWithArguments(): never
    {
        $_SERVER['TRAP_MCP_URL'] = 'ftp://elsewhere.test/mcp';

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`ftp://elsewhere.test/mcp`');

        trap()::client(timeout: 1.0);
    }

    public function dumpsNothing(): void
    {
        trap()::client();

        Assert::null(self::$lastData);
    }
}
