<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp;

use Buggregator\Trap\Client\Mcp\TrapServer;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

/**
 * The arguments {@see TrapServer::start()} refuses before it starts anything.
 */
#[Test]
#[Covers(TrapServer::class)]
final class TrapServerTest
{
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
