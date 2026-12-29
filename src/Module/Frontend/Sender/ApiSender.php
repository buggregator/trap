<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Sender;

use Buggregator\Trap\Module\Frontend\Config\Api as Config;
use Buggregator\Trap\Module\Frontend\Http\Api;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Sender;
use Buggregator\Trap\Server\Sender\ConsumesEvents;
use Buggregator\Trap\Server\Sender\HttpEndpoint;
use Buggregator\Trap\Server\Sender\ObservesHttpHost;

/**
 * Serves the HTTP API, see {@see Api}: on every port Trap takes HTTP on, or on the one of {@see Config::$port}.
 * Every run has it, so the events are always kept for it.
 *
 * @internal
 */
final class ApiSender implements Sender, ConsumesEvents, ObservesHttpHost
{
    /** @var int<1, 65535>|null */
    private readonly ?int $port;

    /**
     * @throws \InvalidArgumentException For a port that is no number of 1-65535.
     */
    public function __construct(
        private readonly Api $api,
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
        $port = $config->port === null ? null : (int) $config->port;
        if ($port !== null && ($port < 1 || $port > 65535 || (string) $port !== $config->port)) {
            throw new \InvalidArgumentException(\sprintf(
                'Invalid HTTP API port `%s`. It must be a number in range 1-65535.',
                (string) $config->port,
            ));
        }

        $this->port = $port;
    }

    #[\Override]
    public function send(iterable $frames): void {}

    /**
     * Warns when anyone who reaches a port can read the events: the API asks for no token.
     */
    #[\Override]
    public function listensOn(string $host): void
    {
        HttpEndpoint::isLoopback($host) or $this->logger->warning(
            'HTTP API: %s listens beyond the loopback: anyone who reaches it can read and delete the caught events,'
            . ' and drive the Xdebug debugger when it runs. The API asks for no token.%s',
            $this->port === null ? "each port of Trap on $host" : HttpEndpoint::url($host, $this->port),
            $this->port === null ? ' `--api=<port>` keeps it to one port.' : '',
        );
    }

    #[\Override]
    public function httpEndpoint(): HttpEndpoint
    {
        return new HttpEndpoint(
            port: $this->port,
            host: $this->port === null ? null : $this->config->host,
            middlewares: [$this->api],
            handlers: [],
        );
    }
}
