<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * No answer, or an HTTP status the call can't go on with.
 *
 * Without a {@see $status} no answer came: the connection failed, broke, or the answer took too long
 * ({@see $timedOut}).
 */
class ConnectionFailed extends \RuntimeException implements McpException
{
    private readonly bool $unreachable;

    /**
     * @param int|null $status The HTTP status of the answer; null when none came.
     * @param bool $timedOut Whether the connection or the answer took longer than the timeout.
     * @param bool|null $unreachable Whether retrying later may help; by default when no answer came or the status
     *        is `502`, `503` or `504`.
     */
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly bool $timedOut = false,
        ?\Throwable $previous = null,
        ?bool $unreachable = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->unreachable = $unreachable ?? ($status === null || \in_array($status, [502, 503, 504], true));
    }

    /**
     * Whether retrying later may help: the connection was refused, reset or timed out, the host or network was
     * unreachable, a name lookup failed for now, or a proxy answered `502`, `503` or `504` for a server that is
     * still starting. A host name that is not known or a TLS failure is not. A name lookup that failed for now is
     * told from the English messages of glibc, musl and BSD only; elsewhere, as on Windows, it is not retryable.
     */
    public function isUnreachable(): bool
    {
        return $this->unreachable;
    }
}
