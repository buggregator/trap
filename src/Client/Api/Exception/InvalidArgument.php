<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * The server refused the parameters of a request: kind `invalid_argument`.
 */
final class InvalidArgument extends RequestFailed {}
