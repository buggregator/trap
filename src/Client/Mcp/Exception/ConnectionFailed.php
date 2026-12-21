<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * No answer, or an HTTP status the call can't go on with.
 *
 * Without a {@see $status} the server was not reached: the connection was refused, reset, or no answer came in
 * time ({@see $timedOut}).
 */
class ConnectionFailed extends \RuntimeException implements McpException
{
    /**
     * @param int|null $status The HTTP status of the answer; null when none came.
     * @param bool $timedOut Whether the connection or the answer took longer than the timeout.
     */
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly bool $timedOut = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Whether retrying later may help: no answer came, or a proxy answered `502`, `503` or `504` for a server
     * that is still starting.
     */
    public function isUnreachable(): bool
    {
        return $this->status === null || \in_array($this->status, [502, 503, 504], true);
    }
}
