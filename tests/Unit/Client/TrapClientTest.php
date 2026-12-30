<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Internal\Caller;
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
    private const VARIABLES = ['TRAP_URL', 'TRAP_MCP_URL', 'VAR_DUMPER_FORMAT', 'VAR_DUMPER_SERVER'];

    /** @var array<string, mixed> */
    private array $server = [];

    /** @var array<string, mixed> */
    private array $env = [];

    private string|false $processUrl = false;

    #[BeforeTest]
    public function forgetSharedClient(): void
    {
        $this->server = \array_intersect_key($_SERVER, \array_flip(self::VARIABLES));
        $this->env = \array_intersect_key($_ENV, \array_flip(self::VARIABLES));
        $this->processUrl = \getenv('TRAP_URL');
        foreach (self::VARIABLES as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        \putenv('TRAP_URL');
        self::setSharedClient(null);
    }

    #[AfterTest]
    public function restoreEnvironment(): void
    {
        self::setSharedClient(null);
        foreach (self::VARIABLES as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = $this->server + $_SERVER;
        $_ENV = $this->env + $_ENV;
        \putenv($this->processUrl === false ? 'TRAP_URL' : "TRAP_URL={$this->processUrl}");
    }

    public function withoutArgumentsReturnsOneClient(): void
    {
        $api = trap()::client();

        Assert::same(trap()::client(), $api);
        Assert::same(TrapHandle::client(), $api);
    }

    public function sharedClientConnectsToTheDefaultUrlWithoutTheEnvironment(): void
    {
        Assert::same(Api::DEFAULT_URL, 'http://127.0.0.1:8000');
        Assert::same(self::url(trap()::client()), Api::DEFAULT_URL);
    }

    /**
     * The client reads the HTTP API, not the MCP server: the variable of the MCP client no longer counts.
     */
    public function sharedClientIgnoresTheUrlOfTheMcpServer(): void
    {
        $_SERVER['TRAP_MCP_URL'] = 'http://mcp.test/mcp';

        Assert::same(self::url(trap()::client()), Api::DEFAULT_URL);
    }

    public function sharedClientTakesTheUrlOfTheEnvironmentAtTheFirstCall(): void
    {
        $_SERVER['TRAP_URL'] = 'http://first.test:8000';
        $api = trap()::client();
        $_SERVER['TRAP_URL'] = 'http://second.test:8000';

        Assert::same(self::url($api), 'http://first.test:8000');
        Assert::same(trap()::client(), $api);
    }

    public function sharedClientTakesTheUrlOfTheProcessEnvironment(): void
    {
        \putenv('TRAP_URL=http://process.test:8000');

        Assert::same(self::url(trap()::client()), 'http://process.test:8000');
    }

    public function sharedClientIsNotKeptWhenTheEnvironmentIsRefused(): void
    {
        $_SERVER['TRAP_URL'] = 'ftp://elsewhere.test';

        try {
            trap()::client();
            Assert::fail('The URL of the environment is not read.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('`ftp://elsewhere.test`');
        }

        $_SERVER['TRAP_URL'] = 'http://fixed.test:8000';
        Assert::same(self::url(trap()::client()), 'http://fixed.test:8000');
    }

    public function withAnyArgumentReturnsANewClient(): void
    {
        $shared = trap()::client();

        $first = trap()::client(timeout: 5.0);
        $second = trap()::client(timeout: 5.0);

        Assert::notSame($second, $first);
        Assert::notSame($first, $shared);
        Assert::notSame(trap()::client(null), $shared);
    }

    /**
     * The HTTP API asks for no token: the client takes none.
     */
    public function takesNoToken(): void
    {
        $names = \array_map(
            static fn(\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(TrapHandle::class, 'client'))->getParameters(),
        );

        Assert::same($names, ['url', 'timeout']);
        Assert::same((string) (new \ReflectionMethod(TrapHandle::class, 'client'))->getReturnType(), Api::class);
    }

    public function argumentsReachTheClient(): void
    {
        $api = trap()::client('http://given.test:8000/', 2.5);

        Assert::same(self::url($api), 'http://given.test:8000');
        Assert::same(self::caller($api)->timeout, 2.5);
    }

    public function clientBuiltWithArgumentsReadsTheEnvironmentAgain(): void
    {
        trap()::client();
        $_SERVER['TRAP_URL'] = 'http://later.test:8000';

        Assert::same(self::url(trap()::client(timeout: 1.0)), 'http://later.test:8000');
    }

    public function refusedArgumentThrows(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('`ftp://elsewhere.test`');

        trap()::client('ftp://elsewhere.test');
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

    private static function setSharedClient(?Api $client): void
    {
        (new \ReflectionProperty(TrapHandle::class, 'client'))->setValue(null, $client);
    }

    private static function caller(Api $api): Caller
    {
        $caller = (new \ReflectionProperty(Api::class, 'caller'))->getValue($api);
        \assert($caller instanceof Caller);

        return $caller;
    }

    private static function url(Api $api): string
    {
        return self::caller($api)->connection->url;
    }
}
