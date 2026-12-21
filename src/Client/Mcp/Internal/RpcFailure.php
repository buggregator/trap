<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * A JSON-RPC error answer, for the caller to turn into the exception its method calls for.
 *
 * @internal
 */
final class RpcFailure extends \RuntimeException
{
    public function __construct(
        string $message,
        int $code,
        public readonly mixed $data = null,
    ) {
        parent::__construct($message, $code);
    }
}
