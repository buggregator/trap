<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * An asset past the size the server gives with `resources/read`: JSON-RPC `-32603` with `data.size` and
 * `data.limit`.
 */
final class TooLarge extends CallFailed
{
    /**
     * @param non-empty-string $target The URI of the asset.
     * @param int $size The size of the asset, in bytes; for an asset of unknown size Trap gives the bytes it read
     *        before it stopped, one past the limit.
     * @param int $limit The most the server reads, in bytes.
     */
    public function __construct(
        string $message,
        string $target,
        public readonly int $size,
        public readonly int $limit,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 'resources/read', $target, [], self::LIMIT_EXCEEDED, $previous);
    }
}
