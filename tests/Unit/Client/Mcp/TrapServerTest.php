<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp;

use Buggregator\Trap\Client\Mcp\TrapServer;
use Buggregator\Trap\Server\Info;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

/**
 * The arguments {@see TrapServer::start()} refuses before it starts anything, and how it picks what it runs and where
 * its client connects.
 */
#[Test]
#[Covers(TrapServer::class)]
final class TrapServerTest
{
    #[DataSet(['cli', '/usr/bin/php8.4', '/usr/bin/php8.4'], 'cli')]
    #[DataSet(['phpdbg', '/usr/bin/phpdbg', 'php'], 'phpdbg')]
    #[DataSet(['cli', '', 'php'], 'unknown binary')]
    public function runsTrapWithTheCliPhp(string $sapi, string $binary, string $expected): void
    {
        $php = (new \ReflectionMethod(TrapServer::class, 'php'))->invoke(null, $sapi, $binary);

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
        $clientHost = (new \ReflectionMethod(TrapServer::class, 'clientHost'))->invoke(null, $host);

        Assert::same($clientHost, $expected);
    }

    #[DataSet(["Can't listen on port 8000: Socket bind failed: Address already in use. Retrying every second.", 8000, true], 'the port')]
    #[DataSet(["Can't listen on port 80001: Socket bind failed: Address already in use.", 8000, false], 'a longer port')]
    #[DataSet(["Can't listen on port 4318: Socket bind failed: Address already in use.", 8000, false], 'another port')]
    #[DataSet([" App  Server started on 127.0.0.1:8000", 8000, false], 'a bound port')]
    public function tellsAPortTrapCanNotListenOn(string $output, int $port, bool $expected): void
    {
        $server = (new \ReflectionClass(TrapServer::class))->newInstanceWithoutConstructor();

        $cannot = (new \ReflectionMethod(TrapServer::class, 'cannotListen'))->invoke($server, $output, $port);

        Assert::same($cannot, $expected);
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
        $script = new \ReflectionMethod(TrapServer::class, 'script');

        try {
            $GLOBALS['_composer_bin_dir'] = $binDir;
            $GLOBALS['_composer_autoload_path'] = "{$project}/vendor/autoload.php";
            Assert::same($script->invoke(null, $package), "{$binDir}/trap");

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
     * @param array<non-empty-string, mixed> $arguments
     */
    #[DataSet([['port' => 0], 'The port must be 1 to 65535, got 0.'], 'port 0')]
    #[DataSet([['port' => 65536], 'The port must be 1 to 65535, got 65536.'], 'port past the range')]
    #[DataSet([['host' => ''], 'The host must not be empty.'], 'empty host')]
    #[DataSet([['token' => ''], 'The token must not be empty: pass null for none.'], 'empty token')]
    #[DataSet([['senders' => ['console', '']], 'A sender must not be empty.'], 'empty sender')]
    #[DataSet([['env' => ['TRAP_MCP_PORT' => '9000']], '`TRAP_MCP_PORT` is set by start()'], 'own variable')]
    #[DataSet([['env' => ['trap_tcp_ports' => '9000']], '`trap_tcp_ports` is set by start()'], 'own variable in lower case')]
    #[DataSet([['env' => ['TRAP_UI_HOST' => null]], '`TRAP_UI_HOST` is set by start()'], 'own variable removed')]
    #[DataSet([['env' => ['SHELL_VERBOSITY' => '-1']], '`SHELL_VERBOSITY` is set by start()'], 'verbosity variable')]
    #[DataSet([['options' => ['--quiet']], '`--quiet` would hide the line'], 'quiet option')]
    #[DataSet([['options' => ['-q']], '`-q` would hide the line'], 'short quiet option')]
    #[DataSet([['options' => ['-vq']], '`-vq` would hide the line'], 'quiet option after another short one')]
    #[DataSet([['options' => ['-qv']], '`-qv` would hide the line'], 'quiet option before another short one')]
    #[DataSet([['options' => ['-vp1025']], '`-vp1025` is set from the arguments'], 'port option after another short one')]
    #[DataSet([['command' => []], 'The command must not be empty.'], 'empty command')]
    #[DataSet([['startTimeout' => 0.0], 'The start timeout must be a number of seconds above 0, got 0.'], 'zero start timeout')]
    #[DataSet([['startTimeout' => \INF], 'The start timeout must be a number of seconds above 0, got INF.'], 'infinite start timeout')]
    #[DataSet([['options' => ['-v', '--port=1025']], '`--port=1025` is set from the arguments'], 'port option')]
    #[DataSet([['options' => ['-p1025']], '`-p1025` is set from the arguments'], 'short port option')]
    #[DataSet([['options' => ['--mcp']], '`--mcp` is set from the arguments'], 'mcp option')]
    #[DataSet([['options' => ['--ui=8080']], '`--ui=8080` is set from the arguments'], 'ui option')]
    #[DataSet([['timeout' => -1.0], 'The timeout must be a number of seconds above 0, got -1.'], 'negative client timeout')]
    #[DataSet([['outputFile' => ''], 'The output file must not be empty'], 'empty output file')]
    public function refusesAnArgument(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        TrapServer::start(...$arguments);
    }
}
