<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Config;

use Buggregator\Trap\Server\Application\Config\Internal\Attribute\Env;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InflectableConfig;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InputOption;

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
    #[InputOption('lifeline')]
    public string $token = '';

    /**
     * Seconds Trap waits for the first lifeline before it stops: the starter connects as soon as Trap listens, so
     * none by then means it died before it could. A minute outlasts a boot on a loaded machine many times over.
     */
    public float $wait = 60.0;
}
