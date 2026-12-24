<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

/**
 * A frame of the stack trace of a {@see RelatedError}.
 */
final class ErrorFrame
{
    /**
     * @internal Built by the client.
     */
    public function __construct(
        public readonly string $file,
        public readonly ?int $line,
        public readonly ?string $function,
    ) {}
}
