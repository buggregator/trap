<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Stacks;

/**
 * A limit of a profile is passed: of its samples, frames, lines or functions. The text read before makes a whole
 * profile, and a trace followed as it grows starts the next one where it ends.
 *
 * @internal
 */
final class ProfileFull extends \InvalidArgumentException {}
