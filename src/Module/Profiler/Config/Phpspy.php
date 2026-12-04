<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Config;

use Buggregator\Trap\Module\Profiler\FilesObserver\Phpspy as Converter;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\Env;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InflectableConfig;
use Buggregator\Trap\Server\Config\Files\ObserverConfig;
use Buggregator\Trap\Server\Service\FilesObserver\FrameConverter;

/**
 * Observes a directory of phpspy and reli-prof traces, and builds the profile of a trace as it grows.
 *
 * The traces written before Trap started are skipped, unless they grow. The converter ends a profile itself,
 * see {@see self::$idleAfter}, so a trace is never abandoned.
 *
 * @internal
 */
#[InflectableConfig]
final class Phpspy extends ObserverConfig
{
    /** @var non-empty-string|null Path to the traces */
    #[Env('TRAP_PHPSPY_PATH')]
    public ?string $path = null;

    /** @var float|null Sampling period in seconds; without it, the timestamps of `phpspy -d t` give it */
    #[Env('TRAP_PHPSPY_PERIOD')]
    public ?float $period = null;

    /** @var class-string<FrameConverter>|null */
    public ?string $converterClass = Converter::class;

    public bool $skipOldFiles = true;
    public ?float $abandonAfter = null;

    /** Seconds a trace stays unchanged before its profile ends; a trace that grows after starts a new one. */
    public float $idleAfter = 10.0;

    /** Seconds between the updates of the profile of a growing trace, at least. */
    public float $updateInterval = 5.0;
}
