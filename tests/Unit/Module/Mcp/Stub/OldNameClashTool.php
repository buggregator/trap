<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Stub;

use Buggregator\Trap\Module\Mcp\OldRoute;

/**
 * Its old name is the current one of {@see EchoTool}.
 */
final class OldNameClashTool extends RenamedEchoTool
{
    public function name(): string
    {
        return 'clash';
    }

    public function oldRoute(): OldRoute
    {
        return new OldRoute('echo');
    }
}
