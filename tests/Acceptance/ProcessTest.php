<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Acceptance;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Exception\StartFailed;
use Buggregator\Trap\Client\Api\Process;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Tests\Acceptance\Support\RecordingLogger;
use Buggregator\Trap\Tests\Acceptance\Support\TrapProcess;
use Psr\Log\LogLevel;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

/**
 * `Process` starts the package's own `bin/trap`, as a suite of a project starts its `vendor/bin/trap`.
 */
#[Test]
#[Covers(Process::class)]
final class ProcessTest
{
    private ?Process $trap = null;

    #[AfterTest]
    public function stopTrap(): void
    {
        $this->trap?->stop();
        $this->trap = null;
    }

    public function startsOnAFreePortThatTakesTrafficAndAnswersTheApi(): void
    {
        $this->trap = $trap = Process::start();
        $api = $trap->client();
        $mark = $api->mark();

        [$status] = TrapProcess::http($trap->port, 'GET', '/orders?id=42');
        [$event] = $api->events()->since($mark)->type('http-dump')->waitFor(timeout: 10);
        [$mcpStatus] = TrapProcess::http($trap->port, 'POST', '/mcp', '{}', ['Content-Type' => 'application/json']);

        Assert::same($trap->url, "http://127.0.0.1:{$trap->port}");
        Assert::null($trap->mcpUrl);
        Assert::same($trap->host, '127.0.0.1');
        Assert::same($api, $trap->client());
        Assert::same($status, 404);
        Assert::string($event->summary)->contains('/orders');
        Assert::same($api->server()->version, Info::version() . '-trap');
        // No MCP server: the request is an HTTP dump like any other
        Assert::same($mcpStatus, 404);
    }

    public function trapServeStartsAndStopsTrap(): void
    {
        $logger = new RecordingLogger();
        $this->trap = $trap = trap()::serve(token: 'secret', mcp: true, logger: $logger, timeout: 7.0);

        Assert::instanceOf($trap, Process::class);
        Assert::true($trap->isRunning());
        Assert::true($trap->client()->isReady());
        $caller = (new \ReflectionProperty(Api::class, 'caller'))->getValue($trap->client());
        Assert::same($caller->timeout, 7.0);
        Assert::same($trap->mcpUrl, "{$trap->url}/mcp");
        // The token was passed on to Trap: its MCP server asks for it
        Assert::same(self::mcpStatus($trap, null), 401);
        Assert::same(self::mcpStatus($trap, 'secret'), 200);

        $trap->stop();

        Assert::false($trap->isRunning());
        Assert::false(TrapProcess::isListening($trap->port));
        Assert::count($logger->records, 1);
    }

    /**
     * `trap()::serve()` passes its arguments on to the start: a stand-in for Trap prints what it got, and the start
     * fails once the start timeout runs out. The logger and the client's timeout are checked on a real Trap above.
     */
    public function trapServePassesItsArgumentsOn(): void
    {
        $port = TrapProcess::freePort();
        $file = Info::TRAP_ROOT . '/runtime/tests/trap-serve-arguments.log';
        \is_dir(\dirname($file)) or \mkdir(\dirname($file), 0777, true);

        try {
            trap()::serve(
                port: $port,
                host: 'localhost',
                token: 'secret',
                senders: ['console'],
                ui: true,
                mcp: true,
                options: ['--verbose'],
                env: ['TRAP_ECHO' => 'passed'],
                command: [\PHP_BINARY, Info::TRAP_ROOT . '/tests/Stub/trap-echo.php'],
                outputFile: $file,
                startTimeout: 1.5,
                timeout: 4.0,
                stopWithParent: false,
            );
            Assert::fail('The stand-in for Trap started.');
        } catch (StartFailed $e) {
            Assert::string($e->getMessage())->contains("at http://127.0.0.1:{$port} within 1.5 s");
            $output = $e->output;
        }

        Assert::string((string) \file_get_contents($file))->contains('"argv"');
        \unlink($file);
        /** @var array{argv: list<string>, env: array<string, string|false>} $started */
        $started = \json_decode(\trim($output), true, flags: \JSON_THROW_ON_ERROR);
        Assert::same($started['argv'], ["--port={$port}", "--ui={$port}", "--mcp={$port}", '--sender=console', '--verbose']);
        Assert::same($started['env'], [
            'TRAP_TCP_PORTS' => (string) $port,
            'TRAP_TCP_HOST' => 'localhost',
            'TRAP_MCP_TOKEN' => 'secret',
            'TRAP_UI_PORT' => (string) $port,
            'TRAP_ECHO' => 'passed',
        ]);
    }

    public function stopHandsTheOutputToTheLoggerOnce(): void
    {
        $logger = new RecordingLogger();
        $file = Info::TRAP_ROOT . '/runtime/tests/trap-server-output.log';
        \is_dir(\dirname($file)) or \mkdir(\dirname($file), 0777, true);
        $trap = Process::start(senders: ['console'], outputFile: $file, logger: $logger);
        $this->trap = $trap;
        $mark = $trap->client()->mark();
        TrapProcess::http($trap->port, 'GET', '/printed-by-the-console-sender');
        $trap->client()->events()->since($mark)->waitFor(timeout: 10);

        $trap->stop();
        $trap->stop();

        Assert::false($trap->isRunning());
        Assert::false(TrapProcess::isListening($trap->port));
        Assert::count($logger->records, 1);
        [$level, $message, $context] = $logger->records[0];
        Assert::same($level, LogLevel::DEBUG);
        Assert::string($message)->contains('/printed-by-the-console-sender')->notContains("\e[");
        Assert::same($context, ['url' => $trap->url]);
        Assert::same(\trim($trap->output()), $message);
        Assert::string((string) \file_get_contents($file))->contains('/printed-by-the-console-sender');
        \unlink($file);
    }

    public function theDestructorStopsTrap(): void
    {
        $trap = Process::start();
        $port = $trap->port;

        unset($trap);

        Assert::false(TrapProcess::isListening($port));
    }

    /**
     * The token guards the MCP server only: the HTTP API asks for none.
     */
    public function aTokenIsAskedOfMcpClientsOnly(): void
    {
        $this->trap = $trap = Process::start(token: 'secret', mcp: true);

        Assert::true($trap->client()->isReady());
        Assert::true(Api::create($trap->url)->isReady());
        Assert::same(self::mcpStatus($trap, null), 401);
    }

    public function theWebUiSharesThePort(): void
    {
        $this->trap = $trap = Process::start(ui: true);

        $response = TrapProcess::exchange($trap->port, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

        // After `103 Early Hints`
        Assert::string($response)->contains("HTTP/1.1 200")->ignoringCase()->contains("<html");
    }

    public function trapThatExitsFailsWithItsOutput(): never
    {
        Expect::exception(StartFailed::class)
            ->withMessageContaining('exited with code')
            ->withMessageContaining('--no-such-option');

        Process::start(options: ['--no-such-option']);
    }

    /**
     * A socket bound without listening refuses no connection, yet holds the port: Trap would wait for it.
     */
    public function aPortBoundWithoutListeningIsRefusedAtOnce(): never
    {
        $socket = \socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP) ?: throw new \RuntimeException('No socket.');
        \socket_bind($socket, '127.0.0.1', 0) && \socket_getsockname($socket, $address, $port)
            or throw new \RuntimeException('Unable to bind.');
        \assert($port >= 1 && $port <= 65535);
        $start = \microtime(true);

        Expect::exception(StartFailed::class)->withMessageContaining("Port {$port} is taken: ");

        try {
            Process::start(port: $port, startTimeout: 5.0);
        } finally {
            \socket_close($socket);
            Assert::float(\microtime(true) - $start)->lessThan(1.0);
        }
    }

    /**
     * Trap closed the connections of the first run, which hold the port in TIME_WAIT for a minute.
     */
    public function restartsOnTheSamePortAtOnce(): void
    {
        $first = Process::start();
        $port = $first->port;
        TrapProcess::http($port, 'GET', '/before-the-restart');
        $first->stop();

        $this->trap = $trap = Process::start(port: $port);

        Assert::true($trap->client()->isReady());
    }

    /**
     * Windows and BSD let Trap bind the wildcard address beside the listener, which would answer the client.
     */
    #[DataSet(['0.0.0.0'], 'IPv4')]
    #[DataSet(['::'], 'IPv6 and IPv4')]
    public function aWildcardPortListenedOnLocallyIsRefused(string $host): never
    {
        $socket = \socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP) ?: throw new \RuntimeException('No socket.');
        \socket_bind($socket, '127.0.0.1', 0) && \socket_listen($socket) && \socket_getsockname($socket, $address, $port)
            or throw new \RuntimeException('Unable to listen.');
        \assert($port >= 1 && $port <= 65535);

        Expect::exception(StartFailed::class)->withMessageContaining("Port {$port} is taken: ");

        try {
            Process::start(port: $port, host: $host);
        } finally {
            \socket_close($socket);
        }
    }

    /**
     * A child the suite forked runs the destructor too: the Trap and the output are the parent's. The child can't wait
     * for Trap, so it tells that Trap runs by other means.
     */
    public function aForkedProcessLeavesTrapRunning(): void
    {
        \function_exists('pcntl_fork') && \function_exists('posix_kill')
            or throw new SkipTest('Needs the pcntl and posix extensions.');
        $this->trap = $trap = Process::start();
        $seen = (string) \tempnam(\sys_get_temp_dir(), 'trap-fork-');

        $child = \pcntl_fork();
        $child >= 0 or throw new \RuntimeException('Unable to fork.');
        if ($child === 0) {
            \file_put_contents($seen, $trap->isRunning() ? 'running' : 'stopped');
            $trap->stop();
            // Ends the child before the test runner's own shutdown runs in it
            \posix_kill(\getmypid(), \SIGKILL);
        }
        \pcntl_waitpid($child, $status);

        $childSaw = \file_get_contents($seen);
        \unlink($seen);
        Assert::same($childSaw, 'running');
        Assert::true($trap->isRunning());
        Assert::true($trap->client()->isReady());
        Assert::string($trap->output())->contains("Server started on 127.0.0.1:{$trap->port}");
    }

    /**
     * No other port would bind either, so a picked one is not replaced.
     */
    public function anAddressOfNoInterfaceFailsWithTheReason(): void
    {
        try {
            Process::start(host: '10.255.255.1');
            Assert::fail('Trap started on an address of no interface.');
        } catch (StartFailed $e) {
            Assert::string($e->getMessage())->startsWith('Unable to find a free port on 10.255.255.1: ');
            Assert::null($e->getPrevious());
        }

        Expect::exception(StartFailed::class)->withMessageContaining('Unable to bind 10.255.255.1:1025: ');

        Process::start(port: 1025, host: '10.255.255.1');
    }

    public function anInheritedXdebugProxyFlagOpensNoOtherPort(): void
    {
        $saved = \getenv('XDEBUG_PROXY_ENABLED');
        \putenv('XDEBUG_PROXY_ENABLED=true');
        try {
            $this->trap = $trap = Process::start();
        } finally {
            \putenv($saved === false ? 'XDEBUG_PROXY_ENABLED' : "XDEBUG_PROXY_ENABLED={$saved}");
        }

        Assert::same(\substr_count($trap->output(), 'Server started on'), 1);
    }

    public function theIpv6HostGoesWithoutBrackets(): void
    {
        $this->trap = $trap = Process::start(host: '::');

        Assert::same($trap->host, '::1');
        Assert::same($trap->url, "http://[::1]:{$trap->port}");
        Assert::true($trap->client()->isReady());
    }

    public function localhostIsReachedOverIpv4(): void
    {
        $this->trap = $trap = Process::start(host: 'localhost');

        Assert::same($trap->url, "http://127.0.0.1:{$trap->port}");
        Assert::same($trap->host, '127.0.0.1');
        Assert::true($trap->client()->isReady());
    }

    /**
     * The OS closes the lifeline of a suite killed outright, which runs no shutdown function and no destructor.
     */
    public function trapStopsWhenTheSuiteIsKilled(): void
    {
        $file = Info::TRAP_ROOT . '/runtime/tests/trap-server-holder.log';
        \is_dir(\dirname($file)) or \mkdir(\dirname($file), 0777, true);
        [$holder, $port, $pid] = self::startHolder(stopWithParent: true, outputFile: $file);
        try {
            self::kill($holder);

            TrapProcess::waitFor(
                static fn(): ?bool => TrapProcess::isListening($port) || self::isAlive($pid) ? null : true,
                "Trap of the killed suite to stop",
            );
            Assert::string((string) \file_get_contents($file))
                ->contains('The process that started Trap is gone: stopping.');
        } finally {
            self::kill($holder, $pid);
            @\unlink($file);
        }
    }

    /**
     * With `SOCK_CLOEXEC` the lifeline stays out of a process the suite starts after Trap, as an application server,
     * which would otherwise hold Trap up past the suite.
     */
    public function trapStopsWhileAProcessStartedAfterItRuns(): void
    {
        \PHP_OS_FAMILY === 'Linux' && \defined('SOCK_CLOEXEC')
            or throw new SkipTest('Needs Linux and the SOCK_CLOEXEC of PHP 8.4.');
        $file = Info::TRAP_ROOT . '/runtime/tests/trap-server-holder-child.log';
        \is_dir(\dirname($file)) or \mkdir(\dirname($file), 0777, true);
        [$holder, $port, $pid, $child, $uninherited] = self::startHolder(true, $file, child: true);
        try {
            Assert::true($uninherited);
            Assert::int($child)->greaterThan(0);
            self::kill($holder);

            TrapProcess::waitFor(
                static fn(): ?bool => TrapProcess::isListening($port) || self::isAlive($pid) ? null : true,
                'Trap of the killed suite to stop',
            );
            Assert::string((string) \file_get_contents($file))->contains('The process that started Trap is gone');
            Assert::true(self::isAlive($child));
        } finally {
            self::kill($holder, $pid);
            $child > 0 && self::isAlive($child) and \exec("kill -9 {$child}");
            @\unlink($file);
        }
    }

    /**
     * Each host takes the socket the processes started later don't inherit: an IPv6 one, and a name resolved as Trap
     * binds it.
     */
    #[DataSet(['::'], 'IPv6')]
    #[DataSet(['hostname'], 'name of this machine')]
    public function theLifelineStaysUninheritedForAnyHost(string $host): void
    {
        \PHP_OS_FAMILY === 'Linux' && \defined('SOCK_CLOEXEC')
            or throw new SkipTest('Needs Linux and the SOCK_CLOEXEC of PHP 8.4.');
        if ($host === 'hostname') {
            $host = (string) \gethostname();
            $address = \gethostbyname($host);
            self::bindable($address) or throw new SkipTest("`{$host}` resolves to no address of this machine.");
        }

        $this->trap = $trap = Process::start(host: $host);

        Assert::notNull((new \ReflectionProperty(Process::class, 'lifelineSocket'))->getValue($trap));
    }

    public function trapOutlivesTheSuiteWithoutTheLifeline(): void
    {
        [$holder, $port, $pid] = self::startHolder(stopWithParent: false);
        try {
            self::kill($holder);
            \usleep(1_500_000);

            Assert::true(TrapProcess::isListening($port));
            Assert::true(self::isAlive($pid));
        } finally {
            self::kill($holder, $pid);
        }
    }

    /**
     * `stop()` ends Trap before it closes the lifeline: Trap tells of no lost process on its way out.
     */
    public function stopEndsTrapWithTheLifeline(): void
    {
        $trap = Process::start();

        $trap->stop();

        Assert::false($trap->isRunning());
        Assert::false(TrapProcess::isListening($trap->port));
        Assert::string($trap->output())->notContains('The process that started Trap is gone');
    }

    /**
     * Without a lifeline of its own an inherited token would still reach Trap, unless it is dropped.
     */
    public function anInheritedLifelineTokenIsDropped(): void
    {
        $saved = \getenv('TRAP_LIFELINE');
        \putenv('TRAP_LIFELINE=inherited');
        try {
            $this->trap = $trap = Process::start(stopWithParent: false);
        } finally {
            \putenv($saved === false ? 'TRAP_LIFELINE' : "TRAP_LIFELINE={$saved}");
        }

        Assert::same(TrapProcess::exchange($trap->port, "TRAP-LIFELINE/1 inherited\n", timeout: 1.0), '');
        Assert::true($trap->isRunning());
    }

    /**
     * A wrapper that passes on only the options it knows runs a Trap with no lifeline: the start fails and ends it.
     */
    public function aTrapThatDoesNotTakeTheLifelineFailsTheStart(): void
    {
        $port = TrapProcess::freePort();
        $command = [\PHP_BINARY, Info::TRAP_ROOT . '/tests/Stub/trap-without-lifeline.php'];

        try {
            Process::start(port: $port, command: $command, timeout: 1.0);
            Assert::fail('Trap started without taking the lifeline.');
        } catch (StartFailed $e) {
            Assert::string($e->getMessage())
                ->contains('Trap did not take the lifeline within 1 s')
                ->contains('`--lifeline`');
        }

        Assert::false(TrapProcess::isListening($port));
    }

    /**
     * Trap closes a lifeline of another token unanswered: the start tells that from a Trap that stays silent.
     */
    public function aTrapThatRefusesTheLifelineFailsTheStart(): void
    {
        $port = TrapProcess::freePort();
        $command = [\PHP_BINARY, Info::TRAP_ROOT . '/tests/Stub/trap-other-lifeline.php'];

        try {
            Process::start(port: $port, command: $command);
            Assert::fail('Trap started with a lifeline it refused.');
        } catch (StartFailed $e) {
            Assert::string($e->getMessage())->contains('Trap closed the lifeline without taking it.');
        }

        Assert::false(TrapProcess::isListening($port));
    }

    public function aPortAnotherTrapListensOnIsRefused(): never
    {
        $this->trap = $other = Process::start();

        Expect::exception(StartFailed::class)->withMessageContaining("Port {$other->port} is taken");

        Process::start(port: $other->port);
    }

    /**
     * The status of an MCP `ping` to the MCP server of the Trap.
     */
    private static function mcpStatus(Process $trap, ?string $token): int
    {
        [$status] = TrapProcess::http(
            $trap->port,
            'POST',
            '/mcp',
            '{"jsonrpc":"2.0","id":1,"method":"ping"}',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream']
                + ($token === null ? [] : ['Authorization' => "Bearer {$token}"]),
        );

        return $status;
    }

    /**
     * Starts a PHP process that starts a Trap and holds it, as a suite does.
     *
     * @param string|null $outputFile Where Trap's output goes; a temporary file by default.
     *
     * @param bool $child Whether the holder starts a long `sleep` after Trap, as an application server.
     *
     * @return array{resource, int, int, int, bool} The holder, the port and the PID of its Trap, the PID of the child
     *         or 0, and whether the lifeline keeps from the processes started after it.
     */
    private static function startHolder(bool $stopWithParent, ?string $outputFile = null, bool $child = false): array
    {
        $holder = \proc_open(
            [
                \PHP_BINARY,
                Info::TRAP_ROOT . '/tests/Stub/trap-server-holder.php',
                $stopWithParent ? '1' : '0',
                $outputFile ?? '',
                ...($child ? ['child'] : []),
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        ) ?: throw new \RuntimeException('Unable to start the holder.');
        \fclose($pipes[0]);
        // Trap inherits the pipes of the holder on Windows: a blocking read would wait for Trap too
        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);

        $line = '';
        $deadline = \microtime(true) + 15.0;
        while (!\str_contains($line, "\n") && \microtime(true) < $deadline && \proc_get_status($holder)['running']) {
            $line .= (string) \fgets($pipes[1]);
            \usleep(20_000);
        }
        if (\preg_match('/^(\d+) (\d+) (\d+) ([01])\n/', $line, $m) !== 1) {
            $error = (string) \stream_get_contents($pipes[2]);
            self::kill($holder);
            throw new \RuntimeException("The holder printed no port: {$line}{$error}");
        }

        return [$holder, (int) $m[1], (int) $m[2], (int) $m[3], $m[4] === '1'];
    }

    /**
     * Kills the holder at once, as `SIGKILL` does, not its Trap; then the Trap of `$pid` if it still runs.
     *
     * @param resource $holder
     */
    private static function kill($holder, ?int $pid = null): void
    {
        if (\is_resource($holder) && \proc_get_status($holder)['running']) {
            $status = \proc_get_status($holder);
            \PHP_OS_FAMILY === 'Windows'
                ? \exec("taskkill /F /PID {$status['pid']} 2>NUL")
                : \proc_terminate($holder, 9);
            $deadline = \microtime(true) + 5.0;
            while (\proc_get_status($holder)['running'] && \microtime(true) < $deadline) {
                \usleep(20_000);
            }
        }
        \is_resource($holder) and \proc_close($holder);
        if ($pid !== null && self::isAlive($pid)) {
            \PHP_OS_FAMILY === 'Windows' ? \exec("taskkill /F /T /PID {$pid} 2>NUL") : \exec("kill -9 {$pid}");
        }
    }

    private static function bindable(string $address): bool
    {
        if (\filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $socket = \socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP) ?: throw new \RuntimeException('No socket.');
        try {
            return @\socket_bind($socket, $address, 0);
        } finally {
            \socket_close($socket);
        }
    }

    /**
     * @param int $pid Not a process at or below 0: `kill -0 0` asks about the whole process group.
     */
    private static function isAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (\PHP_OS_FAMILY !== 'Windows') {
            \exec("kill -0 {$pid} 2>/dev/null", result_code: $code);

            return $code === 0;
        }
        \exec("tasklist /FI \"PID eq {$pid}\" /NH 2>NUL", $lines);

        return \str_contains(\implode("\n", $lines), " {$pid} ");
    }
}
