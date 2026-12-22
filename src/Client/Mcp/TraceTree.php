<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Check;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A trace as its spans, errors and repeated queries: `trace_get` with `format: spans`.
 *
 * The root transaction is {@see $transaction}, not one of {@see $spans}, unless a span of the root's ID stands for
 * it there. The lookups treat the root as a span, as the `spans` condition of `traces_list` does.
 *
 * @see spec/mcp/tools/trace_get.md#format-spans
 */
final class TraceTree
{
    /** The statuses of a failed span, of Sentry and, in lower case, of OpenTelemetry. */
    private const FAILED = ['internal_error', 'unknown_error', 'error'];

    /**
     * @internal Built by the client.
     *
     * @param non-empty-string $traceId
     * @param float|null $durationMs Of the whole trace: from the earliest start to the latest end of any span.
     * @param Transaction|null $transaction The root; null while none has arrived.
     * @param list<Span> $spans The earliest start first, the spans of an unknown start last.
     * @param list<NPlusOneGroup> $nPlusOne
     * @param list<RelatedError> $relatedErrors The newest first.
     * @param int $relatedLogCount The log lines of the trace, of every source.
     * @param SpansOmitted|null $spansOmitted Set when the tree was cut at its `maxSpans`; the summary, the repeated
     *        queries and the related errors cover the whole trace all the same.
     */
    public function __construct(
        public readonly string $traceId,
        public readonly ?float $durationMs,
        public readonly ?Transaction $transaction,
        public readonly TraceSummary $summary,
        public readonly array $spans,
        public readonly array $nPlusOne,
        public readonly array $relatedErrors,
        public readonly int $relatedLogCount,
        public readonly ?SpansOmitted $spansOmitted,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data The `structuredContent` of `trace_get` with `format: spans`.
     *
     * @throws McpException
     */
    public static function fromArray(array $data): self
    {
        $where = 'the result of `trace_get`';
        $traceId = Data::string($data, 'trace_id', $where);
        $traceId === '' and throw new ProtocolError('`trace_get` returned an empty `trace_id`.');
        $transaction = Data::optionalArray($data, 'transaction', $where);
        $omitted = Data::optionalArray($data, 'spans_omitted', $where);

        return new self(
            $traceId,
            Data::optionalFloat($data, 'duration_ms', $where),
            $transaction === null ? null : Transaction::fromArray($transaction),
            TraceSummary::fromArray(Data::array($data, 'summary', $where)),
            \array_map(Span::fromArray(...), Data::objects($data, 'spans', $where)),
            \array_map(NPlusOneGroup::fromArray(...), Data::objects($data, 'n_plus_one', $where)),
            \array_map(RelatedError::fromArray(...), Data::objects($data, 'related_errors', $where)),
            Data::int($data, 'related_log_count', $where),
            $omitted === null ? null : new SpansOmitted(
                Data::string($omitted, 'reason', 'the omitted spans'),
                Data::int($omitted, 'count', 'the omitted spans'),
                Data::int($omitted, 'limit', 'the omitted spans'),
            ),
        );
    }

    /**
     * @internal
     *
     * @param non-empty-string|null $project Only the part of the trace sent to this project.
     *
     * @throws NotFound No such trace, or no part of it in the project.
     * @throws McpException
     */
    public static function get(Caller $client, string $traceId, ?string $project, int $maxSpans): self
    {
        $arguments = [
            'trace_id' => Check::string($traceId, 'traceId'),
            'format' => 'spans',
            'max_spans' => Check::range($maxSpans, 1, 2_000, 'maxSpans'),
        ];
        $project === null or $arguments['project'] = $project;

        return self::fromArray($client->structured('trace_get', $arguments));
    }

    /**
     * The root transaction; null while none has arrived.
     */
    public function root(): ?Transaction
    {
        return $this->transaction;
    }

    /**
     * The span of the ID, or the root transaction of it.
     */
    public function byId(string $spanId): Span|Transaction|null
    {
        foreach ($this->spans as $span) {
            if ($span->spanId === $spanId) {
                return $span;
            }
        }

        $root = $this->transaction;

        return $root instanceof Transaction && ($root->spanId ?? $root->id) === $spanId ? $root : null;
    }

    /**
     * The spans whose parent is the given span or transaction, in the order of {@see $spans}.
     *
     * @return list<Span>
     */
    public function children(Span|Transaction $parent): array
    {
        $id = $parent instanceof Span ? $parent->spanId : $parent->spanId ?? $parent->id;

        return \array_values(\array_filter(
            $this->spans,
            static fn(Span $span): bool => $span->parentSpanId === $id && $span->spanId !== $id,
        ));
    }

    /**
     * The first span that matches all the given fields, the root transaction first; null when none does.
     *
     * A value matches the whole field in any case, `*` standing for any characters. The root matches by its op, its
     * name as the description, and its service.
     *
     * @throws \InvalidArgumentException Without a field, or for an empty one.
     */
    public function find(?string $op = null, ?string $description = null, ?string $service = null): Span|Transaction|null
    {
        return $this->findAll($op, $description, $service)[0] ?? null;
    }

    /**
     * Every span that matches all the given fields, the root transaction first; see {@see find()}.
     *
     * @return list<Span|Transaction>
     *
     * @throws \InvalidArgumentException Without a field, or for an empty one.
     */
    public function findAll(?string $op = null, ?string $description = null, ?string $service = null): array
    {
        $patterns = [];
        foreach (['op' => $op, 'description' => $description, 'service' => $service] as $name => $value) {
            $value === null or $patterns[$name] = $this->pattern(Check::string($value, $name));
        }
        $patterns === [] and throw new \InvalidArgumentException('find() takes `op`, `description` or `service`.');

        $found = [];
        foreach ($this->nodes() as $node) {
            $fields = $node instanceof Span
                ? ['op' => $node->op, 'description' => $node->description, 'service' => $node->serviceName]
                : ['op' => $node->op, 'description' => $node->transactionName, 'service' => $node->serviceName];
            foreach ($patterns as $name => $pattern) {
                if ($fields[$name] === null || \preg_match($pattern, $fields[$name]) !== 1) {
                    continue 2;
                }
            }
            $found[] = $node;
        }

        return $found;
    }

    /**
     * The failed spans, the root transaction first when it failed.
     *
     * @return list<Span|Transaction>
     */
    public function errors(): array
    {
        return \array_values(\array_filter(
            $this->nodes(),
            static fn(Span|Transaction $node): bool => $node instanceof Span
                ? $node->isError
                : \in_array($node->status, self::FAILED, true),
        ));
    }

    /**
     * @param non-empty-string $value
     *
     * @return non-empty-string
     */
    private function pattern(string $value): string
    {
        $parts = \array_map(static fn(string $part): string => \preg_quote($part, '/'), \explode('*', $value));

        return '/^' . \implode('.*', $parts) . '$/isu';
    }

    /**
     * The root transaction, or the span of its ID that stands for it, then the other spans.
     *
     * @return list<Span|Transaction>
     */
    private function nodes(): array
    {
        $root = $this->transaction;
        if (!$root instanceof Transaction) {
            return $this->spans;
        }

        $rootId = $root->spanId ?? $root->id;
        foreach ($this->spans as $i => $span) {
            if ($span->spanId === $rootId) {
                $spans = $this->spans;
                unset($spans[$i]);

                return [$span, ...$spans];
            }
        }

        return [$root, ...$this->spans];
    }
}
