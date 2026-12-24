<?php

/**
 * A wrapper of `bin/trap` that hands Trap another lifeline token than the one it got: Trap refuses the lifeline.
 */

declare(strict_types=1);

/** @var list<string> $argv */
$argv = \array_map(
    static fn(string $arg): string => \str_starts_with($arg, '--lifeline=') ? '--lifeline=another-token' : $arg,
    $argv,
);
$_SERVER['argv'] = $argv;

require \dirname(__DIR__, 2) . '/bin/trap';
