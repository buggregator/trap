<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

/**
 * What a trace holds besides its spans, of the projects asked for: its Sentry errors and its log lines of every
 * source, by the trace ID they carry.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Mcp
 */
final class TraceCounts
{
    /**
     * @param int<0, max> $exceptions
     * @param int<0, max> $errorLogs Log lines of the `error` and `fatal` levels.
     * @param int<0, max> $logs Log lines of any level.
     */
    public function __construct(
        public readonly int $exceptions = 0,
        public readonly int $errorLogs = 0,
        public readonly int $logs = 0,
    ) {}

    /**
     * @param int<0, max> $exceptions
     * @param int<0, max> $errorLogs
     * @param int<0, max> $logs
     */
    public function add(int $exceptions, int $errorLogs, int $logs): self
    {
        return new self($this->exceptions + $exceptions, $this->errorLogs + $errorLogs, $this->logs + $logs);
    }
}
