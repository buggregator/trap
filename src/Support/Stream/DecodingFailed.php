<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support\Stream;

/**
 * Data in a content coding is corrupted, truncated, or in another coding.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class DecodingFailed extends \UnexpectedValueException {}
