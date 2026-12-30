<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

/**
 * Bounds the contract sets on a server.
 *
 * @internal
 */
final class Limits
{
    /** Seconds a server may spend on the check of a list, a wait or a delete beyond the wait it is asked for. */
    public const SCAN = 10.0;

    /** Seconds one request of a wait waits at most. */
    public const WAIT = 50.0;
}
