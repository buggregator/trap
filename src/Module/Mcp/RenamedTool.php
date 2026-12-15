<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

/**
 * A tool the MCP contract renamed: its old name stays a route to it.
 *
 * @internal
 */
interface RenamedTool extends Tool
{
    public function oldRoute(): OldRoute;
}
