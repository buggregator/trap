<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Config;

use Buggregator\Trap\Server\Application\Config\Internal\Attribute\Env;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InflectableConfig;

/**
 * The lifeline of the process that started Trap, see {@see \Buggregator\Trap\Server\Lifelines}.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
#[InflectableConfig]
final class Lifeline
{
    /**
     * The token a connection presents to become a lifeline; empty turns lifelines off.
     */
    #[Env('TRAP_LIFELINE')]
    public string $token = '';
}
