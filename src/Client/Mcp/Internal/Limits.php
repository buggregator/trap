<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * Bounds the contract sets on a server.
 *
 * @see spec/mcp/conventions.md#reading-a-stream
 *
 * @internal
 */
final class Limits
{
    /** Seconds a server spends at most on the check of a `*_list`, `*_wait` or `events_clear` call. */
    public const SCAN = 10.0;

    /** Seconds one `*_wait` call waits at most. */
    public const WAIT = 50.0;
}
