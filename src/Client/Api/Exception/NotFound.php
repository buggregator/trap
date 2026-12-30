<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * No item of the given ID: deleted, pushed out by newer ones, or mistyped. Kind `not_found`.
 */
final class NotFound extends RequestFailed {}
