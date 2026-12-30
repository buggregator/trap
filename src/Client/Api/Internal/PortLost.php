<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

/**
 * The cause of a {@see \Buggregator\Trap\Client\Api\Exception\StartFailed} when another process holds the port, so
 * a port picked as free is worth replacing.
 *
 * @internal
 */
final class PortLost extends \RuntimeException {}
