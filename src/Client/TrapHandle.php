<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client;

use Buggregator\Trap\Client\Api\Exception\StartFailed;
use Buggregator\Trap\Client\Api\Process;
use Buggregator\Trap\Client\Caster\Trace;
use Buggregator\Trap\Client\Log\TrapLogger;
use Buggregator\Trap\Client\Profiler\Excimer;
use Buggregator\Trap\Client\Profiler\Internal\Driver;
use Buggregator\Trap\Client\Profiler\Profiling;
use Buggregator\Trap\Client\Profiler\Spx;
use Buggregator\Trap\Client\Profiler\XHProf;
use Buggregator\Trap\Client\TrapHandle\Counter;
use Buggregator\Trap\Client\TrapHandle\Dumper as VarDumper;
use Buggregator\Trap\Client\TrapHandle\StaticState;
use Psr\Log\LoggerInterface;
use Symfony\Component\VarDumper\Caster\TraceStub;

/**
 * @api
 */
final class TrapHandle
{
    private bool $haveToSend = true;
    private int $times = 0;
    private string $timesCounterKey = '';
    private int $depth = 0;
    private readonly StaticState $staticState;

    /** @var array<string, TrapLogger> */
    private static array $loggers = [];

    private static ?Api $client = null;

    private function __construct(
        private array $values,
    ) {
        $this->staticState = StaticState::new();
    }

    /**
     * @internal
     */
    public static function fromArray(array $array): self
    {
        return new self($array);
    }

    /**
     * Get a PSR-3 compatible logger instance for Trap client logging.
     *
     * Uses TRAP_MONOLOG_HOST and TRAP_MONOLOG_PORT env variables,
     * falling back to 127.0.0.1:9913.
     *
     * @param non-empty-string $channel Monolog channel name the records will be tagged with.
     */
    public static function logger(string $channel = 'trap'): LoggerInterface
    {
        return self::$loggers[$channel] ??= self::createLogger($channel);
    }

    /**
     * Configure profiling of a piece of code with any available profiler. Nothing runs until
     * {@see Profiling::run()} or {@see Profiling::start()}.
     *
     * ```php
     * $result = trap()::profile(new Excimer(clock: Clock::Cpu))
     *     ->name('checkout')
     *     ->sample(0.1)
     *     ->toFile('var/profiles/checkout.speedscope.json')
     *     ->run(fn() => $app->handle($request));
     *
     * $session = trap()::profile()->toTrap()->start();
     * // ...
     * $profile = $session->stop();
     * ```
     *
     * Without a profiler given, the first available one is taken: Excimer, then XHProf
     * (ext-xhprof, then ext-tideways_xhprof). If none is available or it fails to start, the code
     * runs unprofiled. Profiles can not nest: one started while another is running is skipped, and so is one
     * started while the Blackfire probe profiles the request.
     * A profile without samples (a run shorter than the sampling period) is not delivered.
     * Each of these cases logs a warning once per process to the `trap.profiler` channel of
     * {@see self::logger()}; errors of the profiler and of the destinations are logged there too, never thrown.
     *
     * XHProf takes over an xhprof or tideways session already profiling the whole request
     * (XHGui, a prepend file) and ends it on stop; that can't be detected.
     *
     * SPX is taken only when given: it works only in a process started with `SPX_ENABLED=1` and
     * `SPX_AUTO_START=0`, see {@see Spx}.
     *
     * Xdebug is not supported here: it can't start its profiler at runtime for a part of a request.
     * Profile whole requests with `xdebug.mode=profile` and a trigger instead; Trap picks up the
     * cachegrind files Xdebug writes.
     *
     * @param Excimer|XHProf|Spx|null $profiler The profiler with its options.
     */
    public static function profile(?Driver $profiler = null): Profiling
    {
        /** @psalm-suppress InternalMethod */
        return Profiling::create($profiler);
    }

    /**
     * A client of Trap's HTTP API, for tests and scripts that read what an application sent to Trap. Reads the
     * server on the first call that needs it.
     *
     * ```php
     * $mark = trap()::client()->mark();
     * // ... run the code under test
     * $mails = trap()::client()->events()->since($mark)->type('smtp')->waitFor();
     * ```
     *
     * Called without arguments, it returns one client for the whole process, built from `TRAP_URL` as it is at the
     * first call; a later change of it reaches only a client built with arguments.
     * Called with any argument, even one equal to its default, it builds a new client each time.
     *
     * @param string|null $url The root of Trap's HTTP API, as `http://127.0.0.1:8000`; else `TRAP_URL`, else
     *        {@see Api::DEFAULT_URL}.
     * @param float $timeout Seconds to wait for an answer beyond the time the server is asked to spend, and the
     *        default length of a wait.
     *
     * @throws \InvalidArgumentException For a URL other than http:// or https://, or a timeout of 0 or less.
     */
    public static function client(?string $url = null, float $timeout = 5.0): Api
    {
        if (\func_num_args() > 0) {
            /** @psalm-suppress InternalMethod */
            return Api::create($url, $timeout);
        }

        /** @psalm-suppress InternalMethod */
        return self::$client ??= Api::create();
    }

    /**
     * Starts a Trap of the caller's own, as of a test suite: `trap` on one port, which takes every kind of traffic
     * and answers the HTTP API {@see Process::client()} reads. Returns once the API answers.
     *
     * ```php
     * $trap = trap()::serve();
     * // point an application on this machine at $trap->host and $trap->port
     * $mark = $trap->client()->mark();
     * // ...
     * $trap->stop();                    // or let it go: the destructor stops it too
     * ```
     *
     * Trap inherits the environment of this process, with its ports, hosts and token set from the arguments, and
     * `XDEBUG_MODE=off` and `XDEBUG_PROXY_ENABLED=false` unless `$env` names them: a debug session or coverage of the
     * suite would hold Trap up, and the debugger takes a port of its own. Trap then watches for Xdebug profiles and
     * traces only in `TRAP_XDEBUG_PATH` and `TRAP_XDEBUG_TRACE_PATH`; `--xdebug` in `$options` still turns the
     * debugger on.
     *
     * @param int|null $port The one port Trap listens on, for dumps, mails, Sentry, OTLP and the API alike;
     *        null picks a free one, and picks another if a different process takes it before Trap does.
     * @param string $host Where the port listens; `0.0.0.0` lets containers reach it. The client
     *        connects to `127.0.0.1` then.
     * @param string|null $token The token the MCP server asks for, with `$mcp` only; null asks for none, whatever
     *        `TRAP_MCP_TOKEN` says. The HTTP API asks for none.
     * @param list<string> $senders Where else Trap sends what it gets, as `console` to see it in the
     *        output; none by default.
     * @param bool $ui Turns on the web UI on the same port.
     * @param bool $mcp Turns on the MCP server at `/mcp` of the same port, as for an agent: {@see Process::$mcpUrl}.
     * @param list<string> $options More options of `trap run`, as `--xdebug=9013`; not the port ones.
     * @param array<non-empty-string, string|null> $env Variables to add; null removes one. The variables of the
     *        arguments above are refused here.
     * @param list<string>|null $command What runs Trap, before the options; by default `PHP_BINARY`, or `php` when
     *        this is no CLI run, as under phpdbg, with the `trap` of the Composer bin directory of the running tool,
     *        else the one of this package, or Trap's own phar; Trap's micro binary alone. Required when this package
     *        is inside the phar of another tool. Trap's output has to reach the output file: it tells that Trap
     *        took the port. Outside Windows only the started process gets the stop signal, so a wrapper script hands
     *        it on, as with `exec`.
     * @param string|null $outputFile Where Trap's output goes; kept after {@see Process::stop()}. By default a
     *        temporary file, removed then.
     * @param LoggerInterface|null $logger Gets the output at debug level when Trap stops, as one message.
     * @param float $startTimeout Seconds to wait for the HTTP API to answer, per port tried.
     * @param float $timeout The timeout of {@see Process::client()}.
     * @param bool $stopWithParent Trap stops by itself when this process ends without {@see Process::stop()}, as
     *        when it is killed: it holds a connection open to Trap, with the token Trap gets as `--lifeline`. An
     *        older Trap refuses the option and exits.
     *
     * @throws StartFailed The port is taken, Trap exited, did not answer in time, another server answered, or Trap
     *         did not take the lifeline.
     * @throws \InvalidArgumentException
     */
    public static function serve(
        ?int $port = null,
        string $host = '127.0.0.1',
        ?string $token = null,
        array $senders = [],
        bool $ui = false,
        bool $mcp = false,
        array $options = [],
        array $env = [],
        ?array $command = null,
        ?string $outputFile = null,
        ?LoggerInterface $logger = null,
        float $startTimeout = 10.0,
        float $timeout = 5.0,
        bool $stopWithParent = true,
    ): Process {
        /** @psalm-suppress InternalMethod */
        return Process::start(
            port: $port,
            host: $host,
            token: $token,
            senders: $senders,
            ui: $ui,
            mcp: $mcp,
            options: $options,
            env: $env,
            command: $command,
            outputFile: $outputFile,
            logger: $logger,
            startTimeout: $startTimeout,
            timeout: $timeout,
            stopWithParent: $stopWithParent,
        );
    }

    /**
     * Create a new instance with a single value.
     *
     * @param int<0, max> $number The tick number.
     * @param float $delta The time delta between the current and previous tick.
     * @param int<0, max> $memory The memory usage.
     *
     * @internal
     */
    public static function fromTicker(int $number, float $delta, int $memory): self
    {
        $self = new self([]);
        $self->values[] = new Trace($number, $delta, $memory, \array_slice($self->staticState->stackTrace, 0, 3));

        return $self;
    }

    /**
     * Dump only if the condition is true.
     * The check is performed immediately upon declaration.
     */
    public function if(bool|callable $condition): self
    {
        if (\is_callable($condition)) {
            try {
                $condition = (bool) $condition();
            } catch (\Throwable $e) {
                $this->values[] = $e;

                return $this;
            }
        }

        $this->haveToSend = $condition;
        return $this;
    }

    /**
     * Add stack trace to the dump.
     */
    public function stackTrace(): self
    {
        $cwd = \getcwd();
        $this->values['Stack trace'] = [
            'cwd' => $cwd,
            'trace' => new TraceStub($this->staticState->stackTrace),
        ];

        return $this;
    }

    /**
     * Set max depth for the dump.
     *
     * @param int<0, max> $depth If 0 - no limit.
     */
    public function depth(int $depth): self
    {
        $this->depth = $depth;
        return $this;
    }

    /**
     * Dump only $times times.
     * The counter isn't incremented if the dump is not sent (any other condition is not met).
     * It might be useful for debugging in loops, recursive or just multiple function calls.
     *
     * @param positive-int $times Zero means no limit.
     * @param bool $fullStack If true, the counter is incremented for each stack trace, not for the line.
     */
    public function times(int $times, bool $fullStack = false): self
    {
        $this->times = $times;
        $this->timesCounterKey = \hash('xxh128', \serialize(
            $fullStack
                ? $this->staticState->stackTrace
                : $this->staticState->stackTrace[0],
        ));
        return $this;
    }

    /**
     * Dump values only once.
     */
    public function once(): self
    {
        return $this->times(1);
    }

    /**
     * Send the dump if possible and then return the dumped value immediately.
     *
     * @param int|string $key Position in the value sequence (0-based) or name of the named argument.
     *
     * ```php
     * trap(42)->return(); // 42
     * trap(count: 42, value: 90)->return('value'); // 90
     * trap(foo: 'bar')->return(0); // 'bar'
     * trap()->return(); // exception
     * ```
     */
    public function return(int|string $key = 0): mixed
    {
        if ($this->values === []) {
            throw new \InvalidArgumentException('No values to return.');
        }

        if (\count($this->values) === 1) {
            return \reset($this->values);
        }

        $k = match (true) {
            \array_key_exists($key, $this->values) => $key,
            \array_key_exists($key, $keys = \array_keys($this->values)) => $keys[$key],
            default => throw new \InvalidArgumentException(
                \sprintf(
                    'Value with key "%s" is not set.',
                    $key,
                ),
            ),
        };

        return $this->values[$k];
    }

    /**
     * Add dynamic context to the dumped data.
     * The method merges new values with the existing ones using the {@see \array_merge()} function.
     *
     * There are two ways to add context:
     *
     * 1. Use named arguments:
     * ```php
     * trap($phpCode)->context(language: 'php');
     * ```
     *
     * 2. Use array:
     * ```php
     * trap()->context(['foo bar', => 42, 'baz' => 69]);
     * ```
     */
    public function context(mixed ...$values): self
    {
        if (\array_keys($values) === [0] && \is_array($values[0])) {
            $this->staticState->dataContext = \array_merge($this->staticState->dataContext, $values[0]);
            return $this;
        }

        $this->staticState->dataContext = \array_merge($this->staticState->dataContext, $values);
        return $this;
    }

    /**
     * Code syntax highlighting.
     *
     * Adds `language` data context to denote the passed data as source code.
     * In this case, Buggregator will perform code highlighting.
     *
     * Note: it equals to `trap()->context(language: $syntax);`
     *
     * ```php
     * trap(
     *   index: $indexCode,
     *   controller: $controllerCode,
     * )->code('php');
     * ```
     *
     * @param non-empty-string $syntax The name of the programming language
     */
    public function code(string $syntax): self
    {
        return $this->context(language: $syntax);
    }

    public function __destruct()
    {
        $this->haveToSend() and $this->sendDump();
    }

    /**
     * @param non-empty-string $channel
     */
    private static function createLogger(string $channel): TrapLogger
    {
        $host = self::getEnvValue('TRAP_MONOLOG_HOST', '127.0.0.1');
        $port = self::getEnvValue('TRAP_MONOLOG_PORT', '9913');

        $port = \is_numeric($port) ? (int) $port : 9913;

        if ($port < 1 || $port > 65535) {
            $port = 9913;
        }

        return new TrapLogger(
            host: $host,
            port: $port,
            channel: $channel,
        );
    }

    private static function getEnvValue(string $name, string $default): string
    {
        if (\array_key_exists($name, $_ENV)) {
            return (string) $_ENV[$name];
        }

        $value = \getenv($name, true);
        if ($value !== false) {
            return $value;
        }

        $value = \getenv($name);
        if ($value !== false) {
            return $value;
        }

        return $default;
    }

    private function sendDump(): void
    {
        $staticState = StaticState::getValue();
        // todo resolve race condition with fibers
        StaticState::setState($this->staticState);

        try {
            // Set default values if not set
            if (!isset($_SERVER['VAR_DUMPER_FORMAT'], $_SERVER['VAR_DUMPER_SERVER'])) {
                $_SERVER['VAR_DUMPER_FORMAT'] = self::getEnvValue('VAR_DUMPER_FORMAT', 'server');
                // todo use the config file in the future
                $_SERVER['VAR_DUMPER_SERVER'] = self::getEnvValue('VAR_DUMPER_SERVER', '127.0.0.1:9912');
            }

            // Dump single value
            if (\array_keys($this->values) === [0]) {
                VarDumper::dump($this->values[0], depth: $this->depth);
                return;
            }

            // Dump sequence of values
            /**
             * @var string|int $key
             * @var mixed $value
             */
            foreach ($this->values as $key => $value) {
                VarDumper::dump($value, label: $key, depth: $this->depth);
            }
        } finally {
            StaticState::setState($staticState);
        }
    }

    private function haveToSend(): bool
    {
        if (!$this->haveToSend || $this->values === []) {
            return false;
        }

        if ($this->times > 0) {
            \assert($this->timesCounterKey !== '');
            return Counter::checkAndIncrement($this->timesCounterKey, $this->times);
        }

        return true;
    }
}
