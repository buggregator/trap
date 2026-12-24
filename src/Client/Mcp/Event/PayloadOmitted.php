<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Event;

/**
 * Why a {@see Payload} came without its data: the payload is larger than the server sends.
 */
final class PayloadOmitted
{
    /**
     * @internal Built by the client.
     *
     * @param string $reason `too_large`.
     * @param int $size Bytes of the payload's JSON.
     * @param int $limit The most bytes the server sends.
     */
    public function __construct(
        public readonly string $reason,
        public readonly int $size,
        public readonly int $limit,
    ) {}
}
