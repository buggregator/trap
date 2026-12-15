<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

/**
 * A tool the MCP clients list with `tools/list` and run with `tools/call`.
 *
 * @internal
 */
interface Tool
{
    /**
     * Unique among the tools: letters, digits, `_`, `-` and `.`.
     *
     * @return non-empty-string
     */
    public function name(): string;

    /**
     * Human-readable name.
     */
    public function title(): string;

    /**
     * What the tool does and when to use it: the model reads it to choose the tool.
     */
    public function description(): string;

    /**
     * JSON Schema of the arguments, with `type: object`. Use `new \stdClass()` for an empty JSON object,
     * such as no `properties`: an empty array is encoded as a JSON list.
     *
     * @return array<non-empty-string, mixed>
     */
    public function inputSchema(): array;

    /**
     * JSON Schema of the object {@see self::call()} returns, with `type: object`; null for a text result.
     * Clients may validate the structured result against it.
     *
     * @return array<non-empty-string, mixed>|null
     */
    public function outputSchema(): ?array;

    /**
     * Hints on the behavior: `readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`.
     *
     * @return array<non-empty-string, bool>
     */
    public function annotations(): array;

    /**
     * An exception is reported to the client as a failed tool call with its message, so the model can react.
     *
     * @param array<array-key, mixed> $arguments Not validated against {@see self::inputSchema()}, except that
     *        with `additionalProperties: false` the call fails before this on an argument it doesn't declare.
     *
     * @return string|array<array-key, mixed>|ToolResult Text of the result, or a JSON object: sent as structured content,
     *         and as its JSON text to clients of 2025-03-26 or with `TRAP_MCP_CONTENT_JSON`. An empty array is
     *         an empty object; a list fails the call. A {@see ToolResult} adds items to `content`.
     */
    public function call(array $arguments): string|array|ToolResult;
}
