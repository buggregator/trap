<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\StartFailed;
use Buggregator\Trap\Client\Mcp\Internal\PortLost;
use Psr\Log\LoggerInterface;

/**
 * A Trap of a test suite's own: `trap --mcp` on one port, which takes every kind of traffic and answers MCP.
 *
 * ```php
 * $trap = TrapServer::start(logger: $logger);
 * // point an application on this machine at $trap->host and $trap->port
 * $mark = $trap->client()->mark();
 * // ...
 * $trap->stop();                    // or let it go: the destructor stops it too
 * ```
 */
final class TrapServer
{
    /**
     * Variables of the arguments of {@see start()}, which it sets or drops: Trap prefers them to its options, as
     * `TRAP_LIFELINE` to `--lifeline`.
     */
    private const OWN_ENV = [
        'TRAP_TCP_PORTS',
        'TRAP_TCP_HOST',
        'TRAP_MCP_PORT',
        'TRAP_MCP_HOST',
        'TRAP_MCP_TOKEN',
        'TRAP_UI_PORT',
        'TRAP_UI_HOST',
        'SHELL_VERBOSITY',
        'TRAP_LIFELINE',
    ];

    /**
     * Variables {@see start()} sets unless `$env` names them: a debug session or coverage of the suite would hold Trap
     * up, and the proxy flag of Buggregator Server would open the Xdebug debugger's port beside the one of Trap.
     */
    private const DEFAULT_ENV = [
        'XDEBUG_MODE' => 'off',
        'XDEBUG_PROXY_ENABLED' => 'false',
    ];

    /** Tries of a free port when another server took the one picked before Trap bound it. */
    private const ATTEMPTS = 3;

    /** What opens a lifeline and what Trap answers to it, as Trap's lifeline dispatcher reads and writes them */
    private const LIFELINE_MARKER = 'TRAP-LIFELINE/1 ';

    private const LIFELINE_ANSWER = self::LIFELINE_MARKER . "OK\n";

    /** @var resource|null */
    private $process;

    private ?string $output = null;

    /**
     * The connection Trap stops on once it closes, as the OS closes it when this process dies in any way; a child
     * forked after it holds a copy, as does one started after it on Windows, macOS, or before PHP 8.4, and Trap runs
     * while one is open.
     *
     * @var resource|null
     */
    private $lifeline = null;

    /** The socket under {@see $lifeline} when it is opened with `SOCK_CLOEXEC`: the stream shares its descriptor */
    private ?\Socket $lifelineSocket = null;

    /** Seconds of {@see \microtime()} Trap is to answer the lifeline by */
    private float $lifelineDueBy = 0.0;

    /** The process that started Trap: a child forked by the suite leaves Trap and its output to it */
    private readonly int $owner;

    /**
     * @param resource $process
     * @param non-empty-string $host The address the client connects to, as `127.0.0.1` or `::1` without brackets:
     *        Trap's address from this machine. An application in a container reaches it at the host as the
     *        container sees it, as `host.docker.internal`.
     * @param int<1, 65535> $port
     * @param non-empty-string $url
     * @param non-empty-string $outputFile
     */
    private function __construct(
        $process,
        public readonly string $host,
        public readonly int $port,
        public readonly string $url,
        private readonly Mcp $client,
        private readonly int $pid,
        private readonly string $outputFile,
        private readonly bool $removeOutput,
        private readonly ?LoggerInterface $logger,
    ) {
        $this->process = $process;
        $this->owner = (int) \getmypid();
    }

    /**
     * Starts Trap and waits until its MCP server answers.
     *
     * Trap inherits the environment of this process, with its ports, hosts and token set from the arguments, and
     * `XDEBUG_MODE=off` and `XDEBUG_PROXY_ENABLED=false` unless `$env` names them: a debug session or coverage of the
     * suite would hold Trap up, and the debugger takes a port of its own. Trap then watches for Xdebug profiles and
     * traces only in `TRAP_XDEBUG_PATH` and `TRAP_XDEBUG_TRACE_PATH`; `--xdebug` in `$options` still turns the
     * debugger on.
     *
     * @param int|null $port The one port Trap listens on, for dumps, mails, Sentry, OTLP and MCP alike;
     *        null picks a free one, and picks another if a different process takes it before Trap does.
     * @param string $host Where the port listens; `0.0.0.0` lets containers reach it. The client
     *        connects to `127.0.0.1` then.
     * @param string|null $token The token the MCP server asks for; null asks for none, whatever
     *        `TRAP_MCP_TOKEN` says.
     * @param list<string> $senders Where else Trap sends what it gets, as `console` to see it in the
     *        output; none by default.
     * @param bool $ui Turns on the web UI on the same port.
     * @param list<string> $options More options of `trap run`, as `--xdebug=9013`; not the port ones.
     * @param array<non-empty-string, string|null> $env Variables to add; null removes one. The variables of the
     *        arguments above are refused here.
     * @param list<string>|null $command What runs Trap, before the options; by default `PHP_BINARY`, or `php` when
     *        this is no CLI run, as under phpdbg, with the `trap` of the Composer bin directory of the running tool,
     *        else the one of this package, or Trap's own phar; Trap's micro binary alone. Required when this package
     *        is inside the phar of another tool. Trap's output has to reach the output file: it tells that Trap
     *        took the port. Outside Windows only the started process gets the stop signal, so a wrapper script hands it on,
     *        as with `exec`.
     * @param string|null $outputFile Where Trap's output goes; kept after {@see stop()}. By default a
     *        temporary file, removed then.
     * @param LoggerInterface|null $logger Gets the output at debug level when Trap stops, as one message.
     * @param float $startTimeout Seconds to wait for the MCP server to answer, per port tried.
     * @param float $timeout The timeout of {@see client()}.
     * @param bool $stopWithParent Trap stops by itself when this process ends without {@see stop()}, as when it is
     *        killed: it holds a connection open to Trap, with the token Trap gets as `--lifeline`. An older Trap
     *        refuses the option and exits.
     *
     * @throws StartFailed The port is taken, Trap exited, did not answer in time, another server answered, or Trap
     *         did not take the lifeline.
     * @throws \InvalidArgumentException
     */
    public static function start(
        ?int $port = null,
        string $host = '127.0.0.1',
        ?string $token = null,
        array $senders = [],
        bool $ui = false,
        array $options = [],
        array $env = [],
        ?array $command = null,
        ?string $outputFile = null,
        ?LoggerInterface $logger = null,
        float $startTimeout = 10.0,
        float $timeout = 5.0,
        bool $stopWithParent = true,
    ): self {
        $port === null || ($port >= 1 && $port <= 65535)
            or throw new \InvalidArgumentException("The port must be 1 to 65535, got {$port}.");
        $host !== '' or throw new \InvalidArgumentException('The host must not be empty.');
        $token !== '' or throw new \InvalidArgumentException('The token must not be empty: pass null for none.');
        foreach ($senders as $sender) {
            $sender !== '' or throw new \InvalidArgumentException('A sender must not be empty.');
            // Without `--ui` or `--xdebug` these senders listen on a port the OS picks, beside the one of Trap
            \strtolower($sender) === 'ui' and throw new \InvalidArgumentException(
                'The `ui` sender is set from the arguments of start(): pass `ui: true`.',
            );
            \strtolower($sender) === 'xdebug' and throw new \InvalidArgumentException(
                'The `xdebug` sender takes a port of its own: pass `--xdebug=<port>` in the options, or'
                . ' `XDEBUG_PROXY_ENABLED` in the env.',
            );
        }
        foreach ($options as $option) {
            // In a group of short options, as `-vq`, the rest after `-p` or `-s` is the value of that one
            \preg_match('/^(?:-[^-ps]*p|--port\b|--mcp\b|--ui\b)/', $option) and throw new \InvalidArgumentException(
                "`{$option}` is set from the arguments of start(): pass the port or ui there.",
            );
            \preg_match('/^--lifeline\b/', $option) and throw new \InvalidArgumentException(
                "`{$option}` is set from the arguments of start(): pass stopWithParent there.",
            );
            \preg_match('/^(?:-[^-ps]*s|--sender\b)/', $option) and throw new \InvalidArgumentException(
                "`{$option}` is set from the arguments of start(): pass the senders there.",
            );
            // Trap's start line tells that it took the port. Symfony Console reads the verbosity off the raw options: a
            // group of short ones is quiet only when it starts with `q`, as `-qv`
            \preg_match('/^(?:-q|--quiet(?:=|$)|--silent(?:=|$))/', $option) and throw new \InvalidArgumentException(
                "`{$option}` would hide the line that tells Trap took its port.",
            );
        }
        foreach (\array_keys($env) as $name) {
            \in_array(\strtoupper($name), self::OWN_ENV, true) and throw new \InvalidArgumentException(
                "`{$name}` is set by start(): the port, host, token, ui and stopWithParent go as its arguments.",
            );
        }
        $command === null || $command !== [] or throw new \InvalidArgumentException('The command must not be empty.');
        $outputFile !== '' or throw new \InvalidArgumentException('The output file must not be empty: pass null for a temporary one.');
        $startTimeout > 0.0 && \is_finite($startTimeout) or throw new \InvalidArgumentException(
            "The start timeout must be a number of seconds above 0, got {$startTimeout}.",
        );
        $timeout > 0.0 && \is_finite($timeout) or throw new \InvalidArgumentException(
            "The timeout must be a number of seconds above 0, got {$timeout}.",
        );

        $command ??= self::command();
        /** @var list<non-empty-string> $senders */
        for ($attempt = 1; ; ++$attempt) {
            try {
                return self::launch(
                    $port ?? self::freePort($host),
                    $host,
                    $token,
                    $senders,
                    $ui,
                    $options,
                    $env,
                    $command,
                    $outputFile,
                    $logger,
                    $startTimeout,
                    $timeout,
                    $stopWithParent,
                );
            } catch (StartFailed $e) {
                $port === null && $attempt < self::ATTEMPTS && $e->getPrevious() instanceof PortLost or throw $e;
            }
        }
    }

    /**
     * A client of this Trap, the same one on every call.
     */
    public function client(): Mcp
    {
        return $this->client;
    }

    /**
     * What Trap printed so far, without color codes; after {@see stop()}, all it printed.
     */
    public function output(): string
    {
        return $this->output ?? $this->readOutput($this->outputFile);
    }

    /**
     * Whether Trap runs; in a process forked from the one that started it, whether the process lives and its MCP
     * server answers.
     */
    public function isRunning(): bool
    {
        if ($this->process === null) {
            return false;
        }
        if (\getmypid() === $this->owner) {
            return \proc_get_status($this->process)['running'];
        }

        // Only the parent can wait for the process: the status would say it ended. A Trap that ended stays a zombie
        // until the parent waits for it, and a signal to it still passes, so its server has to answer as well
        if (\function_exists('posix_kill') && !\posix_kill($this->pid, 0)) {
            return false;
        }
        try {
            return $this->client->isReady();
        } catch (McpException) {
            return false;
        }
    }

    /**
     * Stops Trap and hands its output to the logger. Does nothing the second time, or in a process forked from the
     * one that started Trap.
     */
    public function stop(): void
    {
        if ($this->process === null || \getmypid() !== $this->owner) {
            return;
        }

        $this->terminate();
        $output = \trim($this->output());
        $output === '' or $this->logger?->debug($output, ['url' => $this->url]);
    }

    /**
     * One object owns the process: a copy would stop it a second time, on a closed handle.
     */
    private function __clone() {}

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * @param int<1, 65535> $port
     * @param non-empty-string $host
     * @param non-empty-string|null $token
     * @param list<non-empty-string> $senders
     * @param list<string> $options
     * @param array<non-empty-string, string|null> $env
     * @param list<string> $command
     * @param non-empty-string|null $outputFile
     *
     * @throws StartFailed
     */
    private static function launch(
        int $port,
        string $host,
        ?string $token,
        array $senders,
        bool $ui,
        array $options,
        array $env,
        array $command,
        ?string $outputFile,
        ?LoggerInterface $logger,
        float $startTimeout,
        float $timeout,
        bool $stopWithParent,
    ): self {
        $clientHost = self::clientHost($host);
        $url = "http://{$clientHost}:{$port}/mcp";
        $client = Mcp::create($url, $token ?? '', $timeout);
        $reuse = \PHP_OS_FAMILY !== 'Windows';
        $taken = self::bind($host, $port, $reuse);
        // Windows, and macOS and BSD with SO_REUSEADDR, let the wildcard address be bound beside a listener on a
        // loopback one, which would then take the connections of the client, or of an application pointed at 127.0.0.1
        $loopbacks = match (\trim($host, '[]')) {
            '0.0.0.0' => ['127.0.0.1'],
            '::' => ['::1', '127.0.0.1'],
            default => [],
        };
        foreach ($loopbacks as $loopback) {
            \is_int($taken) and $taken = self::bind($loopback, $port, $reuse);
        }
        if (\is_array($taken)) {
            [$inUse, $reason] = $taken;
            throw $inUse
                ? new StartFailed(
                    "Port {$port} is taken: {$reason}.",
                    '',
                    new PortLost("Port {$port} is bound before Trap starts."),
                )
                : new StartFailed("Unable to bind {$host}:{$port}: {$reason}.", '');
        }

        $file = $outputFile ?? self::tempFile();
        // One file for both streams, opened for appending by each: a pipe nobody drains would block Trap once full
        \file_put_contents($file, '') !== false or throw new \InvalidArgumentException("Unable to write to `{$file}`.");

        $lifeline = $stopWithParent ? \bin2hex(\random_bytes(16)) : null;
        $argv = self::arguments($command, $port, $ui, $senders, $options, $lifeline);

        $process = @\proc_open(
            $argv,
            // Not two `file` handles: on Windows each keeps its own position, and one writes over the other
            [0 => ['pipe', 'r'], 1 => ['file', $file, 'a'], 2 => ['redirect', 1]],
            $pipes,
            null,
            self::environment(self::ownEnvironment($port, $host, $token, $ui), $env),
            ['bypass_shell' => true],
        );
        if (!\is_resource($process)) {
            $outputFile === null and @\unlink($file);
            throw new StartFailed('Unable to start Trap: `' . \implode(' ', $argv) . '`.', '');
        }
        \fclose($pipes[0]);

        $bareHost = \trim($clientHost, '[]');
        \assert($bareHost !== '');
        $server = new self(
            $process,
            $bareHost,
            $port,
            $url,
            $client,
            \proc_get_status($process)['pid'],
            $file,
            $outputFile === null,
            $logger,
        );
        // A fatal error skips destructors but runs shutdown functions; a weak reference keeps the destructor's turn
        $reference = \WeakReference::create($server);
        \register_shutdown_function(static fn() => $reference->get()?->stop());
        $server->waitUntilReady($startTimeout, $timeout, $lifeline);
        $lifeline === null or $server->awaitLifeline($lifeline, $timeout);

        return $server;
    }

    /**
     * What runs Trap by default: PHP with the script, or Trap's own micro binary alone, as it holds PHP.
     *
     * @param string|null $pharFile The running phar, `Phar::running(false)`; for tests.
     * @param string|null $pharRoot Its root, `Phar::running(true)`.
     *
     * @return non-empty-list<string>
     */
    private static function command(
        string $sapi = \PHP_SAPI,
        ?string $package = null,
        ?string $pharFile = null,
        ?string $pharRoot = null,
    ): array {
        $script = self::script($package, $pharFile, $pharRoot);

        return $sapi === 'micro' && $script === ($pharFile ?? self::phar(false)) ? [$script] : [self::php($sapi), $script];
    }

    /**
     * The `trap` proxy Composer put next to the running tool, as `vendor/bin/testo`, sets the autoloader of the
     * project; the package's own script finds it by its place, which fails for a package symlinked from a path
     * repository. The proxy counts only when it runs this copy of the package, not a global tool's Trap.
     *
     * @throws \InvalidArgumentException This package is inside the phar of another tool, which runs no other script.
     */
    private static function script(?string $package = null, ?string $pharFile = null, ?string $pharRoot = null): string
    {
        $package ??= \dirname(__DIR__, 3);
        /** @var mixed $binDir Set by the Composer proxies */
        $binDir = $GLOBALS['_composer_bin_dir'] ?? null;
        /** @var mixed $autoload Set by the Composer proxies, as `vendor/autoload.php` */
        $autoload = $GLOBALS['_composer_autoload_path'] ?? null;
        $real = \realpath($package);
        if (\is_string($real) && \is_string($binDir) && \is_file("{$binDir}/trap")) {
            // The bin directory may be set apart from the vendor one, as `config.bin-dir`
            $vendor = \is_string($autoload) ? \dirname($autoload) : "{$binDir}/..";
            if (\realpath("{$vendor}/buggregator/trap") === $real) {
                return "{$binDir}/trap";
            }
        }

        // Trap's own phar has the package at its root; another tool's phar would run itself with Trap's options
        $pharRoot ??= self::phar(true);
        if ($pharRoot !== '' && $package === $pharRoot) {
            return $pharFile ?? self::phar(false);
        }
        \str_starts_with($package, 'phar://') and throw new \InvalidArgumentException(
            'Trap is inside the phar of another tool, which can run no script of it: pass the command that runs Trap.',
        );

        return $package . '/bin/trap';
    }

    private static function phar(bool $returnPhar): string
    {
        return \class_exists(\Phar::class) ? \Phar::running($returnPhar) : '';
    }

    /**
     * The PHP to run Trap with: the running one when it is the CLI, not phpdbg or a web SAPI, else `php` of PATH.
     */
    private static function php(string $sapi = \PHP_SAPI, string $binary = \PHP_BINARY): string
    {
        return $sapi === 'cli' && $binary !== '' ? $binary : 'php';
    }

    /**
     * Binds port 0 to let the OS pick a free port.
     *
     * @param non-empty-string $host
     *
     * @return int<1, 65535>
     */
    private static function freePort(string $host): int
    {
        $port = self::bind($host, 0);
        \is_int($port) or throw new StartFailed("Unable to find a free port on {$host}: {$port[1]}.", '');
        \assert($port > 0);

        return $port;
    }

    /**
     * Binds the address and closes the socket at once. Fails on a port another socket listens on or is bound to,
     * except for a socket on the wildcard address on Windows, and with `$reuse` on macOS and BSD: a loopback one binds
     * beside it, as Trap does, and takes its local connections; and with `$reuse`, for a socket that sets
     * SO_REUSEADDR too and does not listen.
     *
     * @param non-empty-string $host
     * @param bool $reuse As Trap binds outside Windows: a port held only by closed connections is free to it.
     *
     * @return int<0, 65535>|array{bool, non-empty-string} The port bound, or whether the port is in use and why the
     *         bind failed.
     */
    private static function bind(string $host, int $port, bool $reuse = false): int|array
    {
        $bare = \trim($host, '[]');
        // Not stream_socket_server(): closing a listening stream takes half a second on Windows
        $ipv6 = \str_contains($bare, ':');
        $socket = @\socket_create($ipv6 ? \AF_INET6 : \AF_INET, \SOCK_STREAM, \SOL_TCP);
        if ($socket === false) {
            return [false, self::reason(\socket_last_error())];
        }

        try {
            // As Trap binds `::`: for IPv4 clients too, where the system makes IPv6 sockets IPv6-only by default
            $ipv6 and @\socket_set_option($socket, \IPPROTO_IPV6, \IPV6_V6ONLY, 0);
            $reuse and @\socket_set_option($socket, \SOL_SOCKET, \SO_REUSEADDR, 1);
            if (@\socket_bind($socket, $bare, $port) && \socket_getsockname($socket, $address, $bound)) {
                /** @var int<0, 65535> $bound */
                return $bound;
            }

            $error = \socket_last_error($socket);

            return [self::inUse($error), self::reason($error)];
        } finally {
            \socket_close($socket);
        }
    }

    /**
     * Whether a bind failed for a port another socket holds. Windows refuses with EACCES the ranges of ports it
     * reserves, as for Hyper-V, which another free port avoids; elsewhere EACCES is a port the user may not bind, as one below 1024.
     */
    private static function inUse(int $error, string $os = \PHP_OS_FAMILY): bool
    {
        return $error === \SOCKET_EADDRINUSE || ($os === 'Windows' && $error === \SOCKET_EACCES);
    }

    /**
     * @return non-empty-string
     */
    private static function reason(int $error): string
    {
        return \rtrim(\socket_strerror($error), ". \r\n") ?: "Socket error {$error}";
    }

    /**
     * The host the client connects to. `localhost` goes as `127.0.0.1`: Trap binds the IPv4 address of a name, and a
     * client that tries `::1` first waits for it to fail, two seconds on Windows.
     *
     * @param non-empty-string $host
     */
    private static function clientHost(string $host): string
    {
        $host = match ($bare = \strtolower(\trim($host, '[]'))) {
            '0.0.0.0', 'localhost' => '127.0.0.1',
            '::' => '::1',
            default => $bare,
        };

        return \str_contains($host, ':') ? "[{$host}]" : $host;
    }

    /**
     * The variables of {@see OWN_ENV} that the arguments of {@see start()} set.
     *
     * @param non-empty-string $host
     * @param non-empty-string|null $token
     *
     * @return array<non-empty-string, string>
     */
    private static function ownEnvironment(int $port, string $host, ?string $token, bool $ui): array
    {
        $own = [
            'TRAP_TCP_PORTS' => (string) $port,
            'TRAP_TCP_HOST' => $host,
            'TRAP_MCP_PORT' => (string) $port,
            'TRAP_MCP_HOST' => $host,
            'TRAP_MCP_TOKEN' => $token ?? '',
            // Symfony Console reads it before the options; a quiet run of a command in the suite leaves it at -1
            'SHELL_VERBOSITY' => '0',
        ];
        $ui and $own += ['TRAP_UI_PORT' => (string) $port, 'TRAP_UI_HOST' => $host];

        return $own;
    }

    /**
     * The command line of Trap. The lifeline token goes as an option, not a variable: a wrapper, as `docker run`,
     * passes the options on, and not always the environment.
     *
     * @param list<string> $command
     * @param list<non-empty-string> $senders
     * @param list<string> $options
     * @param non-empty-string|null $lifeline The token of the lifeline; null for none.
     *
     * @return list<string>
     */
    private static function arguments(
        array $command,
        int $port,
        bool $ui,
        array $senders,
        array $options,
        ?string $lifeline,
    ): array {
        return [
            ...$command,
            "--port={$port}",
            "--mcp={$port}",
            ...($ui ? ["--ui={$port}"] : []),
            ...($lifeline === null ? [] : ["--lifeline={$lifeline}"]),
            ...($senders === [] ? ['-s'] : \array_map(static fn(string $s): string => "--sender={$s}", $senders)),
            ...$options,
        ];
    }

    /**
     * @param array<non-empty-string, string|null> $env
     *
     * @return array<non-empty-string, string>
     */
    private static function withoutUnset(array $env): array
    {
        return \array_filter($env, static fn(?string $value): bool => $value !== null);
    }

    /**
     * Whether `$env` has the variable, in any case on Windows, as {@see environment()} compares names there.
     *
     * @param array<non-empty-string, string|null> $env
     */
    private static function names(array $env, string $name): bool
    {
        if (\PHP_OS_FAMILY !== 'Windows') {
            return \array_key_exists($name, $env);
        }

        return \in_array($name, \array_map(\strtoupper(...), \array_keys($env)), true);
    }

    /**
     * The inherited environment without the variables of {@see OWN_ENV}, with `$own` and `$env` over it, the null
     * entries of `$env` removed, and the {@see DEFAULT_ENV} that `$env` does not name. Windows names variables in any
     * case, so a name replaces or removes all its spellings there.
     *
     * @param array<non-empty-string, string> $own
     * @param array<non-empty-string, string|null> $env
     *
     * @return array<string, string>
     */
    private static function environment(array $own, array $env): array
    {
        $set = $own + self::withoutUnset($env);
        foreach (self::DEFAULT_ENV as $name => $value) {
            self::names($env, $name) or $set[$name] = $value;
        }
        $key = \PHP_OS_FAMILY === 'Windows' ? \strtoupper(...) : static fn(string $name): string => $name;
        $drop = [];
        // The UI ones too when the UI is off: Trap would take its port from them
        foreach ([...self::OWN_ENV, ...\array_keys($set), ...\array_keys($env)] as $name) {
            $drop[$key($name)] = true;
        }

        $result = [];
        foreach (\getenv() as $name => $value) {
            isset($drop[$key((string) $name)]) or $result[(string) $name] = $value;
        }

        return $set + $result;
    }

    /**
     * @return non-empty-string
     */
    private static function tempFile(): string
    {
        $file = \tempnam(\sys_get_temp_dir(), 'trap-');
        \is_string($file) && $file !== '' or throw new StartFailed('Unable to create a temporary file for the output of Trap.', '');

        return $file;
    }

    /**
     * Whether Trap printed that it failed to bind the port, as it does once before it retries.
     */
    private function cannotListen(string $output, int $port): bool
    {
        return \preg_match("/Can't listen on port {$port}:/", $output) === 1;
    }

    private function readOutput(string $file): string
    {
        $output = (string) @\file_get_contents($file);

        return (string) \preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output);
    }

    /**
     * Retries for a moment: Windows releases the file of a killed process with a delay.
     */
    private function remove(string $file): void
    {
        $deadline = \microtime(true) + 1.0;
        while (\is_file($file) && !@\unlink($file) && \microtime(true) < $deadline) {
            \usleep(20_000);
        }
    }

    /**
     * @param non-empty-string|null $lifeline The token of the lifeline to open as soon as Trap listens; null for none.
     *
     * @throws StartFailed
     */
    private function waitUntilReady(float $startTimeout, float $timeout, ?string $lifeline = null): void
    {
        \assert($this->process !== null);
        $deadline = \microtime(true) + $startTimeout;
        while (true) {
            // Before the MCP server answers: a process killed while Trap starts takes Trap along
            if ($lifeline !== null && $this->lifeline === null && $this->hasBound()) {
                $this->openLifeline($lifeline, $timeout);
            }
            $ready = false;
            try {
                // A handshake that hangs takes no more than the time left
                $left = \max(0.05, \min($deadline - \microtime(true), $timeout));
                $ready = $this->client->withTimeout($left)->isReady();
            } catch (McpException $e) {
                $this->hasBound() or $this->fail(
                    "Another server answered at {$this->url}: {$e->getMessage()}",
                    new PortLost('Port taken after Trap started.', previous: $e),
                );
                $this->fail("Trap refused the client at {$this->url}: {$e->getMessage()}", $e);
            }
            // Trap prints that it took the port before it accepts the handshake, so an answer without it is of another
            // MCP server, as another Trap: Trap retries a taken port without exiting
            if ($ready) {
                $this->hasBound() or $this->fail(
                    "Another MCP server answers at {$this->url}, and Trap has not taken port {$this->port}.",
                    new PortLost('Port taken after Trap started.'),
                );
                return;
            }

            $status = \proc_get_status($this->process);
            $status['running'] or $this->fail("Trap exited with code {$status['exitcode']} before its MCP server answered at {$this->url}.");
            // Another process took the port after the probe: Trap would retry it until the deadline
            $this->cannotListen($this->output(), $this->port) and $this->fail(
                "Trap can't listen on port {$this->port}: it was taken after start() checked it.",
                new PortLost('Port taken after the probe.'),
            );
            // A port held by a socket that never answers, as of an outgoing connection, shows only as no bind
            \microtime(true) < $deadline or $this->fail(
                "Trap did not answer at {$this->url} within {$startTimeout} s.",
                $this->hasBound() ? null : new PortLost('Trap has not taken the port.'),
            );
            \usleep(50_000);
        }
    }

    /**
     * Opens the lifeline and sends its token; {@see awaitLifeline()} reads the answer within the same `$timeout`.
     *
     * @param non-empty-string $token
     *
     * @throws StartFailed
     */
    private function openLifeline(string $token, float $timeout): void
    {
        $this->lifelineDueBy = \microtime(true) + $timeout;
        $host = \str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;
        $error = '';
        $stream = $this->connectUninherited() ?? @\stream_socket_client(
            "tcp://{$host}:{$this->port}",
            $errorCode,
            $error,
            \max(0.001, $this->lifelineDueBy - \microtime(true)),
        );
        \is_resource($stream) or $this->fail("Unable to open the lifeline to Trap at {$host}:{$this->port}: {$error}.");
        $this->lifeline = $stream;
        @\fwrite($stream, self::LIFELINE_MARKER . $token . "\n");
    }

    /**
     * Connects to Trap with a socket the processes started later don't inherit, as an application server that would
     * hold the lifeline open past this process: `SOCK_CLOEXEC` of PHP 8.4 on Linux and BSD. The connect takes the
     * time left of the lifeline's `$timeout`.
     *
     * @return resource|null Null where the flag is missing, a name resolves to no IPv4 address, or the connect fails
     *         or runs out of time: a plain stream is opened then, in the time left, and tells the reason.
     */
    private function connectUninherited()
    {
        if (\PHP_OS_FAMILY === 'Windows' || !\defined('SOCK_CLOEXEC')) {
            return null;
        }

        // As Trap binds them: an IPv6 address as it is, with its zone, as `fe80::1%eth0`; the IPv4 address of a name
        $ipv6 = \str_contains($this->host, ':');
        $address = $ipv6 || \filter_var($this->host, \FILTER_VALIDATE_IP) !== false
            ? $this->host
            : \gethostbyname($this->host);
        if (!$ipv6 && \filter_var($address, \FILTER_VALIDATE_IP) === false) {
            return null;
        }
        /** @var int $cloexec */
        $cloexec = \constant('SOCK_CLOEXEC');
        $socket = @\socket_create($ipv6 ? \AF_INET6 : \AF_INET, \SOCK_STREAM | $cloexec, \SOL_TCP);
        if ($socket === false) {
            return null;
        }
        if (!$this->connectInTime($socket, $address)) {
            \socket_close($socket);
            return null;
        }
        $stream = \socket_export_stream($socket);
        if ($stream === false) {
            \socket_close($socket);
            return null;
        }
        $this->lifelineSocket = $socket;

        return $stream;
    }

    /**
     * Connects the socket within the time left of the lifeline's `$timeout` and leaves it blocking. Not a blocking
     * connect: one to a port that drops packets would wait for minutes, and no socket option bounds it everywhere.
     */
    private function connectInTime(\Socket $socket, string $address): bool
    {
        \socket_set_nonblock($socket);
        if (!@\socket_connect($socket, $address, $this->port)) {
            $error = \socket_last_error($socket);
            if (!\in_array($error, [\SOCKET_EINPROGRESS, \SOCKET_EALREADY, \SOCKET_EWOULDBLOCK], true)) {
                return false;
            }
            // A signal of the suite, as SIGCHLD or SIGALRM of a test runner, cuts the wait short
            do {
                $left = \max(0.0, $this->lifelineDueBy - \microtime(true));
                $read = null;
                $except = null;
                $write = [$socket];
                $ready = @\socket_select($read, $write, $except, (int) $left, (int) (\fmod($left, 1.0) * 1_000_000.0));
                $interrupted = $ready === false && \socket_last_error() === \SOCKET_EINTR;
                \socket_clear_error();
            } while ($interrupted);
            if ($ready !== 1 || \socket_get_option($socket, \SOL_SOCKET, \SO_ERROR) !== 0) {
                return false;
            }
            \socket_clear_error($socket);
        }

        return \socket_set_block($socket);
    }

    /**
     * Waits for Trap to take the lifeline, opening it first unless the readiness loop did.
     *
     * @param non-empty-string $token
     *
     * @throws StartFailed
     */
    private function awaitLifeline(string $token, float $timeout): void
    {
        $this->lifeline === null and $this->openLifeline($token, $timeout);
        \assert($this->lifeline !== null);
        $left = \max(0.001, $this->lifelineDueBy - \microtime(true));
        \stream_set_timeout($this->lifeline, (int) $left, (int) (\fmod($left, 1.0) * 1_000_000.0));
        $answer = @\fgets($this->lifeline, \strlen(self::LIFELINE_ANSWER) + 1);
        if ($answer === self::LIFELINE_ANSWER) {
            return;
        }

        \assert($this->process !== null);
        $status = \proc_get_status($this->process);
        $status['running'] or $this->fail("Trap exited with code {$status['exitcode']} before it took the lifeline.");
        $answer === false && !(\stream_get_meta_data($this->lifeline)['timed_out'] ?? false) and $this->fail(
            'Trap closed the lifeline without taking it.',
        );
        $this->fail(
            "Trap did not take the lifeline within {$timeout} s, as when " . '`$command` does not pass `--lifeline` on:'
            . ' pass `stopWithParent: false` to run it without one.',
        );
    }

    /**
     * Whether Trap printed that it listens on the port; it does so once the port is bound.
     */
    private function hasBound(): bool
    {
        return \preg_match('/Server started on \S+:' . $this->port . '\b/', $this->output()) === 1;
    }

    /**
     * @throws StartFailed
     */
    private function fail(string $message, ?\Throwable $previous = null): never
    {
        $this->terminate();

        throw new StartFailed($message, $this->output(), $previous);
    }

    /**
     * Ends the process and keeps the output, removing a temporary file.
     */
    private function terminate(): void
    {
        $process = $this->process;
        if ($process === null) {
            return;
        }
        $this->process = null;

        if (\proc_get_status($process)['running']) {
            if (\PHP_OS_FAMILY === 'Windows') {
                // proc_terminate() would leave the children of a wrapper, as of a .bat command, alive
                \exec("taskkill /F /T /PID {$this->pid} 2>NUL");
            } else {
                \proc_terminate($process, 15);
                $deadline = \microtime(true) + 2.0;
                while (\proc_get_status($process)['running'] && \microtime(true) < $deadline) {
                    \usleep(20_000);
                }
                \proc_get_status($process)['running'] and \proc_terminate($process, 9);
            }
        }
        \proc_close($process);
        // Only now: Trap would print that this process is gone on its way out
        $lifeline = $this->lifeline;
        $this->lifeline = null;
        \is_resource($lifeline) and \fclose($lifeline);
        $this->lifelineSocket = null;

        $this->output = $this->readOutput($this->outputFile);
        $this->removeOutput and $this->remove($this->outputFile);
    }
}
