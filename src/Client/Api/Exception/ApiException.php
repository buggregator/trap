<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * Marks every exception the client throws for what the server or the connection did.
 *
 * A mistake in the calling code, as an empty filter or a terminal method the query can't run, is a
 * `\InvalidArgumentException` or a `\LogicException` instead.
 */
interface ApiException extends \Throwable {}
