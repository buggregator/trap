<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Stub;

/**
 * Another tool with the old name of {@see RenamedEchoTool}.
 */
final class SameOldNameTool extends RenamedEchoTool
{
    public function name(): string
    {
        return 'same_old';
    }
}
