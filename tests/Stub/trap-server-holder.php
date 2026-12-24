<?php

/**
 * A test suite that starts a Trap and dies without running its shutdown: it prints the port and the PID of Trap, the
 * PID of a child it started after Trap or 0, and whether the lifeline keeps from such a child (1 or 0), then waits
 * to be killed.
 *
 * Usage: php trap-server-holder.php <stopWithParent: 1 or 0> [<output file or empty> [child]]
 */

declare(strict_types=1);

use Buggregator\Trap\Client\Mcp\TrapServer;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $argv */
$trap = TrapServer::start(outputFile: ($argv[2] ?? '') ?: null, stopWithParent: ($argv[1] ?? '1') === '1');
/** @var int $pid */
$pid = (new \ReflectionProperty(TrapServer::class, 'pid'))->getValue($trap);
$uninherited = (new \ReflectionProperty(TrapServer::class, 'lifelineSocket'))->getValue($trap) !== null ? 1 : 0;
// As an application server the suite starts after Trap; it outlives the suite
$child = ($argv[3] ?? '') === 'child'
    ? \proc_open(
        ['sleep', '60'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    )
    : null;
$childPid = \is_resource($child) ? \proc_get_status($child)['pid'] : 0;
echo "{$trap->port} {$pid} {$childPid} {$uninherited}\n";

while (true) {
    \sleep(1);
}
