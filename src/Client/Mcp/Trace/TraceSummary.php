<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * The status and the counts of a whole trace, as its {@see Trace} row has them.
 */
final class TraceSummary
{
    /**
     * @internal Built by the client.
     *
     * @param string $status `error` when {@see $errorCount} is above 0, else the status of the root,
     *        `ok` when it sent none.
     * @param int $spanCount The spans and the transactions.
     * @param int $errorCount {@see $failedSpans} + {@see $exceptions} + {@see $errorLogs}.
     * @param int $exceptions The Sentry errors of the trace.
     * @param int $errorLogs The log lines of the trace of the level `error` or `fatal`, of every source.
     */
    public function __construct(
        public readonly string $status,
        public readonly int $spanCount,
        public readonly int $errorCount,
        public readonly int $failedSpans,
        public readonly int $exceptions,
        public readonly int $errorLogs,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data
     *
     * @throws McpException
     */
    public static function fromArray(array $data): self
    {
        $where = 'the summary of a trace';

        return new self(
            Data::string($data, 'status', $where),
            Data::int($data, 'span_count', $where),
            Data::int($data, 'error_count', $where),
            Data::int($data, 'failed_spans', $where),
            Data::int($data, 'exceptions', $where),
            Data::int($data, 'error_logs', $where),
        );
    }
}
