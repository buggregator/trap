<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server;

use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Config\App;
use Buggregator\Trap\Server\Config\SocketServer;
use Buggregator\Trap\Server\Event\EventCollector;
use Buggregator\Trap\Server\Event\EventConsumers;
use Buggregator\Trap\Server\Event\InterimSnapshot;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Http\ProvidesHttpMiddlewares;
use Buggregator\Trap\Server\Proto\Buffer;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Server\Sender\ServesHttp;
use Buggregator\Trap\Server\Service\FilesObserver\ProvidesFileObservers;
use Buggregator\Trap\Server\Socket\Client;
use Buggregator\Trap\Server\Socket\Server;
use Buggregator\Trap\Server\Socket\SocketStream;
use Buggregator\Trap\Server\Socket\Tls\Context;
use Buggregator\Trap\Server\Traffic\Inspector;
use Buggregator\Trap\Support\Activity;
use Buggregator\Trap\Support\LoopPacer;
use Buggregator\Trap\Support\MemoryLimit;
use Buggregator\Trap\Support\Timer;
use Internal\Container\Container;
use Internal\Destroy\Destroyable;

/**
 * @internal
 */
final class Application implements Processable, Cancellable, Destroyable
{
    /** @var Processable[] */
    private array $processors = [];

    /** @var Server[] */
    private array $servers = [];

    /** @var \Fiber[] Any tasks in fibers */
    private array $fibers = [];

    /** @var array<int, \Fiber> The fibers of {@see self::$fibers} that run a {@see Sender::send()}, by object ID */
    private array $sending = [];

    private readonly Buffer $buffer;
    private bool $cancelled = false;
    private readonly Logger $logger;

    /** Null when no sender consumes events: then frames are not mapped at all. */
    private readonly ?EventCollector $collector;

    private readonly Lifelines $lifelines;

    /**
     * @param SocketServer[] $map
     * @param Sender[] $senders
     * @param Context|null $tls The listened ports accept TLS next to plain traffic when set.
     */
    public function __construct(
        private readonly Container $container,
        array $map = [],
        private array $senders = [],
        private readonly ?Context $tls = null,
    ) {
        $this->logger = $this->container->get(Logger::class);
        $this->lifelines = $this->container->get(Lifelines::class);
        $this->buffer = new Buffer(bufferSize: 10485760, timer: 0.1);
        $this->container->set($this->buffer);

        $consumesEvents = false;
        foreach ($this->senders as $sender) {
            $sender instanceof Processable and $this->processors[] = $sender;
            $sender instanceof Sender\ConsumesEvents and $consumesEvents = true;
        }

        // Here, not at the first frame: a conflict of the modules' event mappers fails the startup
        $this->collector = $consumesEvents ? $this->container->get(EventCollector::class) : null;
        $consumesEvents and $this->processors[] = $this->container->get(Telemetry\TelemetryStore::class);
        $this->container->set(new EventConsumers($consumesEvents));

        $maxBodySize = $this->maxBodySize($this->container->get(App::class)->httpMaxBodySize);
        $modules = $this->container->get(Modules::class);
        $everyPort = $this->everyPortMiddlewares();
        $middlewares = [
            $this->container->get(Middleware\Resources::class),
            ...$this->httpMiddlewares($modules),
        ];

        $inspector = $container->make(Inspector::class, [
            'dispatchers' => $this->dispatchers(
                $modules,
                new Traffic\Dispatcher\Http([...$everyPort, ...$middlewares], maxBodySize: $maxBodySize, logger: $this->logger),
            ),
        ]);
        $this->processors[] = $inspector;

        $map = $this->withSenderPorts($map);
        $sharedPorts = $this->configureHttpEndpoints($map, $modules, $middlewares, $everyPort, $maxBodySize);

        $this->configureFileObserver($modules);

        foreach ($map as $config) {
            $this->prepareServerFiber(
                $config,
                $config->protocol === 'tcp' ? $sharedPorts[$config->port] ?? $inspector : $inspector,
                $this->logger,
            );
        }
    }

    public function run(): void
    {
        /** @var App $config */
        $config = $this->container->get(App::class);
        $sleep = \max(50, $config->mainLoopInterval);
        $gc = $config->gcInterval > 0 ? new Timer($config->gcInterval) : null;
        $gc === null or \gc_disable();
        $pacer = new LoopPacer($sleep);

        while (($stop = $this->lifelines->stopReason()) === null) {
            $this->process($this->senders);
            if ($gc?->isReady()) {
                \gc_collect_cycles();
                $gc->reset();
            }
            $ready = $pacer->pause(Activity::take(), $this->sockets(...));
            if ($ready !== []) {
                foreach ($this->servers as $server) {
                    $server->wake($ready);
                }
            }
        }

        $this->logger->print($stop);
        $this->flush();
        $this->destroy();
    }

    /**
     * @param Sender[] $senders
     */
    #[\Override]
    public function process(array $senders = []): void
    {
        foreach ($this->processors as $server) {
            $server->process();
        }

        // Process buffer
        if ($this->buffer->isReady()) {
            $this->sendBuffer($senders);
        }

        foreach ($this->fibers as $key => $fiber) {
            try {
                $fiber->isStarted() ? $fiber->resume() : $fiber->start();

                if ($fiber->isTerminated()) {
                    unset($this->fibers[$key], $this->sending[\spl_object_id($fiber)]);
                }
            } catch (\Throwable $e) {
                $this->logger->exception($e);
                unset($this->fibers[$key], $this->sending[\spl_object_id($fiber)]);
            }
        }
    }

    #[\Override]
    public function destroy(): void
    {
        foreach ([...$this->servers, ...$this->processors] as $instance) {
            if ($instance instanceof Destroyable) {
                $instance->destroy();
            }
        }

        $this->servers = [];
        $this->processors = [];
        $this->fibers = [];
        $this->sending = [];
    }

    #[\Override]
    public function cancel(): void
    {
        $this->cancelled = true;
        // The servers close the lifelines too: the stop is the cancel's, not of a process gone
        $this->lifelines->cancel();
        $this->fibers[] = new \Fiber(
            function (): void {
                foreach ($this->servers as $server) {
                    $server->cancel();
                }
            },
        );
        foreach ($this->processors as $processor) {
            if ($processor instanceof Cancellable) {
                $processor->cancel();
            }
        }
    }

    private function prepareServerFiber(SocketServer $config, Inspector $inspector, Logger $logger): \Fiber
    {
        return $this->fibers[] = new \Fiber(function () use ($config, $inspector, $logger): void {
            $reported = false;
            do {
                try {
                    $this->processors[] = $this->servers[$config->port] = $this->createServer($config, $inspector);
                    return;
                } catch (\Throwable $e) {
                    $reported
                        ? $logger->error("Can't create TCP socket on port %d: %s", $config->port, $e->getMessage())
                        : $logger->warning(
                            "Can't listen on port %d: %s. Retrying every second.",
                            $config->port,
                            \rtrim($e->getMessage(), '.'),
                        );
                    $reported = true;
                    (new Timer(1.0))->wait();
                }
            } while (!$this->cancelled);
        });
    }

    /**
     * Adds the ports of the senders that listen on one, see {@see Sender\ListensTcp}.
     *
     * @param SocketServer[] $map
     *
     * @return SocketServer[]
     */
    private function withSenderPorts(array $map): array
    {
        $host = $this->container->get(Config\TcpPorts::class)->host;
        foreach ($this->senders as $sender) {
            if (!$sender instanceof Sender\ListensTcp) {
                continue;
            }
            $server = $sender->tcpServer($host);
            $known = \array_filter($map, static fn(SocketServer $s): bool => $s->protocol === 'tcp' && $s->port === $server->port);
            $known === [] and $map[] = $server;
        }

        return $map;
    }

    /**
     * Listens on the HTTP endpoints of the senders. Endpoints on one port are merged, see {@see ServesHttp}.
     *
     * @param SocketServer[] $map
     * @param list<Middleware> $middlewares
     * @param list<Middleware> $everyPort The middlewares of the endpoints without a port, see {@see Sender\HttpEndpoint}.
     *
     * @return array<int, Inspector> Inspectors for the listened TCP ports that an endpoint shares, by port.
     */
    private function configureHttpEndpoints(
        array $map,
        Modules $modules,
        array $middlewares,
        array $everyPort,
        int $maxBodySize,
    ): array {
        $tcpPorts = \array_map(
            static fn(SocketServer $item): ?int => $item->protocol === 'tcp' ? $item->port : null,
            $map,
        );
        $tcpHosts = [];
        foreach ($map as $server) {
            $server->protocol === 'tcp' and $tcpHosts[$server->port] = $server->host;
        }

        $shared = [];
        /** @var array<int, non-empty-string> $hosts The host each endpoint port listens on */
        $hosts = [];
        foreach ($this->httpEndpoints($tcpPorts) as $port => $endpoint) {
            if (\in_array($port, $tcpPorts, true)) {
                $hosts[$port] = $tcpHosts[$port] ?? Sender\HttpEndpoint::DEFAULT_HOST;
                $this->processors[] = $shared[$port] = $this->container->make(Inspector::class, [
                    'dispatchers' => $this->dispatchers(
                        $modules,
                        new Traffic\Dispatcher\Http(
                            [...$everyPort, ...$endpoint->middlewares, ...$middlewares],
                            $endpoint->handlers,
                            maxBodySize: $maxBodySize,
                            logger: $this->logger,
                        ),
                    ),
                ]);
                continue;
            }

            $inspector = $this->container->make(Inspector::class, [
                'dispatchers' => [
                    new Traffic\Dispatcher\Http(
                        [...$everyPort, ...$endpoint->middlewares],
                        $endpoint->handlers,
                        silentMode: true,
                        maxBodySize: $maxBodySize,
                        logger: $this->logger,
                    ),
                ],
            ]);
            $this->processors[] = $inspector;
            $hosts[$port] = $endpoint->host ?? Sender\HttpEndpoint::DEFAULT_HOST;
            $this->prepareServerFiber(
                new SocketServer(
                    port: $port,
                    host: $hosts[$port],
                ),
                $inspector,
                $this->logger,
            );
        }

        foreach ($this->senders as $sender) {
            if (!$sender instanceof Sender\ObservesHttpHost) {
                continue;
            }

            $port = $sender->httpEndpoint()->port;
            $listened = $port === null
                ? \array_unique([...\array_values($tcpHosts), ...\array_values($hosts)])
                : [$hosts[$port] ?? Sender\HttpEndpoint::DEFAULT_HOST];
            foreach ($listened as $host) {
                $sender->listensOn($host);
            }
        }

        return $shared;
    }

    /**
     * Merges the HTTP endpoints of the senders by port, see {@see ServesHttp}.
     *
     * @param array<array-key, int|null> $tcpPorts
     *
     * @return array<int<1, 65535>, Sender\HttpEndpoint> By port.
     */
    private function httpEndpoints(array $tcpPorts): array
    {
        /** @var array<int<1, 65535>, Sender\HttpEndpoint> $endpoints */
        $endpoints = [];
        /** @var array<int, class-string> $owners Who gave the host of each port */
        $owners = [];
        foreach ($this->senders as $sender) {
            if (!$sender instanceof ServesHttp) {
                continue;
            }

            $endpoint = $sender->httpEndpoint();
            $port = $endpoint->port;
            if ($port === null) {
                continue;
            }

            $merged = $endpoints[$port] ?? null;
            if ($merged?->host === null) {
                $endpoint->host === null or $owners[$port] = $sender::class;
            } elseif ($endpoint->host !== null && $endpoint->host !== $merged->host) {
                // A TCP port listens on the TCP host whatever the endpoints take
                \in_array($port, $tcpPorts, true) or throw new \LogicException(\sprintf(
                    'HTTP endpoints on port %d take different hosts: `%s` of %s and `%s` of %s.',
                    $port,
                    $merged->host,
                    $owners[$port] ?? '',
                    $endpoint->host,
                    $sender::class,
                ));
            }

            $endpoints[$port] = $merged === null ? $endpoint : new Sender\HttpEndpoint(
                port: $port,
                host: $merged->host ?? $endpoint->host,
                middlewares: [...$merged->middlewares, ...$endpoint->middlewares],
                handlers: [...$merged->handlers, ...$endpoint->handlers],
            );
        }

        return $endpoints;
    }

    /**
     * The middlewares of the senders' endpoints without a port, for every port, see {@see Sender\HttpEndpoint}.
     *
     * @return list<Middleware>
     */
    private function everyPortMiddlewares(): array
    {
        $middlewares = [];
        foreach ($this->senders as $sender) {
            if (!$sender instanceof ServesHttp) {
                continue;
            }

            $endpoint = $sender->httpEndpoint();
            $endpoint->port === null and $middlewares = [...$middlewares, ...$endpoint->middlewares];
        }

        return $middlewares;
    }

    /**
     * @return array{list<\Socket>, list<\Socket>} Sockets to wait for reading and for writing.
     */
    private function sockets(): array
    {
        $read = $write = [];
        foreach ($this->servers as $server) {
            [$serverRead, $serverWrite] = $server->getSockets();
            $read = [...$read, ...$serverRead];
            $write = [...$write, ...$serverWrite];
        }

        return [$read, $write];
    }

    /**
     * Lets what came just before the end reach the senders: the connections closed with the lifeline take a few
     * passes of the loop to become frames. Then the loop runs on while a sender still sends or delivers, about a
     * second: a sender may block it longer, as the remote one connecting to a host that does not answer.
     */
    private function flush(): void
    {
        $grace = \microtime(true) + 0.1;
        while (\microtime(true) < $grace) {
            $this->process($this->senders);
            \usleep(1_000);
        }
        $this->buffer->isEmpty() or $this->sendBuffer($this->senders);

        $deadline = \microtime(true) + 1.0;
        while (($this->sending !== [] || $this->delivering()) && \microtime(true) < $deadline) {
            $this->process($this->senders);
            \usleep(1_000);
        }
    }

    private function delivering(): bool
    {
        foreach ($this->senders as $sender) {
            if ($sender instanceof Sender\DeliversLater && $sender->isDelivering()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Sender[] $senders
     */
    private function sendBuffer(array $senders = []): void
    {
        $data = $this->buffer->getAndClean();

        // Out of a fiber, as nothing in mapping suspends: the events are stored before the senders get the frames
        $this->collector?->collect($data);

        $sent = \array_values(\array_filter(
            $data,
            static fn(Frame $frame): bool => !$frame instanceof InterimSnapshot,
        ));
        // Only interim snapshots: nothing to send, as a file sender would write an empty file
        if ($sent === [] && $data !== []) {
            return;
        }
        $data = $sent;
        foreach ($senders as $sender) {
            $fiber = new \Fiber(static fn() => $sender->send($data));
            $this->fibers[] = $this->sending[\spl_object_id($fiber)] = $fiber;
        }
    }

    private function createServer(SocketServer $config, Inspector $inspector): Server
    {
        $logger = $this->logger;
        $clientInflector = static function (Client $client, int $id) use ($inspector, $logger): Client {
            $logger->debug('Client %d connected', $id);
            $inspector->addStream(SocketStream::create($client, $id));
            return $client;
        };

        return Server::init(
            $config->protocol,
            $config->host,
            $config->port,
            payloadSize: 524_288,
            clientInflector: $clientInflector,
            logger: $this->logger,
            tls: $this->tls,
        );
    }

    /**
     * The core HTTP dispatcher goes before the modules' ones: the first dispatcher to recognize a stream
     * takes it, and no module protocol can be taken for HTTP. {@see Traffic\Dispatcher\Binary} is the
     * inspector's own fallback.
     *
     * @return list<Traffic\Dispatcher>
     */
    private function dispatchers(Modules $modules, Traffic\Dispatcher\Http $http): array
    {
        $dispatchers = [$http];
        $this->lifelines->enabled() and $dispatchers[] = $this->container->make(Traffic\Dispatcher\Lifeline::class);
        foreach ($modules->implementing(Traffic\ProvidesDispatchers::class) as $module) {
            foreach ($module->dispatchers() as $class) {
                $dispatchers[] = $this->container->make($class);
            }
        }

        return $dispatchers;
    }

    /**
     * @return list<Middleware>
     */
    private function httpMiddlewares(Modules $modules): array
    {
        $middlewares = [];
        foreach ($modules->implementing(ProvidesHttpMiddlewares::class) as $module) {
            foreach ($module->httpMiddlewares() as $class) {
                $middlewares[] = $this->container->get($class);
            }
        }

        return $middlewares;
    }

    /**
     * @param string $value {@see App::$httpMaxBodySize}
     *
     * @return int<1, max>
     */
    private function maxBodySize(string $value): int
    {
        try {
            $bytes = MemoryLimit::parse($value);
        } catch (\InvalidArgumentException) {
            $bytes = null;
        }

        // `-1` parses to null, as no memory limit: here it is no size either
        if ($bytes !== null) {
            return $bytes;
        }

        $this->logger->warning(
            'TRAP_HTTP_MAX_BODY_SIZE, or its former name TRAP_HTTP_MAX_INFLATED_SIZE, `%s` is not a size, as `128M`:'
            . ' the default %d bytes are used.',
            $value,
            Traffic\Parser\Http::MAX_BODY_SIZE,
        );

        return Traffic\Parser\Http::MAX_BODY_SIZE;
    }

    private function configureFileObserver(Modules $modules): void
    {
        $configs = [];
        foreach ($modules->implementing(ProvidesFileObservers::class) as $module) {
            foreach ($module->fileObserverConfigs() as $class) {
                $configs[] = $this->container->get($class);
            }
        }

        $this->processors[] = $this->container->make(Service\FilesObserver::class, ['configs' => $configs]);
    }
}
