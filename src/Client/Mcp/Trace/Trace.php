<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Check;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A trace as a row of `traces_list`: its root and its counts. {@see tree()} reads its spans.
 *
 * The methods that call the server go through the client the row came from, with its timeout.
 *
 * @see spec/mcp/tools/traces_list.md#output
 */
final class Trace
{
    /**
     * @internal Built by the client: a test that needs a row gets it through a fake transport.
     *
     * @param non-empty-string $traceId
     * @param string|null $transactionId The root transaction; null while none has arrived.
     * @param string|null $transactionName The name of the root; of the earliest span while no transaction has
     *        arrived.
     * @param string $status `error` when {@see $errorCount} is above 0, else {@see $rootStatus}, `ok` when that is
     *        empty.
     * @param string $rootStatus The status of the root as sent; empty when it sent none.
     * @param float|null $timestamp When the root started: Unix seconds, the microseconds as the fraction.
     * @param float $updatedTimestamp The latest change of the trace: a span, a transaction, a change of its counts.
     * @param float|null $durationMs From the earliest start to the latest end of any span.
     * @param list<string> $services In the order they started.
     * @param list<string> $sources `sentry`, `otel`.
     * @param list<string> $projects
     * @param int $errorCount {@see $failedSpans} + {@see $exceptions} + {@see $errorLogs}.
     * @param int $exceptions The Sentry errors of the trace.
     * @param int $errorLogs The log lines of the trace of the level `error` or `fatal`, of every source.
     * @param int $nPlusOneCount The groups of repeated queries.
     * @param non-empty-string|null $project The single project of the query the row came from: the row covers that
     *        part of the trace, and so do {@see tree()} and {@see read()}.
     */
    public function __construct(
        public readonly string $traceId,
        public readonly ?string $transactionId,
        public readonly ?string $transactionName,
        public readonly ?string $op,
        public readonly string $status,
        public readonly string $rootStatus,
        public readonly ?float $timestamp,
        public readonly float $updatedTimestamp,
        public readonly ?float $durationMs,
        public readonly array $services,
        public readonly array $sources,
        public readonly array $projects,
        public readonly int $spanCount,
        public readonly int $errorCount,
        public readonly int $failedSpans,
        public readonly int $exceptions,
        public readonly int $errorLogs,
        public readonly int $nPlusOneCount,
        private readonly Caller $client,
        private readonly ?string $project = null,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data A trace of `traces_list` or `traces_wait`.
     * @param non-empty-string|null $project
     *
     * @throws McpException
     */
    public static function fromArray(array $data, Caller $client, ?string $project = null): self
    {
        $where = 'a trace';
        $traceId = Data::string($data, 'trace_id', $where);
        $traceId === '' and throw new ProtocolError('A trace has an empty `trace_id`.');

        return new self(
            $traceId,
            Data::optionalString($data, 'transaction_id', $where),
            Data::optionalString($data, 'transaction_name', $where),
            Data::optionalString($data, 'op', $where),
            Data::string($data, 'status', $where),
            Data::string($data, 'root_status', $where),
            Data::optionalFloat($data, 'timestamp', $where),
            Data::float($data, 'updated_timestamp', $where),
            Data::optionalFloat($data, 'duration_ms', $where),
            Data::strings($data, 'services', $where),
            Data::strings($data, 'sources', $where),
            Data::strings($data, 'projects', $where),
            Data::int($data, 'span_count', $where),
            Data::int($data, 'error_count', $where),
            Data::int($data, 'failed_spans', $where),
            Data::int($data, 'exceptions', $where),
            Data::int($data, 'error_logs', $where),
            Data::int($data, 'n_plus_one_count', $where),
            $client,
            $project,
        );
    }

    /**
     * The spans, errors and repeated queries of the trace.
     *
     * @param int $maxSpans The most spans, the earliest first: 1 to 2 000. A tree cut there has
     *        {@see TraceTree::$spansOmitted}.
     *
     * @throws NotFound The trace is gone: pushed out by newer ones, or cleared.
     * @throws McpException
     */
    public function tree(int $maxSpans = 2_000): TraceTree
    {
        return TraceTree::get($this->client, $this->traceId, $this->project, $maxSpans);
    }

    /**
     * The trace as text to read: a header line, the findings, the tree of its spans. The layout is no contract.
     *
     * @param int $maxLength The length to cut the text at, 100 or more.
     *
     * @throws NotFound The trace is gone.
     * @throws McpException
     */
    public function read(int $maxLength = 50_000): string
    {
        $arguments = [
            'trace_id' => $this->traceId,
            'max_length' => Check::range($maxLength, 100, \PHP_INT_MAX, 'maxLength'),
        ];
        $this->project === null or $arguments['project'] = $this->project;

        return $this->client->call('trace_get', $arguments)->text();
    }

    /**
     * @return array<string, mixed> The data of the row, without the client it came from.
     */
    public function __debugInfo(): array
    {
        return [
            'traceId' => $this->traceId,
            'transactionId' => $this->transactionId,
            'transactionName' => $this->transactionName,
            'op' => $this->op,
            'status' => $this->status,
            'rootStatus' => $this->rootStatus,
            'timestamp' => $this->timestamp,
            'updatedTimestamp' => $this->updatedTimestamp,
            'durationMs' => $this->durationMs,
            'services' => $this->services,
            'sources' => $this->sources,
            'projects' => $this->projects,
            'spanCount' => $this->spanCount,
            'errorCount' => $this->errorCount,
            'failedSpans' => $this->failedSpans,
            'exceptions' => $this->exceptions,
            'errorLogs' => $this->errorLogs,
            'nPlusOneCount' => $this->nPlusOneCount,
        ];
    }
}
