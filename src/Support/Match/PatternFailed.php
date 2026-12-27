<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support\Match;

/**
 * A regular expression of a client hit a PCRE limit on a text, as with nested quantifiers: the client simplifies it.
 *
 * @internal
 */
final class PatternFailed extends \RuntimeException {}
