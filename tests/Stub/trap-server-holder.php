<?php

/**
 * A test suite that starts a Trap and dies without running its shutdown: it prints the port and the PID of Trap, then
 * waits to be killed.
 *
 * Usage: php trap-server-holder.php <stopWithParent: 1 or 0> [<output file>]
 */

declare(strict_types=1);

use Buggregator\Trap\Client\Mcp\TrapServer;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $argv */
$trap = TrapServer::start(outputFile: $argv[2] ?? null, stopWithParent: ($argv[1] ?? '1') === '1');
/** @var int $pid */
$pid = (new \ReflectionProperty(TrapServer::class, 'pid'))->getValue($trap);
echo "{$trap->port} {$pid}\n";

while (true) {
    \sleep(1);
}
