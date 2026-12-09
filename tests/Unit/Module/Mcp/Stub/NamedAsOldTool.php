<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Stub;

use Buggregator\Trap\Module\Mcp\Tool;

/**
 * Its current name is the old one of {@see RenamedEchoTool}.
 */
final class NamedAsOldTool implements Tool
{
    public function name(): string
    {
        return 'old_renamed';
    }

    public function title(): string
    {
        return 'Named as old';
    }

    public function description(): string
    {
        return 'Does nothing.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object'];
    }

    public function outputSchema(): ?array
    {
        return null;
    }

    public function annotations(): array
    {
        return [];
    }

    public function call(array $arguments): string|array
    {
        return '';
    }
}
