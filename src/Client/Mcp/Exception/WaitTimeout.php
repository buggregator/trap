<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * `waitFor()` ran out of time before enough items came. It carries what did come; its message names them, built
 * without another call.
 *
 * @template-covariant T of object
 */
final class WaitTimeout extends \RuntimeException implements McpException
{
    /**
     * @internal Thrown by the client.
     *
     * @param float $timeout The budget that ran out, in seconds.
     * @param list<T> $matched The items that passed, fewer than asked.
     * @param list<T> $rejected The items `until` turned down.
     * @param \Closure(): string $stream Reads what else came since the mark.
     */
    public function __construct(
        string $message,
        public readonly float $timeout,
        public readonly array $matched,
        public readonly array $rejected,
        private readonly \Closure $stream,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The message, and one page of the whole stream since the mark, without the filter: shows what came instead.
     * Calls the server; a failure of that call goes into the text.
     */
    public function describe(): string
    {
        return $this->getMessage() . "\n" . ($this->stream)();
    }
}
