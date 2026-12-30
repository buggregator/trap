<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

/**
 * What `GET /api/settings` told: the versions of the server and of its HTTP API.
 *
 * @internal
 */
final class Settings
{
    /**
     * @param string $version The version of Trap, empty when it told none.
     * @param non-empty-string $api `api.version`, one the client reads.
     */
    public function __construct(
        public readonly string $version,
        public readonly string $api,
    ) {}
}
