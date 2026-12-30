<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Process;
use Buggregator\Trap\Server\Info;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

/**
 * The arguments {@see Process::start()} refuses before it starts anything, and how it picks what it runs and where
 * its client connects.
 */
#[Test]
#[Covers(Process::class)]
final class ProcessTest
{
    #[DataSet(['cli', '/usr/bin/php8.4', '/usr/bin/php8.4'], 'cli')]
    #[DataSet(['phpdbg', '/usr/bin/phpdbg', 'php'], 'phpdbg')]
    #[DataSet(['cli', '', 'php'], 'unknown binary')]
    public function runsTrapWithTheCliPhp(string $sapi, string $binary, string $expected): void
    {
        $php = (new \ReflectionMethod(Process::class, 'php'))->invoke(null, $sapi, $binary);

        Assert::same($php, $expected);
    }

    #[DataSet(['127.0.0.1', '127.0.0.1'], 'IPv4')]
    #[DataSet(['0.0.0.0', '127.0.0.1'], 'any IPv4')]
    #[DataSet(['localhost', '127.0.0.1'], 'localhost')]
    #[DataSet(['LocalHost', '127.0.0.1'], 'localhost in another case')]
    #[DataSet(['::', '[::1]'], 'any IPv6')]
    #[DataSet(['[::1]', '[::1]'], 'bracketed IPv6')]
    #[DataSet(['::1', '[::1]'], 'bare IPv6')]
    #[DataSet(['192.168.1.5', '192.168.1.5'], 'LAN address')]
    public function connectsTheClientToALocalAddress(string $host, string $expected): void
    {
        $clientHost = (new \ReflectionMethod(Process::class, 'clientHost'))->invoke(null, $host);

        Assert::same($clientHost, $expected);
    }

    #[DataSet(["Can't listen on port 8000: Socket bind failed: Address already in use. Retrying every second.", 8000, true], 'the port')]
    #[DataSet(["Can't listen on port 80001: Socket bind failed: Address already in use.", 8000, false], 'a longer port')]
    #[DataSet(["Can't listen on port 4318: Socket bind failed: Address already in use.", 8000, false], 'another port')]
    #[DataSet([" App  Server started on 127.0.0.1:8000", 8000, false], 'a bound port')]
    public function tellsAPortTrapCanNotListenOn(string $output, int $port, bool $expected): void
    {
        $server = (new \ReflectionClass(Process::class))->newInstanceWithoutConstructor();

        $cannot = (new \ReflectionMethod(Process::class, 'cannotListen'))->invoke($server, $output, $port);

        Assert::same($cannot, $expected);
    }

    public function turnsXdebugOffUnlessTheVariablesNameIt(): void
    {
        Assert::same(self::environment([], [])['XDEBUG_MODE'], 'off');
        Assert::same(self::environment([], ['XDEBUG_MODE' => 'debug'])['XDEBUG_MODE'], 'debug');
        Assert::false(\array_key_exists('XDEBUG_MODE', self::environment([], ['XDEBUG_MODE' => null])));

        $env = self::environment([], ['xdebug_mode' => 'coverage']);
        Assert::same($env['xdebug_mode'], 'coverage');
        // Windows names variables in any case
        Assert::same($env['XDEBUG_MODE'] ?? null, \PHP_OS_FAMILY === 'Windows' ? null : 'off');
    }

    /**
     * The proxy flag of Buggregator Server would open the Xdebug debugger's port beside the one of Trap.
     */
    public function turnsTheXdebugDebuggerOffUnlessTheVariablesNameIt(): void
    {
        self::withVariables(['XDEBUG_PROXY_ENABLED' => 'true'], static function (): void {
            Assert::same(self::environment([], [])['XDEBUG_PROXY_ENABLED'], 'false');
            Assert::same(
                self::environment([], ['XDEBUG_PROXY_ENABLED' => 'yes'])['XDEBUG_PROXY_ENABLED'],
                'yes',
            );
            Assert::false(\array_key_exists(
                'XDEBUG_PROXY_ENABLED',
                self::environment([], ['XDEBUG_PROXY_ENABLED' => null]),
            ));
        });
    }

    #[DataSet([\SOCKET_EADDRINUSE, 'Linux', true], 'in use')]
    #[DataSet([\SOCKET_EADDRINUSE, 'Windows', true], 'in use on Windows')]
    #[DataSet([\SOCKET_EACCES, 'Windows', true], 'a reserved range on Windows')]
    #[DataSet([\SOCKET_EACCES, 'Linux', false], 'a privileged port on Linux')]
    #[DataSet([\SOCKET_EACCES, 'Darwin', false], 'a privileged port on macOS')]
    #[DataSet([\SOCKET_EADDRNOTAVAIL, 'Linux', false], 'an address of no interface')]
    public function tellsAPortInUseFromAnotherBindError(int $error, string $os, bool $expected): void
    {
        $inUse = (new \ReflectionMethod(Process::class, 'inUse'))->invoke(null, $error, $os);

        Assert::same($inUse, $expected);
    }

    public function removesAnInheritedVariableNamedNull(): void
    {
        self::withVariables(['TRAP_SERVER_TEST_INHERITED' => 'inherited'], static function (): void {
            Assert::false(\array_key_exists(
                'TRAP_SERVER_TEST_INHERITED',
                self::environment([], ['TRAP_SERVER_TEST_INHERITED' => null]),
            ));

            $env = self::environment([], ['trap_server_test_inherited' => null]);
            Assert::same(
                $env['TRAP_SERVER_TEST_INHERITED'] ?? null,
                \PHP_OS_FAMILY === 'Windows' ? null : 'inherited',
            );
        });
    }

    public function replacesAnInheritedVariableOfAnotherCaseOnWindows(): void
    {
        self::withVariables(['TRAP_SERVER_TEST_INHERITED' => 'inherited'], static function (): void {
            $env = self::environment([], ['trap_server_test_inherited' => 'set']);

            Assert::same($env['trap_server_test_inherited'], 'set');
            Assert::same(
                $env['TRAP_SERVER_TEST_INHERITED'] ?? null,
                \PHP_OS_FAMILY === 'Windows' ? null : 'inherited',
            );
        });
    }

    /**
     * Trap prefers them to its options: an inherited `TRAP_UI_PORT` would move the UI of a Trap without one.
     */
    public function dropsTheInheritedVariablesOfItsOwnArguments(): void
    {
        $inherited = [
            'TRAP_TCP_PORTS' => '9912',
            'TRAP_UI_PORT' => '8000',
            'TRAP_UI_HOST' => '0.0.0.0',
            'TRAP_API_PORT' => '8001',
            'TRAP_API_HOST' => '0.0.0.0',
            'TRAP_MCP_PORT' => '8002',
            'TRAP_MCP_HOST' => '0.0.0.0',
            'TRAP_MCP_TOKEN' => 'inherited',
        ];
        self::withVariables($inherited, static function (): void {
            $env = self::environment(['TRAP_TCP_PORTS' => '1025'], []);

            Assert::same($env['TRAP_TCP_PORTS'], '1025');
            Assert::false(\array_key_exists('TRAP_MCP_PORT', $env));
            Assert::false(\array_key_exists('TRAP_MCP_HOST', $env));
            Assert::false(\array_key_exists('TRAP_MCP_TOKEN', $env));
            Assert::false(\array_key_exists('TRAP_UI_PORT', $env));
            Assert::false(\array_key_exists('TRAP_UI_HOST', $env));
            Assert::false(\array_key_exists('TRAP_API_PORT', $env));
            Assert::false(\array_key_exists('TRAP_API_HOST', $env));
        });
    }

    /**
     * An option, not a variable: a wrapper, as `docker run`, passes the options on.
     */
    public function passesTheLifelineTokenAsAnOptionOnlyWithTheLifeline(): void
    {
        $arguments = new \ReflectionMethod(Process::class, 'arguments');
        $own = new \ReflectionMethod(Process::class, 'ownEnvironment');

        Assert::same(
            $arguments->invoke(null, ['trap'], 8000, false, false, [], ['-v'], 'f00d'),
            ['trap', '--port=8000', '--lifeline=f00d', '-s', '-v'],
        );
        Assert::same(
            $arguments->invoke(null, ['trap'], 8000, true, false, ['console'], [], null),
            ['trap', '--port=8000', '--ui=8000', '--sender=console'],
        );
        Assert::false(\array_key_exists('TRAP_LIFELINE', $own->invoke(null, 8000, '127.0.0.1', null, false, false)));
    }

    /**
     * The HTTP API answers on the port of Trap anyway: the UI and the MCP server run only when asked for.
     *
     * @param list<string> $expected
     */
    #[DataSet([false, false, ['trap', '--port=8000', '-s']], 'neither')]
    #[DataSet([true, false, ['trap', '--port=8000', '--ui=8000', '-s']], 'the UI')]
    #[DataSet([false, true, ['trap', '--port=8000', '--mcp=8000', '-s']], 'the MCP server')]
    #[DataSet([true, true, ['trap', '--port=8000', '--ui=8000', '--mcp=8000', '-s']], 'both')]
    public function putsTheUiAndTheMcpServerOnThePortOnlyWhenAskedFor(bool $ui, bool $mcp, array $expected): void
    {
        $arguments = (new \ReflectionMethod(Process::class, 'arguments'))
            ->invoke(null, ['trap'], 8000, $ui, $mcp, [], [], null);

        Assert::same($arguments, $expected);
    }

    public function setsTheVariablesOfTheUiAndTheMcpServerOnlyWhenAskedFor(): void
    {
        $own = new \ReflectionMethod(Process::class, 'ownEnvironment');
        $base = ['TRAP_TCP_PORTS' => '8000', 'TRAP_TCP_HOST' => '0.0.0.0', 'SHELL_VERBOSITY' => '0'];
        $ui = ['TRAP_UI_PORT' => '8000', 'TRAP_UI_HOST' => '0.0.0.0'];
        $mcp = ['TRAP_MCP_PORT' => '8000', 'TRAP_MCP_HOST' => '0.0.0.0'];

        Assert::same($own->invoke(null, 8000, '0.0.0.0', null, false, false), $base);
        Assert::same($own->invoke(null, 8000, '0.0.0.0', null, true, false), $base + $ui);
        Assert::same(
            $own->invoke(null, 8000, '0.0.0.0', 'secret', false, true),
            $base + $mcp + ['TRAP_MCP_TOKEN' => 'secret'],
        );
        // An empty token over an inherited one: no token
        Assert::same(
            $own->invoke(null, 8000, '0.0.0.0', null, true, true),
            $base + $ui + $mcp + ['TRAP_MCP_TOKEN' => ''],
        );
    }

    /**
     * An inherited token would make Trap take the lifeline of another process, or stop on its close.
     */
    public function dropsAnInheritedLifelineToken(): void
    {
        self::withVariables(['TRAP_LIFELINE' => 'inherited'], static function (): void {
            Assert::false(\array_key_exists('TRAP_LIFELINE', self::environment([], [])));
            Assert::same(self::environment(['TRAP_LIFELINE' => 'own'], [])['TRAP_LIFELINE'], 'own');
        });
    }

    /**
     * The vendor directory comes from the autoloader's path, so a bin directory set apart from it still counts.
     */
    public function runsTheTrapOfTheBinDirectoryThatRunsThisPackage(): void
    {
        $project = Info::TRAP_ROOT . '/runtime/tests/trap-server-project';
        $package = "{$project}/vendor/buggregator/trap";
        $binDir = "{$project}/tools";
        \is_dir($package) or \mkdir($package, 0777, true);
        \is_dir($binDir) or \mkdir($binDir, 0777, true);
        \touch("{$binDir}/trap");
        $saved = [$GLOBALS['_composer_bin_dir'] ?? null, $GLOBALS['_composer_autoload_path'] ?? null];
        $script = new \ReflectionMethod(Process::class, 'script');

        try {
            $GLOBALS['_composer_bin_dir'] = $binDir;
            $GLOBALS['_composer_autoload_path'] = "{$project}/vendor/autoload.php";
            Assert::same($script->invoke(null, $package), "{$binDir}/trap");

            // Neither path resolves: no proof the proxy runs this copy
            $GLOBALS['_composer_autoload_path'] = "{$project}/elsewhere/autoload.php";
            Assert::same($script->invoke(null, "{$project}/missing"), "{$project}/missing/bin/trap");

            unset($GLOBALS['_composer_autoload_path']);
            Assert::same($script->invoke(null, $package), "{$package}/bin/trap");
        } finally {
            foreach (['_composer_bin_dir', '_composer_autoload_path'] as $i => $name) {
                if ($saved[$i] === null) {
                    unset($GLOBALS[$name]);
                } else {
                    $GLOBALS[$name] = $saved[$i];
                }
            }
            \unlink("{$binDir}/trap");
            foreach ([$binDir, $package, \dirname($package), "{$project}/vendor", $project] as $dir) {
                \rmdir($dir);
            }
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataSet(['cli', '/app/trap', '', '', [\PHP_BINARY, '/app/trap/bin/trap']], 'the package of a project')]
    #[DataSet(['cli', 'phar:///opt/trap.phar', '/opt/trap.phar', 'phar:///opt/trap.phar', [\PHP_BINARY, '/opt/trap.phar']], "Trap's phar")]
    #[DataSet(['micro', 'phar:///opt/trap', '/opt/trap', 'phar:///opt/trap', ['/opt/trap']], "Trap's micro binary")]
    #[DataSet(['micro', '/app/trap', '/opt/tool', 'phar:///opt/tool', ['php', '/app/trap/bin/trap']], 'the package beside a micro binary')]
    public function runsTrapAsItIsInstalled(
        string $sapi,
        string $package,
        string $pharFile,
        string $pharRoot,
        array $expected,
    ): void {
        $saved = [$GLOBALS['_composer_bin_dir'] ?? null];
        unset($GLOBALS['_composer_bin_dir']);
        try {
            $command = (new \ReflectionMethod(Process::class, 'command'))
                ->invoke(null, $sapi, $package, $pharFile, $pharRoot);
        } finally {
            $saved[0] === null or $GLOBALS['_composer_bin_dir'] = $saved[0];
        }

        Assert::same($command, $expected);
    }

    public function refusesTheScriptOfAnotherToolsPhar(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('pass the command that runs Trap');

        (new \ReflectionMethod(Process::class, 'script'))
            ->invoke(null, 'phar:///opt/tool.phar/vendor/buggregator/trap', '/opt/tool.phar', 'phar:///opt/tool.phar');
    }

    /**
     * The root of the HTTP API, and the endpoint of the MCP server apart, null without one. Their values are checked by
     * the acceptance `ProcessTest`, which starts Trap.
     */
    public function tellsTheUrlOfTheApiAndOfTheMcpServerApart(): void
    {
        $url = new \ReflectionProperty(Process::class, 'url');
        $mcpUrl = new \ReflectionProperty(Process::class, 'mcpUrl');

        Assert::true($url->isPublic() && $url->isReadOnly());
        Assert::same((string) $url->getType(), 'string');
        Assert::true($mcpUrl->isPublic() && $mcpUrl->isReadOnly());
        Assert::same((string) $mcpUrl->getType(), '?string');
        Assert::same((string) (new \ReflectionMethod(Process::class, 'client'))->getReturnType(), Api::class);
    }

    public function refusesACopy(): never
    {
        $trap = (new \ReflectionClass(Process::class))->newInstanceWithoutConstructor();

        Expect::exception(\Error::class)->withMessageContaining('__clone()');

        clone $trap;
    }

    /**
     * The start timeout is checked after the options: its error tells that they passed, before anything starts.
     */
    #[DataSet(['--xdebug=9013'])]
    #[DataSet(['--xdebug'])]
    #[DataSet(['-v'])]
    #[DataSet(['-vvv'])]
    #[DataSet(['--verbose=2'])]
    #[DataSet(['-n'])]
    #[DataSet(['--no-ansi'])]
    #[DataSet(['--ansi'])]
    #[DataSet(['-vq'], 'quiet after another short option: Symfony Console reads it as verbose')]
    public function letsAnOptionThrough(string $option): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('The start timeout must be');

        Process::start(options: [$option], startTimeout: 0.0);
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     */
    #[DataSet([['port' => 0], 'The port must be 1 to 65535, got 0.'], 'port 0')]
    #[DataSet([['port' => 65536], 'The port must be 1 to 65535, got 65536.'], 'port past the range')]
    #[DataSet([['host' => ''], 'The host must not be empty.'], 'empty host')]
    #[DataSet([['token' => ''], 'The token must not be empty: pass null for none.'], 'empty token')]
    #[DataSet([['token' => '', 'mcp' => true], 'The token must not be empty: pass null for none.'], 'empty token with mcp')]
    #[DataSet([['token' => 'secret'], 'The token guards the MCP server, which runs only with `mcp: true`: the HTTP API asks for no token.'], 'token without mcp')]
    #[DataSet([['token' => 'secret', 'ui' => true], 'The token guards the MCP server'], 'token with the UI only')]
    #[DataSet([['senders' => ['console', '']], 'A sender must not be empty.'], 'empty sender')]
    #[DataSet([['env' => ['TRAP_MCP_PORT' => '9000']], '`TRAP_MCP_PORT` is set by trap()::serve()'], 'own variable')]
    #[DataSet([['env' => ['TRAP_MCP_TOKEN' => 'secret'], 'mcp' => true], '`TRAP_MCP_TOKEN` is set by trap()::serve(): the port, host, token, ui, mcp and stopWithParent go as its arguments.'], 'token variable')]
    #[DataSet([['env' => ['TRAP_MCP_HOST' => '0.0.0.0']], '`TRAP_MCP_HOST` is set by trap()::serve()'], 'mcp host variable without mcp')]
    #[DataSet([['env' => ['trap_tcp_ports' => '9000']], '`trap_tcp_ports` is set by trap()::serve()'], 'own variable in lower case')]
    #[DataSet([['env' => ['TRAP_UI_HOST' => null]], '`TRAP_UI_HOST` is set by trap()::serve()'], 'own variable removed')]
    #[DataSet([['env' => ['SHELL_VERBOSITY' => '-1']], '`SHELL_VERBOSITY` is set by trap()::serve()'], 'verbosity variable')]
    #[DataSet([['env' => ['TRAP_LIFELINE' => 'token']], '`TRAP_LIFELINE` is set by trap()::serve()'], 'lifeline variable')]
    #[DataSet([['options' => ['--lifeline=f00d']], '`--lifeline=f00d` is set from the arguments of trap()::serve(): pass stopWithParent there.'], 'lifeline option')]
    #[DataSet([['options' => ['--quiet']], '`--quiet` would hide the line'], 'quiet option')]
    #[DataSet([['options' => ['-q']], '`-q` would hide the line'], 'short quiet option')]
    #[DataSet([['options' => ['-qv']], '`-qv` would hide the line'], 'quiet option before another short one')]
    #[DataSet([['options' => ['--silent']], '`--silent` would hide the line'], 'silent option')]
    #[DataSet([['options' => ['-vp1025']], '`-vp1025` is set from the arguments'], 'port option after another short one')]
    #[DataSet([['senders' => ['console', 'ui']], 'The `ui` sender is set from the arguments of trap()::serve(): pass `ui: true`.'], 'ui sender')]
    #[DataSet([['senders' => ['UI']], 'The `ui` sender is set from the arguments'], 'ui sender in upper case')]
    #[DataSet([['senders' => ['xdebug']], 'The `xdebug` sender takes a port of its own'], 'xdebug sender')]
    #[DataSet([['options' => ['--sender=ui']], '`--sender=ui` is set from the arguments of trap()::serve(): pass the senders there.'], 'sender option')]
    #[DataSet([['options' => ['--sender', 'xdebug']], '`--sender` is set from the arguments'], 'sender option with a separate value')]
    #[DataSet([['options' => ['-sui']], '`-sui` is set from the arguments'], 'short sender option')]
    #[DataSet([['options' => ['-s', 'ui']], '`-s` is set from the arguments'], 'short sender option with a separate value')]
    #[DataSet([['options' => ['-vsxdebug']], '`-vsxdebug` is set from the arguments'], 'sender option after another short one')]
    #[DataSet([['command' => []], 'The command must not be empty.'], 'empty command')]
    #[DataSet([['startTimeout' => 0.0], 'The start timeout must be a number of seconds above 0, got 0.'], 'zero start timeout')]
    #[DataSet([['startTimeout' => \INF], 'The start timeout must be a number of seconds above 0, got INF.'], 'infinite start timeout')]
    #[DataSet([['options' => ['-v', '--port=1025']], '`--port=1025` is set from the arguments'], 'port option')]
    #[DataSet([['options' => ['-p1025']], '`-p1025` is set from the arguments'], 'short port option')]
    #[DataSet([['options' => ['--mcp']], '`--mcp` is set from the arguments'], 'mcp option')]
    #[DataSet([['options' => ['--mcp=9000']], '`--mcp=9000` is set from the arguments of trap()::serve(): pass the port, ui or mcp there.'], 'mcp option with a port')]
    #[DataSet([['token' => 'secret', 'mcp' => true, 'startTimeout' => 0.0], 'The start timeout must be'], 'token with mcp')]
    #[DataSet([['options' => ['--ui=8080']], '`--ui=8080` is set from the arguments'], 'ui option')]
    #[DataSet([['options' => ['--xdebug=--api'], 'startTimeout' => 0.0], 'The start timeout must be'], 'api in the value of another option')]
    #[DataSet([['options' => ['--api=8001']], '`--api=8001` would move the HTTP API off the port of trap()::serve().'], 'api option')]
    #[DataSet([['env' => ['TRAP_API_PORT' => '8001']], '`TRAP_API_PORT` would move the HTTP API off the port of trap()::serve().'], 'api variable')]
    #[DataSet([['env' => ['trap_api_host' => '0.0.0.0']], '`trap_api_host` would move the HTTP API'], 'api host variable in lower case')]
    #[DataSet([['timeout' => -1.0], 'The timeout must be a number of seconds above 0, got -1.'], 'negative client timeout')]
    #[DataSet([['outputFile' => ''], 'The output file must not be empty'], 'empty output file')]
    public function refusesAnArgument(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        Process::start(...$arguments);
    }

    /**
     * @param array<non-empty-string, string> $own
     * @param array<non-empty-string, string|null> $env
     *
     * @return array<string, string>
     */
    private static function environment(array $own, array $env): array
    {
        /** @var array<string, string> */
        return (new \ReflectionMethod(Process::class, 'environment'))->invoke(null, $own, $env);
    }

    /**
     * Runs `$test` with the variables set in the environment of this process, and restores them after it.
     *
     * @param array<non-empty-string, string> $variables
     */
    private static function withVariables(array $variables, \Closure $test): void
    {
        $saved = [];
        foreach ($variables as $name => $value) {
            $saved[$name] = \getenv($name);
            \putenv("{$name}={$value}");
        }

        try {
            $test();
        } finally {
            foreach ($saved as $name => $value) {
                \putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }
}
