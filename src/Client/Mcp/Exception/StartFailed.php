<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * {@see \Buggregator\Trap\Client\Mcp\TrapServer} found its port taken, or the Trap it started exited, did not answer
 * in time, or something else answered on its port. The process is stopped already.
 */
final class StartFailed extends \RuntimeException implements McpException
{
    /**
     * @param string $output What Trap printed, without color codes; also at the end of the message.
     */
    public function __construct(
        string $message,
        public readonly string $output,
        ?\Throwable $previous = null,
    ) {
        $trimmed = \trim($output);
        parent::__construct($trimmed === '' ? "{$message} Trap printed nothing." : "{$message} Trap printed:\n{$trimmed}", 0, $previous);
    }
}
