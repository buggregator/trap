<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api;

/**
 * What the server told of itself in `GET /api/settings`.
 */
final class ServerInfo
{
    /**
     * @internal Built by the client.
     *
     * @param string $version The version of Trap: for messages, not to branch on; empty when it told none.
     * @param non-empty-string $apiVersion The version of the HTTP API the server implements, `api.version`.
     */
    public function __construct(
        public readonly string $version,
        public readonly string $apiVersion,
    ) {}
}
