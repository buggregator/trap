<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Acceptance;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\AuthenticationFailed;
use Buggregator\Trap\Client\Mcp\Exception\StartFailed;
use Buggregator\Trap\Client\Mcp\TrapServer;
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
 * `TrapServer` starts the package's own `bin/trap`, as a suite of a project starts its `vendor/bin/trap`.
 */
#[Test]
#[Covers(TrapServer::class)]
final class TrapServerTest
{
    private ?TrapServer $trap = null;

    #[AfterTest]
    public function stopTrap(): void
    {
        $this->trap?->stop();
        $this->trap = null;
    }

    public function startsOnAFreePortThatTakesTrafficAndAnswersMcp(): void
    {
        $this->trap = $trap = TrapServer::start();
        $mcp = $trap->client();
        $mark = $mcp->mark();

        [$status] = TrapProcess::http($trap->port, 'GET', '/orders?id=42');
        [$event] = $mcp->events()->since($mark)->type('http-dump')->waitFor(timeout: 10);

        Assert::same($trap->url, "http://127.0.0.1:{$trap->port}/mcp");
        Assert::same($trap->host, '127.0.0.1');
        Assert::same($mcp, $trap->client());
        Assert::same($status, 404);
        Assert::string($event->summary)->contains('/orders');
        Assert::same($mcp->server()->version, Info::version());
    }

    public function stopHandsTheOutputToTheLoggerOnce(): void
    {
        $logger = new RecordingLogger();
        $file = Info::TRAP_ROOT . '/runtime/tests/trap-server-output.log';
        \is_dir(\dirname($file)) or \mkdir(\dirname($file), 0777, true);
        $trap = TrapServer::start(senders: ['console'], outputFile: $file, logger: $logger);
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
        $trap = TrapServer::start();
        $port = $trap->port;

        unset($trap);

        Assert::false(TrapProcess::isListening($port));
    }

    public function aTokenIsAskedOfOtherClients(): void
    {
        $this->trap = $trap = TrapServer::start(token: 'secret');

        Assert::true($trap->client()->isReady());
        Expect::exception(AuthenticationFailed::class);

        Mcp::create($trap->url, token: '')->isReady();
    }

    public function theWebUiSharesThePort(): void
    {
        $this->trap = $trap = TrapServer::start(ui: true);

        $response = TrapProcess::exchange($trap->port, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

        // After `103 Early Hints`
        Assert::string($response)->contains("HTTP/1.1 200")->ignoringCase()->contains("<html");
    }

    public function trapThatExitsFailsWithItsOutput(): never
    {
        Expect::exception(StartFailed::class)
            ->withMessageContaining('exited with code')
            ->withMessageContaining('--no-such-option');

        TrapServer::start(options: ['--no-such-option']);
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
            TrapServer::start(port: $port, startTimeout: 5.0);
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
        \in_array(\PHP_OS_FAMILY, ['Linux', 'Windows'], true)
            or throw new SkipTest('The TIME_WAIT of a closed connection holds the port here.');
        $first = TrapServer::start();
        $port = $first->port;
        TrapProcess::http($port, 'GET', '/before-the-restart');
        $first->stop();

        $this->trap = $trap = TrapServer::start(port: $port);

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
            TrapServer::start(port: $port, host: $host);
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
        $this->trap = $trap = TrapServer::start();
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
            TrapServer::start(host: '10.255.255.1');
            Assert::fail('Trap started on an address of no interface.');
        } catch (StartFailed $e) {
            Assert::string($e->getMessage())->startsWith('Unable to find a free port on 10.255.255.1: ');
            Assert::null($e->getPrevious());
        }

        Expect::exception(StartFailed::class)->withMessageContaining('Unable to bind 10.255.255.1:1025: ');

        TrapServer::start(port: 1025, host: '10.255.255.1');
    }

    public function anInheritedXdebugProxyFlagOpensNoOtherPort(): void
    {
        $saved = \getenv('XDEBUG_PROXY_ENABLED');
        \putenv('XDEBUG_PROXY_ENABLED=true');
        try {
            $this->trap = $trap = TrapServer::start();
        } finally {
            \putenv($saved === false ? 'XDEBUG_PROXY_ENABLED' : "XDEBUG_PROXY_ENABLED={$saved}");
        }

        Assert::same(\substr_count($trap->output(), 'Server started on'), 1);
    }

    public function theIpv6HostGoesWithoutBrackets(): void
    {
        $this->trap = $trap = TrapServer::start(host: '::');

        Assert::same($trap->host, '::1');
        Assert::same($trap->url, "http://[::1]:{$trap->port}/mcp");
        Assert::true($trap->client()->isReady());
    }

    public function localhostIsReachedOverIpv4(): void
    {
        $this->trap = $trap = TrapServer::start(host: 'localhost');

        Assert::same($trap->url, "http://127.0.0.1:{$trap->port}/mcp");
        Assert::same($trap->host, '127.0.0.1');
        Assert::true($trap->client()->isReady());
    }

    public function aPortAnotherTrapListensOnIsRefused(): never
    {
        $this->trap = $other = TrapServer::start();

        Expect::exception(StartFailed::class)->withMessageContaining("Port {$other->port} is taken");

        TrapServer::start(port: $other->port);
    }
}
