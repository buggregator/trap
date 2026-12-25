<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

use Buggregator\Trap\Server\Application\Module\Module;

/**
 * A module whose events can mean that the application failed.
 *
 * @internal
 */
interface ProvidesFailures extends Module
{
    /**
     * @return array<non-empty-string, class-string<FailureDetector>> By the name `include` of
     *         `GET /api/assert/no-errors` gives the kind of failure, as Buggregator Server names it.
     */
    public function failureDetectors(): array;
}
