<?php

/**
 * A wrapper of `bin/trap` that drops the `--lifeline` option, as a wrapper that passes on only the options it knows.
 */

declare(strict_types=1);

/** @var list<string> $argv */
$argv = \array_values(\array_filter($argv, static fn(string $arg): bool => !\str_starts_with($arg, '--lifeline')));
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = \count($argv);

require \dirname(__DIR__, 2) . '/bin/trap';
