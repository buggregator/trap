<?php

/**
 * Stands in for Trap: prints the options and the variables it was started with as one JSON line, then waits without
 * listening, so the start fails once its timeout runs out.
 */

declare(strict_types=1);

$env = [];
foreach (['TRAP_TCP_PORTS', 'TRAP_TCP_HOST', 'TRAP_MCP_TOKEN', 'TRAP_UI_PORT', 'TRAP_ECHO'] as $name) {
    $env[$name] = \getenv($name);
}

echo \json_encode(['argv' => \array_slice($argv, 1), 'env' => $env], \JSON_THROW_ON_ERROR), "\n";
\sleep(30);
