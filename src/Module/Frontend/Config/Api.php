<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Config;

use Buggregator\Trap\Server\Application\Config\Internal\Attribute\Env;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InflectableConfig;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InputOption;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\XPath;
use Buggregator\Trap\Server\Sender\HttpEndpoint;

/**
 * @internal
 */
#[InflectableConfig]
final class Api
{
    /**
     * The one port the HTTP API answers on, listened on if Trap does not already; null for every port Trap takes
     * HTTP on. The port of the web UI has it either way. A number, checked by its sender.
     */
    #[Env('TRAP_API_PORT')]
    #[InputOption('api')]
    #[XPath('/trap/api/@port')]
    public ?string $port = null;

    /**
     * @var non-empty-string|null The host of {@see self::$port} when it is no TCP port; null when not set, see
     *      {@see HttpEndpoint::__construct()}. Unused without the port.
     */
    #[Env('TRAP_API_HOST')]
    #[XPath('/trap/api/@host')]
    public ?string $host = null;
}
