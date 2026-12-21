<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * What a successful `initialize` told.
 *
 * @internal
 */
final class Handshake
{
    public function __construct(
        public readonly string $protocolVersion,
        public readonly string $contract,
        public readonly string $serverName,
        public readonly string $serverVersion,
        public readonly ?string $sessionId,
    ) {}
}
