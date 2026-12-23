<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Socket;

use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Socket\Client;
use Buggregator\Trap\Server\Socket\Exception\ServerStopped;
use Buggregator\Trap\Server\Socket\Server;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(Server::class)]
final class ServerTest
{
    #[Test]
    public function acceptsBeforeAcceptPeriodWhenWoken(): void
    {
        $accepted = 0;
        [$server, $port] = $this->listen(static function (Client $client) use (&$accepted): void {
            ++$accepted;
        });
        $remote = null;

        try {
            // Polls with nothing to accept: the next poll is an hour later
            $server->process();
            $remote = $this->connect($port);
            \usleep(50_000);

            $server->process();
            Assert::same($accepted, 0);

            [$read] = $server->getSockets();
            $server->wake($read);
            $server->process();
            Assert::same($accepted, 1);
        } finally {
            $remote === null or \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function listensForClientSockets(): void
    {
        $clients = [];
        [$server, $port] = $this->listen(static function (Client $client) use (&$clients): void {
            $clients[] = $client;
        });
        $remote = $this->connect($port);

        try {
            \usleep(50_000);
            $server->process();
            [$read, $write] = $server->getSockets();

            Assert::same(\count($read), 2);
            Assert::same($read[1], $clients[0]->getSocket());
            Assert::same($write, []);
        } finally {
            \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function stopsListeningWhenCancelled(): void
    {
        [$server, $port] = $this->listen();
        $remote = $this->connect($port);

        try {
            $server->cancel();
            [$read] = $server->getSockets();

            Assert::same($read, []);
        } finally {
            \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function rejectsUnknownProtocol(): never
    {
        Expect::exception(\RuntimeException::class)->withMessage('Unknown protocol `nope`.');

        Server::init('nope', '127.0.0.1', 1);
    }

    #[Test]
    public function dropsClientWhosePeerClosed(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERY_VERBOSE);
        $clients = [];
        [$server, $port] = $this->listen(static function (Client $client) use (&$clients): void {
            $clients[] = $client;
        }, new Logger($output));
        $remote = $this->connect($port);

        try {
            \usleep(50_000);
            $server->process();
            Assert::count($clients, 1);

            \socket_close($remote);
            $remote = null;
            \usleep(50_000);
            $server->wake([$clients[0]->getSocket()]);
            $server->process();

            [$read, $write] = $server->getSockets();
            Assert::count($read, 1);
            Assert::same($write, []);
            $log = $output->fetch();
            Assert::string($log)->contains('Client 1 disconnected');
            Assert::string($log)->notContains('Client 1 fiber.');
        } finally {
            $remote === null or \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function stopsOnceCancelledClientsDisconnect(): never
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERY_VERBOSE);
        [$server, $port] = $this->listen(logger: new Logger($output));
        $remote = $this->connect($port);
        \usleep(50_000);
        $server->process();

        $server->cancel();

        Expect::exception(ServerStopped::class);
        try {
            $server->process();
        } finally {
            Assert::string($output->fetch())->contains('Client 1 disconnected');
            \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function dropsClientRejectedByInflector(): void
    {
        [$server, $port] = $this->listen(static function (): never {
            throw new \RuntimeException('Rejected.');
        });
        $remote = $this->connect($port);

        try {
            \usleep(50_000);
            $server->process();

            [$read] = $server->getSockets();
            Assert::count($read, 1);
        } finally {
            \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function acceptsTheRestOfManyConnectionsOnNextProcess(): void
    {
        $accepted = 0;
        [$server, $port] = $this->listen(static function () use (&$accepted): void {
            ++$accepted;
        });
        $remotes = [];

        try {
            for ($i = 0; $i < 40; ++$i) {
                $remotes[] = $this->connect($port);
            }
            \usleep(50_000);

            $server->process();
            Assert::same($accepted, 32);

            // The accept period is an hour: only the limit makes the server accept again
            $server->process();
            Assert::same($accepted, 40);
        } finally {
            foreach ($remotes as $remote) {
                \socket_close($remote);
            }
            $server->destroy();
        }
    }

    #[Test]
    #[DataSet(['::1'], 'bare')]
    #[DataSet(['[::1]'], 'bracketed')]
    public function listensOnIpv6Address(string $address): void
    {
        $output = new BufferedOutput();
        $accepted = 0;
        [$server, $port] = $this->listen(static function () use (&$accepted): void {
            ++$accepted;
        }, new Logger($output), $address);
        $remote = $this->connect($port, '::1');

        try {
            \usleep(50_000);
            $server->process();

            Assert::same($accepted, 1);
            Assert::string($output->fetch())->contains("Server started on [::1]:$port");
        } finally {
            \socket_close($remote);
            $server->destroy();
        }
    }

    #[Test]
    public function acceptsIpv4ClientsOnIpv6AnyAddress(): void
    {
        $accepted = 0;
        [$server, $port] = $this->listen(static function () use (&$accepted): void {
            ++$accepted;
        }, address: '::');
        $remote = $this->connect($port);

        try {
            \usleep(50_000);
            $server->process();

            Assert::same($accepted, 1);
        } finally {
            \socket_close($remote);
            $server->destroy();
        }
    }

    /**
     * The server closes a connection first, which leaves it in TIME_WAIT on the server's side.
     */
    #[Test]
    public function listensAgainOnThePortOfAConnectionItClosed(): void
    {
        \in_array(\PHP_OS_FAMILY, ['Linux', 'Windows'], true)
            or throw new SkipTest('The TIME_WAIT of a closed connection holds the port here.');
        $clients = [];
        [$server, $port] = $this->listen(static function (Client $client) use (&$clients): void {
            $clients[] = $client;
        });
        $remote = $this->connect($port);
        \usleep(50_000);
        $server->process();
        Assert::count($clients, 1);
        $server->destroy();
        // Takes the server's FIN, so the server's side goes on to TIME_WAIT
        \socket_set_option($remote, \SOL_SOCKET, \SO_RCVTIMEO, ['sec' => 1, 'usec' => 0]);
        @\socket_read($remote, 1);
        \socket_close($remote);

        $again = Server::init('tcp', '127.0.0.1', $port, acceptPeriod: 3600.0);

        $again->destroy();
    }

    #[Test]
    public function aFailedBindNamesTheReason(): never
    {
        [$server, $port] = $this->listen();

        Expect::exception(\RuntimeException::class)->withMessageContaining('Socket bind failed: ');
        try {
            Server::init('tcp', '127.0.0.1', $port);
        } finally {
            $server->destroy();
        }
    }

    #[Test]
    public function hasNoSocketsWhenDestroyed(): void
    {
        [$server] = $this->listen();

        $server->destroy();

        Assert::same($server->getSockets(), [[], []]);
    }

    /**
     * @param null|\Closure(Client, int): mixed $inflector
     * @param non-empty-string $address
     *
     * @return array{Server, int<1, 65535>}
     */
    private function listen(
        ?\Closure $inflector = null,
        Logger $logger = new Logger(),
        string $address = '127.0.0.1',
    ): array {
        $ipv6 = \str_contains($address, ':');
        $probe = @\socket_create($ipv6 ? \AF_INET6 : \AF_INET, \SOCK_STREAM, \SOL_TCP);
        if ($probe === false || !@\socket_bind($probe, $ipv6 ? '::1' : '127.0.0.1', 0)) {
            $probe === false or \socket_close($probe);
            throw new SkipTest(\sprintf('Loopback for `%s` is unavailable.', $address));
        }
        \socket_getsockname($probe, $probeAddress, $port);
        \socket_close($probe);
        \assert($port > 0 && $port < 65536);

        return [
            Server::init('tcp', $address, $port, acceptPeriod: 3600.0, clientInflector: $inflector, logger: $logger),
            $port,
        ];
    }

    private function connect(int $port, string $host = '127.0.0.1'): \Socket
    {
        $socket = \socket_create(\str_contains($host, ':') ? \AF_INET6 : \AF_INET, \SOCK_STREAM, \SOL_TCP);
        \socket_connect($socket, $host, $port);

        return $socket;
    }
}
