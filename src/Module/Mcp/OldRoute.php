<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

/**
 * The name a tool had before the MCP contract renamed it: a route to the same tool that takes the old arguments
 * and returns the old output. `tools/list` leaves it out, so agents see the new name only; code written for the
 * old name goes on working for a while, as the contract promises nothing longer.
 *
 * @internal
 */
final class OldRoute
{
    /**
     * @param non-empty-string $name
     * @param array<non-empty-string, non-empty-string> $arguments The old argument names, each to its new one.
     * @param (\Closure(array<array-key, mixed>): array<array-key, mixed>)|null $result Turns the structured result
     *        of the tool into the old one; a text result is returned as it is.
     * @param list<non-empty-string>|null $takes The old names of the arguments the old route takes, when it takes
     *        fewer than the tool: the arguments the tool gained since are not the old route's. All when null.
     * @param array<non-empty-string, array<array-key, mixed>> $extra The schemas of the arguments only the old
     *        route takes, passed to the tool as they are, as a flag of the old behavior.
     */
    public function __construct(
        public readonly string $name,
        public readonly array $arguments = [],
        private readonly ?\Closure $result = null,
        private readonly ?array $takes = null,
        private readonly array $extra = [],
    ) {}

    /**
     * The input schema of the tool with the old argument names, for the check of the arguments a call passes.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    public function inputSchema(array $schema): array
    {
        $new = \array_flip($this->arguments);
        /** @var mixed $properties */
        $properties = $schema['properties'] ?? [];
        if (\is_array($properties)) {
            $old = [];
            /** @var mixed $property */
            foreach ($properties as $name => $property) {
                /** @psalm-suppress MixedAssignment A property of a schema is any JSON value */
                $old[\is_string($name) ? $new[$name] ?? $name : $name] = $property;
            }
            $old += $this->extra;
            if ($this->takes !== null) {
                $taken = [];
                foreach ($this->takes as $name) {
                    /** @psalm-suppress MixedAssignment A property of a schema is any JSON value */
                    \array_key_exists($name, $old) and $taken[$name] = $old[$name];
                }
                $old = $taken;
            }
            $schema['properties'] = $old;
        }

        /** @var mixed $required */
        $required = $schema['required'] ?? null;
        \is_array($required) and $schema['required'] = \array_map(
            static fn(mixed $name): mixed => \is_string($name) ? $new[$name] ?? $name : $name,
            $required,
        );

        return $schema;
    }

    /**
     * @param array<array-key, mixed> $arguments Of a call of the old name.
     *
     * @return array<array-key, mixed> As the tool takes them.
     */
    public function arguments(array $arguments): array
    {
        $renamed = [];
        /** @var mixed $value */
        foreach ($arguments as $name => $value) {
            /** @psalm-suppress MixedAssignment An argument is any JSON value, checked by the tool */
            $renamed[\is_string($name) ? $this->arguments[$name] ?? $name : $name] = $value;
        }

        return $renamed;
    }

    /**
     * An error of the tool with the old argument names, as `` `uuid` must be… `` for `` `id` ``: the old route
     * rejects the new names, so a caller retrying with the name the error gives would loop.
     */
    public function message(string $message): string
    {
        $old = [];
        foreach ($this->arguments as $oldName => $newName) {
            $old["`$newName`"] = "`$oldName`";
        }

        return \strtr($message, $old);
    }

    /**
     * @param string|array<array-key, mixed>|ToolResult $result Of the tool.
     *
     * @return string|array<array-key, mixed>|ToolResult As the old tool returned it.
     */
    public function result(string|array|ToolResult $result): string|array|ToolResult
    {
        return \is_array($result) && $this->result !== null ? ($this->result)($result) : $result;
    }
}
