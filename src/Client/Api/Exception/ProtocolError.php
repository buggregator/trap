<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * An answer the client can't read: no JSON where it should be, or JSON without a field the contract gives.
 */
final class ProtocolError extends \RuntimeException implements ApiException {}
