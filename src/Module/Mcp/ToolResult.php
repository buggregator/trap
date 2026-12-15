<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

/**
 * A structured result with items of `content` that are no copy of it, as the `resource_link` of each asset.
 *
 * @internal
 */
final class ToolResult
{
    /**
     * @param array<array-key, mixed> $structured The JSON object, sent as structured content.
     * @param list<array<non-empty-string, mixed>> $content Sent in `content` after the JSON copy, when there is one;
     *        not to a client of 2025-03-26, which has no such items.
     */
    public function __construct(
        public readonly array $structured,
        public readonly array $content = [],
    ) {}
}
