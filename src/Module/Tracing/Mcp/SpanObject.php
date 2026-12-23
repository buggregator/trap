<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\Transaction;

/**
 * A span of `trace_get` with `format: spans`, the fields of a span of the trace page of the web UI, which the span
 * conditions of `traces_list` match too. A transaction is the span where a request entered its service.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Mcp
 *
 * @psalm-type SpanJson = array{
 *     span_id: non-empty-string,
 *     parent_span_id: string|null,
 *     op: non-empty-string|null,
 *     description: string,
 *     status: string,
 *     start_offset_ms: float|null,
 *     duration_ms: float|null,
 *     is_error: bool,
 *     source: 'sentry'|'otel',
 *     service_name: string|null,
 *     peer_type: 'db'|'http'|'cache'|'queue'|'unknown'|null,
 *     peer_address: string|null,
 *     attributes: array<array-key, mixed>|null,
 *     is_transaction?: true,
 *     transaction_id?: non-empty-string,
 * }
 */
final class SpanObject
{
    /**
     * @param float|null $base Unix seconds the offsets count from; null for no offsets.
     *
     * @return SpanJson
     */
    public static function of(Span|Transaction $node, ?float $base): array
    {
        $span = [
            'span_id' => $node instanceof Transaction ? self::spanId($node) : $node->spanId,
            'parent_span_id' => $node->parentSpanId,
            'op' => $node->op === '' ? null : $node->op,
            'description' => $node instanceof Transaction ? $node->name : $node->description,
            'status' => $node->status,
            'start_offset_ms' => $base === null || $node->start === null
                ? null
                : \round(($node->start - $base) * 1000.0, 3),
            'duration_ms' => TraceSummary::milliseconds($node->start, $node->end),
            'is_error' => $node->isError(),
            'source' => $node->source->value,
            'service_name' => $node->service === '' ? null : $node->service,
            'peer_type' => $node instanceof Span ? $node->peer->type : null,
            'peer_address' => $node instanceof Span ? $node->peer->address : null,
            'attributes' => self::attributes($node),
        ];

        return $node instanceof Transaction
            ? $span + ['is_transaction' => true, 'transaction_id' => $node->id]
            : $span;
    }

    /**
     * @return array<array-key, mixed>|null Null for none: an empty PHP array would be a JSON list.
     */
    public static function attributes(Span|Transaction $node): ?array
    {
        return $node->attributes === [] ? null : $node->attributes;
    }

    /**
     * @return non-empty-string The span ID of a transaction; its own ID when the SDK sent none.
     */
    public static function spanId(Transaction $transaction): string
    {
        return $transaction->spanId === null || $transaction->spanId === '' ? $transaction->id : $transaction->spanId;
    }
}
