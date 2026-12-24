<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A group of repeated queries of a trace: the same query run again and again in one transaction, the N+1 pattern.
 */
final class NPlusOneGroup
{
    /**
     * @internal Built by the client.
     *
     * @param string $query The query with its values as `?`.
     * @param int $count The spans of the query, 2 or more.
     * @param float $totalMs Their summed duration.
     * @param string|null $origin Where in the code, as `src/Checkout/PriceCalculator.php:31`, when the spans tell it.
     * @param list<string> $spanIds
     */
    public function __construct(
        public readonly ?string $transactionId,
        public readonly string $query,
        public readonly int $count,
        public readonly float $totalMs,
        public readonly ?string $origin,
        public readonly array $spanIds,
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
        $where = 'a group of repeated queries';

        return new self(
            Data::optionalString($data, 'transaction_id', $where),
            Data::string($data, 'query', $where),
            Data::int($data, 'count', $where),
            Data::float($data, 'total_ms', $where),
            Data::optionalString($data, 'origin', $where),
            Data::strings($data, 'span_ids', $where),
        );
    }
}
