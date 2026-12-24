<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * The root of a {@see TraceTree}: a Sentry transaction, or the entry span of an OpenTelemetry service.
 *
 * @see spec/mcp/tools/traces_list.md#the-root-of-a-trace
 */
final class Transaction
{
    /**
     * @internal Built by the client.
     *
     * @param non-empty-string $id
     * @param string $status As sent.
     * @param float|null $timestamp When it started: Unix seconds, the microseconds as the fraction.
     * @param float|null $endTimestamp When it ended.
     * @param float|null $durationMs Of the root alone.
     * @param list<string> $sources Of the whole trace, `sentry` first.
     * @param string|null $spanId The ID it has as a span: its children name it as their parent.
     * @param 'sentry'|'otel'|string $source
     * @param string|null $profileUuid The `uuid` of the profiler event of the transaction.
     * @param bool $isError Failed, as the server judges a span.
     * @param string|null $parentSpanId Not null when the root continues a remote call.
     * @param array<array-key, mixed>|null $attributes Null when it has none.
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $transactionName,
        public readonly ?string $op,
        public readonly string $status,
        public readonly ?float $timestamp,
        public readonly ?float $endTimestamp,
        public readonly ?float $durationMs,
        public readonly array $sources,
        public readonly ?string $spanId,
        public readonly string $source,
        public readonly ?string $serviceName,
        public readonly ?string $profileUuid,
        public readonly bool $isError,
        public readonly ?string $parentSpanId,
        public readonly ?array $attributes,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data The `transaction` of `trace_get` with `format: spans`.
     *
     * @throws McpException
     */
    public static function fromArray(array $data): self
    {
        $where = 'the transaction of a trace';
        $id = Data::string($data, 'id', $where);
        $id === '' and throw new ProtocolError('The transaction of a trace has an empty `id`.');

        return new self(
            $id,
            Data::optionalString($data, 'transaction_name', $where),
            Data::optionalString($data, 'op', $where),
            Data::string($data, 'status', $where),
            Data::optionalFloat($data, 'timestamp', $where),
            Data::optionalFloat($data, 'end_timestamp', $where),
            Data::optionalFloat($data, 'duration_ms', $where),
            Data::strings($data, 'sources', $where),
            Data::optionalString($data, 'span_id', $where),
            Data::string($data, 'source', $where),
            Data::optionalString($data, 'service_name', $where),
            Data::optionalString($data, 'profile_uuid', $where),
            Data::bool($data, 'is_error', $where),
            Data::optionalString($data, 'parent_span_id', $where),
            Data::optionalArray($data, 'attributes', $where),
        );
    }
}
