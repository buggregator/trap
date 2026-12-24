<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\TrapHandle;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(TrapHandle::class)]
final class TrapClientTest extends Base
{
    private const VARIABLES = ['TRAP_MCP_URL', 'VAR_DUMPER_FORMAT', 'VAR_DUMPER_SERVER'];

    /** @var array<string, mixed> */
    private array $server = [];

    #[BeforeTest]
    public function forgetSharedClient(): void
    {
        $this->server = \array_intersect_key($_SERVER, \array_flip(self::VARIABLES));
        foreach (self::VARIABLES as $name) {
            unset($_SERVER[$name]);
        }
        self::setSharedClient(null);
    }

    #[AfterTest]
    public function restoreEnvironment(): void
    {
        self::setSharedClient(null);
        foreach (self::VARIABLES as $name) {
            unset($_SERVER[$name]);
        }
        $_SERVER = $this->server + $_SERVER;
    }

    public function withoutArgumentsReturnsOneClient(): void
    {
        $mcp = trap()::client();

        Assert::same(trap()::client(), $mcp);
        Assert::same(TrapHandle::client(), $mcp);
    }

    public function sharedClientTakesTheUrlOfTheEnvironmentAtTheFirstCall(): void
    {
        $_SERVER['TRAP_MCP_URL'] = 'http://first.test/mcp';
        $mcp = trap()::client();
        $_SERVER['TRAP_MCP_URL'] = 'http://second.test/mcp';

        Assert::same(self::url($mcp), 'http://first.test/mcp');
        Assert::same(trap()::client(), $mcp);
    }

    public function sharedClientIsNotKeptWhenTheEnvironmentIsRefused(): void
    {
        $_SERVER['TRAP_MCP_URL'] = 'ftp://elsewhere.test/mcp';

        try {
            trap()::client();
            Assert::fail('The URL of the environment is not read.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('`ftp://elsewhere.test/mcp`');
        }

        $_SERVER['TRAP_MCP_URL'] = 'http://fixed.test/mcp';
        Assert::same(self::url(trap()::client()), 'http://fixed.test/mcp');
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

    public function argumentsReachTheClient(): void
    {
        Assert::same(self::url(trap()::client('http://given.test/mcp')), 'http://given.test/mcp');
    }

    public function clientBuiltWithArgumentsReadsTheEnvironmentAgain(): void
    {
        trap()::client();
        $_SERVER['TRAP_MCP_URL'] = 'http://later.test/mcp';

        Assert::same(self::url(trap()::client(timeout: 1.0)), 'http://later.test/mcp');
    }

    public function refusedArgumentThrows(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`ftp://elsewhere.test/mcp`');

        trap()::client('ftp://elsewhere.test/mcp');
    }

    /**
     * A handle without values would set the VarDumper variables on its way to an empty dump.
     */
    public function trapWithoutValuesSendsNothing(): void
    {
        trap()::client();

        Assert::false(isset($_SERVER['VAR_DUMPER_FORMAT']));
        Assert::false(isset($_SERVER['VAR_DUMPER_SERVER']));
        Assert::null(self::$lastData);
    }

    private static function setSharedClient(?Mcp $client): void
    {
        (new \ReflectionProperty(TrapHandle::class, 'client'))->setValue(null, $client);
    }

    private static function url(Mcp $mcp): string
    {
        $caller = (new \ReflectionProperty(Mcp::class, 'caller'))->getValue($mcp);
        \assert($caller instanceof Caller);

        return $caller->connection->url;
    }
}
