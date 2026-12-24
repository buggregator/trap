<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A span of a {@see TraceTree}: a Sentry span, an OpenTelemetry span, or a transaction other than the root, where a
 * request entered another service. The lookups of a {@see TraceTree} give the root transaction as a span too.
 *
 * @see spec/mcp/tools/trace_get.md#format-spans
 */
final class Span
{
    /**
     * @internal Built by the client.
     *
     * @param non-empty-string $spanId
     * @param string|null $parentSpanId The parent, which may not be in the trace.
     * @param string|null $description The SQL or the URL of a Sentry span; the name of an OpenTelemetry span.
     * @param string|null $status As sent, which differs between Sentry and OpenTelemetry: {@see $isError} tells a
     *        failure of either.
     * @param float|null $startOffsetMs From the start of the root transaction, negative for a span that started
     *        before it; from the earliest start of the trace while no root has arrived. Null for an unknown start.
     * @param float|null $durationMs Null for an unknown start or end.
     * @param 'sentry'|'otel'|string $source
     * @param array<array-key, mixed>|null $attributes Null when the span has none.
     * @param bool $isTransaction A transaction: the span where a request entered another service.
     * @param string|null $transactionId Of a transaction.
     * @param 'db'|'http'|'cache'|'queue'|'unknown'|string|null $peerType What the span called; null for a
     *        transaction.
     * @param string|null $peerAddress The host it called, as `mysql:3306`.
     */
    public function __construct(
        public readonly string $spanId,
        public readonly ?string $parentSpanId,
        public readonly ?string $op,
        public readonly ?string $description,
        public readonly ?string $status,
        public readonly ?float $startOffsetMs,
        public readonly ?float $durationMs,
        public readonly bool $isError,
        public readonly string $source,
        public readonly ?string $serviceName,
        public readonly ?array $attributes,
        public readonly bool $isTransaction,
        public readonly ?string $transactionId,
        public readonly ?string $peerType,
        public readonly ?string $peerAddress,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data A span of `trace_get` with `format: spans`.
     *
     * @throws McpException
     */
    public static function fromArray(array $data): self
    {
        $where = 'a span';
        $spanId = Data::string($data, 'span_id', $where);
        $spanId === '' and throw new ProtocolError('A span has an empty `span_id`.');

        return new self(
            $spanId,
            Data::optionalString($data, 'parent_span_id', $where),
            Data::optionalString($data, 'op', $where),
            Data::optionalString($data, 'description', $where),
            Data::optionalString($data, 'status', $where),
            Data::optionalFloat($data, 'start_offset_ms', $where),
            Data::optionalFloat($data, 'duration_ms', $where),
            Data::bool($data, 'is_error', $where),
            Data::string($data, 'source', $where),
            Data::optionalString($data, 'service_name', $where),
            Data::optionalArray($data, 'attributes', $where),
            Data::bool($data, 'is_transaction', $where, false),
            Data::optionalString($data, 'transaction_id', $where),
            Data::optionalString($data, 'peer_type', $where),
            Data::optionalString($data, 'peer_address', $where),
        );
    }
}
