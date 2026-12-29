<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server;

use Buggregator\Trap\Module\Csp\Http\CspTrap;
use Buggregator\Trap\Module\Csp\Module as CspModule;
use Buggregator\Trap\Module\HttpDump\Module as HttpDumpModule;
use Buggregator\Trap\Module\Profiler\Frame as ProfilerFrame;
use Buggregator\Trap\Module\Profiler\Frame\Payload;
use Buggregator\Trap\Module\Profiler\Frame\Type;
use Buggregator\Trap\Module\Profiler\InterimFrame;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileBuilder;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Server\Application;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Bootstrap;
use Buggregator\Trap\Server\Config\Lifeline as LifelineConfig;
use Buggregator\Trap\Server\Config\SocketServer;
use Buggregator\Trap\Server\Handler\Http\Handler\MiddlewareHandler;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Http\Middleware\Resources;
use Buggregator\Trap\Server\Handler\Http\Middleware\UndecodedBodyGuard;
use Buggregator\Trap\Server\Handler\Http\RequestHandler;
use Buggregator\Trap\Server\Lifelines;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Buffer;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Server\Sender;
use Buggregator\Trap\Server\Sender\HttpEndpoint;
use Buggregator\Trap\Server\Sender\ObservesHttpHost;
use Buggregator\Trap\Server\Sender\ServesHttp;
use Buggregator\Trap\Server\Traffic;
use Buggregator\Trap\Server\Traffic\Dispatcher\Http;
use Buggregator\Trap\Server\Traffic\Inspector;
use Buggregator\Trap\Server\Traffic\Parser;
use Buggregator\Trap\Server\Traffic\StreamClient;
use Buggregator\Trap\Support\StreamHelper;
use Buggregator\Trap\Tests\Unit\Module\Frontend\Stub\TakingHttpUi;
use Buggregator\Trap\Tests\Unit\Server\Event\Stub\EventSender;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Assert\Api\ExpectedException;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Application::class)]
#[Covers(InterimFrame::class)]
final class ApplicationTest
{
    private BufferedOutput $output;

    #[DataSet(['1024', 1024], 'bytes')]
    #[DataSet(['2k', 2048], 'lower case K')]
    #[DataSet(['3M', 3 * 1024 * 1024], 'M')]
    #[DataSet([' 1G ', 1024 * 1024 * 1024], 'G with spaces')]
    public function testEveryHttpDispatcherTakesTheConfiguredBodyLimit(string $env, int $bytes): void
    {
        $limits = $this->bodyLimits(['TRAP_HTTP_MAX_BODY_SIZE' => $env]);

        // The core dispatcher, an endpoint sharing a TCP port, and an endpoint on its own port
        Assert::same($limits, [$bytes, $bytes, $bytes]);
        Assert::same($this->output->fetch(), '');
    }

    public function testFormerBodyLimitVariableStillWorks(): void
    {
        Assert::same($this->bodyLimits(['TRAP_HTTP_MAX_INFLATED_SIZE' => '1M']), [1 << 20, 1 << 20, 1 << 20]);
    }

    public function testBodyLimitVariableWinsOverItsFormerName(): void
    {
        $limits = $this->bodyLimits(['TRAP_HTTP_MAX_BODY_SIZE' => '2M', 'TRAP_HTTP_MAX_INFLATED_SIZE' => '1M']);

        Assert::same($limits, [2 << 20, 2 << 20, 2 << 20]);
    }

    #[DataSet(['67_108_864'], 'underscores')]
    #[DataSet(['64MB'], 'unit suffix')]
    #[DataSet(['lots'], 'garbage')]
    #[DataSet(['0'], 'zero')]
    #[DataSet(['-1'], 'minus one')]
    #[DataSet([''], 'empty')]
    public function testInvalidBodyLimitFallsBackToDefaultWithWarning(string $env): void
    {
        $default = Parser\Http::MAX_BODY_SIZE;

        Assert::same($this->bodyLimits(['TRAP_HTTP_MAX_BODY_SIZE' => $env]), [$default, $default, $default]);
        Assert::string($this->output->fetch())->contains(
            "TRAP_HTTP_MAX_BODY_SIZE, or its former name TRAP_HTTP_MAX_INFLATED_SIZE, `$env` is not a size",
        );
    }

    public function testEndpointsOnOwnPortAreMergedInSenderOrder(): void
    {
        [$first, $second] = [self::middleware(), self::middleware()];
        [$firstHandler, $secondHandler] = [self::handler(), self::handler()];

        $app = $this->application([], [
            self::endpointSender(9999, middlewares: [$first], handlers: [$firstHandler]),
            self::endpointSender(9999, middlewares: [$second], handlers: [$secondHandler]),
        ]);
        $pipelines = self::httpPipelines($app);
        $app->destroy();

        // The core inspector, then the single one of the endpoint port
        Assert::count($pipelines, 2);
        Assert::same($pipelines[1], [[$firstHandler, $secondHandler], [$first, $second]]);
    }

    public function testEndpointsOnTcpPortAreMergedWhateverTheirHosts(): void
    {
        [$first, $second] = [self::middleware(), self::middleware()];

        $app = $this->application([new SocketServer(port: 9912)], [
            self::endpointSender(9912, '127.0.0.1', [$first]),
            self::endpointSender(9912, '0.0.0.0', [$second]),
        ]);
        $pipelines = self::httpPipelines($app);
        $app->destroy();

        Assert::count($pipelines, 2);
        Assert::same(\array_slice($pipelines[1][1], 0, 2), [$first, $second]);
    }

    public function testEndpointsOnOwnPortWithDifferentHostsFail(): never
    {
        Expect::exception(\LogicException::class)
            ->withMessageContaining('HTTP endpoints on port 9999 take different hosts: `127.0.0.1` of ');

        $this->application([], [
            self::endpointSender(9999, '127.0.0.1'),
            self::endpointSender(9999, null),
            self::endpointSender(9999, '0.0.0.0'),
        ]);
    }

    #[DataSet([null, '0.0.0.0'], 'unset first')]
    #[DataSet(['0.0.0.0', null], 'unset last')]
    #[DataSet([null, null], 'both unset')]
    public function testEndpointWithoutHostTakesTheHostOfThePort(?string $first, ?string $second): void
    {
        $app = $this->application([], [
            self::endpointSender(9999, $first),
            self::endpointSender(9999, null),
            self::endpointSender(9999, $second),
        ]);

        $endpoints = (new \ReflectionMethod($app, 'httpEndpoints'))->invoke($app, []);
        $app->destroy();

        Assert::same($endpoints[9999]->host, $first ?? $second);
    }

    #[DataSet([9912, null, '0.0.0.0'], 'TCP port: the TCP host')]
    #[DataSet([9912, '127.0.0.1', '0.0.0.0'], 'TCP port: the TCP host over its own')]
    #[DataSet([9999, null, '192.168.1.10'], 'own port: the host of the other endpoint')]
    public function testObservingSenderLearnsTheHostItsPortListensOn(int $port, ?string $host, string $expected): void
    {
        $observer = self::observingSender($port, $host);

        $app = $this->application(
            [new SocketServer(port: 9912, host: '0.0.0.0')],
            [$observer, self::endpointSender(9999, '192.168.1.10')],
        );
        $app->destroy();

        Assert::same($observer->hosts, [$expected]);
    }

    public function testObservingSenderAloneOnItsPortLearnsTheDefaultHost(): void
    {
        $observer = self::observingSender(9999, null);

        $this->application([], [$observer])->destroy();

        Assert::same($observer->hosts, ['127.0.0.1']);
    }

    /**
     * Its middlewares go first on every port, and no port is listened on for it.
     */
    public function testEndpointWithoutPortServesEveryPort(): void
    {
        [$first, $second, $shared, $own] = [self::middleware(), self::middleware(), self::middleware(), self::middleware()];

        $app = $this->application([new SocketServer(port: 9912)], [
            self::plainSender(),
            self::endpointSender(9912, middlewares: [$shared]),
            self::endpointSender(null, '0.0.0.0', [$first], [self::handler()]),
            self::endpointSender(9999, middlewares: [$own]),
            self::endpointSender(null, null, [$second]),
        ], modules: [CspModule::class]);
        $pipelines = self::httpPipelines($app);
        $app->destroy();

        // The core inspector, then those of the TCP port and of the endpoint port
        Assert::count($pipelines, 3);
        Assert::same(\array_slice($pipelines[0][1], 0, 2), [$first, $second]);
        Assert::instanceOf($pipelines[0][1][2], Resources::class);
        Assert::instanceOf($pipelines[0][1][3], CspTrap::class);
        Assert::count($pipelines[0][1], 4);
        Assert::same($pipelines[1][0], []);
        Assert::same(\array_slice($pipelines[1][1], 0, 3), [$first, $second, $shared]);
        Assert::instanceOf($pipelines[1][1][3], Resources::class);
        Assert::instanceOf($pipelines[1][1][4], CspTrap::class);
        Assert::count($pipelines[1][1], 5);
        Assert::same($pipelines[2], [[], [$first, $second, $own]]);
    }

    public function testEndpointOnOwnPortIsListenedOn(): void
    {
        $app = $this->application([], [self::endpointSender(9999)]);
        $fibers = self::read($app, 'fibers');
        $app->destroy();

        Assert::count($fibers, 1);
    }

    public function testObservingSenderWithoutPortLearnsEveryHost(): void
    {
        $observer = self::observingSender(null, null);

        $app = $this->application(
            [
                new SocketServer(port: 9912, host: '0.0.0.0'),
                new SocketServer(port: 9913, host: '0.0.0.0'),
                new SocketServer(port: 9914, host: '10.0.0.1'),
            ],
            [
                self::endpointSender(9999, '192.168.1.10'),
                self::endpointSender(9998, '192.168.1.11'),
                self::endpointSender(9912, '127.0.0.1'),
                $observer,
            ],
        );
        $app->destroy();

        Assert::same(\array_values($observer->hosts), ['0.0.0.0', '10.0.0.1', '192.168.1.10', '192.168.1.11']);
    }

    public function testSendersGetNoInterimSnapshot(): void
    {
        $sender = new class implements Sender {
            /** @var list<Frame> */
            public array $frames = [];

            public function send(iterable $frames): void
            {
                foreach ($frames as $frame) {
                    $this->frames[] = $frame;
                }
            }
        };
        $app = $this->application([], [$sender]);
        $built = (new ProfileBuilder())->phpspy("0 a /x:1\n\n");
        $profile = static fn(): Profile => $built;
        $final = new ProfilerFrame(Payload::new(Type::Phpspy, $profile));
        $buffer = self::read($app, 'buffer');
        \assert($buffer instanceof Buffer);
        $buffer->addFrame(new InterimFrame(Payload::new(Type::Phpspy, $profile)));
        $buffer->addFrame($final);

        (new \ReflectionMethod($app, 'sendBuffer'))->invoke($app, [$sender]);
        foreach (self::read($app, 'fibers') as $fiber) {
            $fiber->start();
        }
        $app->destroy();

        Assert::same($sender->frames, [$final]);
    }

    /**
     * A file sender would write an empty file on every update of a growing profile.
     */
    public function testSendersAreNotCalledForInterimSnapshotsAlone(): void
    {
        $app = $this->application([], []);
        $built = (new ProfileBuilder())->phpspy("0 a /x:1\n\n");
        $buffer = self::read($app, 'buffer');
        \assert($buffer instanceof Buffer);
        $buffer->addFrame(new InterimFrame(Payload::new(Type::Phpspy, static fn(): Profile => $built)));
        $fibers = \count(self::read($app, 'fibers'));

        (new \ReflectionMethod($app, 'sendBuffer'))->invoke($app, [new EventSender()]);
        $after = \count(self::read($app, 'fibers'));
        $app->destroy();

        Assert::same($after, $fibers);
    }

    public function testEventMapperConflictFailsAtStartup(): never
    {
        // The container wraps the exception of each object it fails to create
        Expect::exception(\RuntimeException::class)
            ->withMessageContaining('EventCollector')
            ->withPrevious(\RuntimeException::class, static fn(ExpectedException $mapper) => $mapper
                ->withMessageContaining('FrameMapper')
                ->withPrevious(\LogicException::class, static fn(ExpectedException $conflict) => $conflict
                    ->withMessageContaining('is already given by')));

        $this->application([], [new EventSender()], modules: [HttpDumpModule::class, TakingHttpUi::class]);
    }

    public function testEveryInspectorTakesLifelinesOnlyWithTheToken(): void
    {
        $map = [new SocketServer(port: 9912)];
        $senders = [self::endpointSender(9912), self::endpointSender(9999)];

        $with = $this->application($map, $senders, ['TRAP_LIFELINE' => 'f00d']);
        $without = $this->application($map, $senders);

        // The core inspector and the one of the endpoint sharing the TCP port; the endpoint on its own port takes HTTP
        Assert::same(self::lifelineDispatchers($with), 2);
        Assert::same(self::lifelineDispatchers($without), 0);
        $with->destroy();
        $without->destroy();
    }

    /**
     * Every protocol of the modules is asked before or beside the lifeline: none may take its line.
     */
    #[DataSet([0.0], 'at once')]
    #[DataSet([5.0], 'after a silence')]
    public function testNoOtherDispatcherTakesTheLifelineLine(float $silence): void
    {
        $container = Bootstrap::init()->withConfig(environment: ['TRAP_LIFELINE' => 'f00d'])->finish();
        $container->set(new Logger(new BufferedOutput()));
        $app = new Application($container);

        $taken = [];
        foreach (self::read(self::read($app, 'processors')[0], 'dispatchers') as $dispatcher) {
            \assert($dispatcher instanceof Traffic\Dispatcher);
            $dispatcher->detect("TRAP-LIFELINE/1 f00d\n", $silence) === true and $taken[] = $dispatcher::class;
        }
        $app->destroy();

        Assert::same($taken, [Traffic\Dispatcher\Lifeline::class]);
    }

    public function testRunStopsOnceTheLastLifelineCloses(): void
    {
        $app = $this->application([], [], ['TRAP_LIFELINE' => 'f00d']);
        $lifelines = self::read($app, 'lifelines');
        \assert($lifelines instanceof Lifelines);
        $lifelines->hold();
        $lifelines->release();

        $app->run();

        Assert::same($this->output->fetch(), "The process that started Trap is gone: stopping.\n");
        Assert::same(self::read($app, 'processors'), []);
    }

    /**
     * A dump sent just before the suite died is buffered, not yet sent, when the lifeline closes.
     */
    public function testRunHandsTheBufferedFramesToTheSendersWhenItStops(): void
    {
        $sender = new class implements Sender {
            /** @var list<Frame> */
            public array $frames = [];

            public function send(iterable $frames): void
            {
                foreach ($frames as $frame) {
                    $this->frames[] = $frame;
                }
            }
        };
        $app = $this->application([], [$sender], ['TRAP_LIFELINE' => 'f00d']);
        $frame = new Frame\Binary(StreamHelper::createFileStream(), new \DateTimeImmutable());
        $buffer = self::read($app, 'buffer');
        \assert($buffer instanceof Buffer);
        $buffer->addFrame($frame);
        $lifelines = self::read($app, 'lifelines');
        \assert($lifelines instanceof Lifelines);
        $lifelines->hold();
        $lifelines->release();

        $app->run();

        Assert::same($sender->frames, [$frame]);
    }

    /**
     * A server fiber retrying a taken port, as of `--xdebug`, never ends: only the senders are waited for.
     */
    public function testRunStopsWithoutWaitingForOtherFibers(): void
    {
        $app = $this->application([], [], ['TRAP_LIFELINE' => 'f00d']);
        $fibers = new \ReflectionProperty($app, 'fibers');
        $fibers->setValue($app, [new \Fiber(static function (): void {
            while (true) {
                \Fiber::suspend();
            }
        })]);
        $lifelines = self::read($app, 'lifelines');
        \assert($lifelines instanceof Lifelines);
        $lifelines->hold();
        $lifelines->release();
        $start = \microtime(true);

        $app->run();

        Assert::float(\microtime(true) - $start)->lessThan(0.5);
    }

    /**
     * A sender that takes longer than the grace before the end, started before the stop, is run until it finishes.
     */
    public function testRunWaitsForASenderStillSending(): void
    {
        $sender = new class implements Sender {
            public bool $done = false;

            public function send(iterable $frames): void
            {
                $until = \microtime(true) + 0.3;
                while (\microtime(true) < $until) {
                    \Fiber::suspend();
                }
                $this->done = true;
            }
        };
        $app = $this->application([], [$sender], ['TRAP_LIFELINE' => 'f00d']);
        $buffer = self::read($app, 'buffer');
        \assert($buffer instanceof Buffer);
        $buffer->addFrame(new Frame\Binary(StreamHelper::createFileStream(), new \DateTimeImmutable()));
        (new \ReflectionMethod($app, 'sendBuffer'))->invoke($app, [$sender]);
        self::cut($app);

        $app->run();

        Assert::true($sender->done);
    }

    /**
     * A sender that writes to a remote server delivers in its own `process()`, as the loop runs it.
     */
    public function testRunLetsASenderDeliverWhatItQueued(): void
    {
        $sender = new class implements Sender, Sender\DeliversLater {
            /** @var list<Frame> */
            public array $queue = [];

            /** @var list<Frame> */
            public array $delivered = [];

            public function send(iterable $frames): void
            {
                foreach ($frames as $frame) {
                    $this->queue[] = $frame;
                }
            }

            public function process(): void
            {
                $frame = \array_shift($this->queue);
                $frame === null or $this->delivered[] = $frame;
            }

            public function isDelivering(): bool
            {
                return $this->queue !== [];
            }
        };
        $app = $this->application([], [$sender], ['TRAP_LIFELINE' => 'f00d']);
        $frames = [
            new Frame\Binary(StreamHelper::createFileStream(), new \DateTimeImmutable()),
            new Frame\Binary(StreamHelper::createFileStream(), new \DateTimeImmutable()),
        ];
        $buffer = self::read($app, 'buffer');
        \assert($buffer instanceof Buffer);
        $buffer->addFrame($frames[0]);
        $buffer->addFrame($frames[1]);
        self::cut($app);

        $app->run();

        Assert::same($sender->delivered, $frames);
    }

    public function testRunGivesTheSendersASecondAtMost(): void
    {
        $sender = new class implements Sender {
            public function send(iterable $frames): void
            {
                while (true) {
                    \Fiber::suspend();
                }
            }
        };
        $app = $this->application([], [$sender], ['TRAP_LIFELINE' => 'f00d']);
        $buffer = self::read($app, 'buffer');
        \assert($buffer instanceof Buffer);
        $buffer->addFrame(new Frame\Binary(StreamHelper::createFileStream(), new \DateTimeImmutable()));
        self::cut($app);
        $start = \microtime(true);

        $app->run();

        Assert::float(\microtime(true) - $start)->lessThan(1.5);
    }

    public function testCancelLeavesTheStopToItsOwnPath(): void
    {
        $app = $this->application([], [], ['TRAP_LIFELINE' => 'f00d']);
        $lifelines = self::read($app, 'lifelines');
        \assert($lifelines instanceof Lifelines);
        $lifelines->hold();

        $app->cancel();
        $lifelines->release();

        Assert::null($lifelines->stopReason());
        $app->destroy();
    }

    public function testRunStopsWhenNoLifelineCameInTime(): void
    {
        $container = Bootstrap::init()->withConfig(environment: ['TRAP_LIFELINE' => 'f00d'])->finish();
        $output = new BufferedOutput();
        $container->set(new Logger($output));
        $container->set(new Modules($container, []));
        $container->get(LifelineConfig::class)->wait = 0.0;

        (new Application($container))->run();

        Assert::same($output->fetch(), "No lifeline came within 0 s: stopping.\n");
    }

    /**
     * @param list<Middleware> $middlewares
     * @param list<RequestHandler> $handlers
     */
    private static function endpointSender(
        ?int $port,
        ?string $host = '127.0.0.1',
        array $middlewares = [],
        array $handlers = [],
    ): Sender&ServesHttp {
        return new class($port, $host, $middlewares, $handlers) implements Sender, ServesHttp {
            public function __construct(
                private readonly ?int $port,
                private readonly ?string $host,
                private readonly array $middlewares,
                private readonly array $handlers,
            ) {}

            public function send(iterable $frames): void {}

            public function httpEndpoint(): HttpEndpoint
            {
                return new HttpEndpoint($this->port, $this->host, $this->middlewares, $this->handlers);
            }
        };
    }

    private static function plainSender(): Sender
    {
        return new class implements Sender {
            public function send(iterable $frames): void {}
        };
    }

    private static function observingSender(?int $port, ?string $host): ObservesHttpHost&Sender
    {
        return new class($port, $host) implements Sender, ObservesHttpHost {
            /** @var list<string> */
            public array $hosts = [];

            public function __construct(
                private readonly ?int $port,
                private readonly ?string $host,
            ) {}

            public function send(iterable $frames): void {}

            public function httpEndpoint(): HttpEndpoint
            {
                return new HttpEndpoint($this->port, $this->host, [], []);
            }

            public function listensOn(string $host): void
            {
                $this->hosts[] = $host;
            }
        };
    }

    private static function middleware(): Middleware
    {
        return new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                return $next($request);
            }
        };
    }

    private static function handler(): RequestHandler
    {
        return new class implements RequestHandler {
            public function handle(StreamClient $streamClient, ServerRequestInterface $request, callable $next): iterable
            {
                return $next($streamClient, $request);
            }
        };
    }

    private static function read(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }

    /**
     * @return list<array{list<object>, list<object>}> The request handlers before the middleware one
     *         and the middlewares of each HTTP dispatcher of the application.
     */
    private static function httpPipelines(Application $app): array
    {
        $pipelines = [];
        foreach (self::httpDispatchers($app) as $dispatcher) {
            $handlers = self::read(self::read($dispatcher, 'pipeline'), 'middlewares');
            $last = \array_pop($handlers);
            \assert($last instanceof MiddlewareHandler);
            $pipelines[] = [$handlers, \array_map(
                static fn(object $middleware): object => $middleware instanceof UndecodedBodyGuard
                    ? self::read($middleware, 'middleware')
                    : $middleware,
                self::read(self::read($last, 'pipeline'), 'middlewares'),
            )];
        }

        return $pipelines;
    }

    /**
     * @return list<Http>
     */
    private static function httpDispatchers(Application $app): array
    {
        $dispatchers = [];
        foreach (self::read($app, 'processors') as $processor) {
            if (!$processor instanceof Inspector) {
                continue;
            }
            foreach (self::read($processor, 'dispatchers') as $dispatcher) {
                $dispatcher instanceof Http and $dispatchers[] = $dispatcher;
            }
        }

        return $dispatchers;
    }

    /**
     * Closes the one lifeline of the application: its next run stops at once.
     */
    private static function cut(Application $app): void
    {
        $lifelines = self::read($app, 'lifelines');
        \assert($lifelines instanceof Lifelines);
        $lifelines->hold();
        $lifelines->release();
    }

    private static function lifelineDispatchers(Application $app): int
    {
        $count = 0;
        foreach (self::read($app, 'processors') as $processor) {
            if (!$processor instanceof Inspector) {
                continue;
            }
            foreach (self::read($processor, 'dispatchers') as $dispatcher) {
                $dispatcher instanceof Traffic\Dispatcher\Lifeline and ++$count;
            }
        }

        return $count;
    }

    /**
     * @param list<SocketServer> $map
     * @param list<Sender> $senders
     * @param list<class-string> $modules
     */
    private function application(
        array $map,
        array $senders,
        array $environment = [],
        array $modules = [],
    ): Application {
        $container = Bootstrap::init()->withConfig(environment: $environment)->finish();
        $this->output = new BufferedOutput();
        $container->set(new Logger($this->output));
        $container->set(new Modules($container, $modules));

        return new Application($container, $map, $senders);
    }

    /**
     * @param array<non-empty-string, string> $env
     *
     * @return list<int> The limit of each HTTP dispatcher of the application.
     */
    private function bodyLimits(array $env): array
    {
        $app = $this->application(
            [new SocketServer(port: 9912)],
            [self::endpointSender(9912), self::endpointSender(9999)],
            $env,
        );

        $limits = [];
        foreach (self::httpDispatchers($app) as $dispatcher) {
            $limits[] = self::read(self::read($dispatcher, 'parser'), 'maxBodySize');
        }
        $app->destroy();

        return $limits;
    }
}
