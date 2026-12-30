<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * The server implements no version of the HTTP API the client reads: `api.version` of `GET /api/settings` is missing
 * or another one, as of a Buggregator Server or of a Trap older or newer than the client.
 */
final class UnsupportedServer extends \RuntimeException implements ApiException {}
