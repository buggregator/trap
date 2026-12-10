<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Stub;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;

/**
 * Returns its arguments; its old name `old_renamed` takes `old` for `new` and wraps the result in `was`.
 */
class RenamedEchoTool implements RenamedTool
{
    public function name(): string
    {
        return 'renamed';
    }

    public function oldRoute(): OldRoute
    {
        return new OldRoute('old_renamed', ['old' => 'new'], static fn(array $result): array => ['was' => $result]);
    }

    public function title(): string
    {
        return 'Renamed';
    }

    public function description(): string
    {
        return 'Returns the arguments.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['new' => ['type' => 'string']], 'additionalProperties' => false];
    }

    public function outputSchema(): ?array
    {
        return ['type' => 'object'];
    }

    public function annotations(): array
    {
        return [];
    }

    public function call(array $arguments): string|array
    {
        return $arguments;
    }
}
