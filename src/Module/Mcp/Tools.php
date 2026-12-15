<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

use Buggregator\Trap\Server\Application\Module\Modules;
use Internal\Container\Container;

/**
 * The tools of the modules, in the module list order.
 *
 * @internal
 */
final class Tools
{
    /** @var array<non-empty-string, Tool> */
    private readonly array $tools;

    /** @var array<non-empty-string, RenamedTool> By the old name. */
    private readonly array $renamed;

    public function __construct(Modules $modules, Container $container)
    {
        $tools = [];
        $renamed = [];
        foreach ($modules->implementing(ProvidesMcpTools::class) as $module) {
            foreach ($module->mcpTools() as $class) {
                $tool = $container->get($class);
                $names = [$tool->name()];
                $tool instanceof RenamedTool and $names[] = $tool->oldRoute()->name;
                foreach ($names as $name) {
                    $taken = $tools[$name] ?? $renamed[$name] ?? null;
                    $taken === null or throw new \LogicException(\sprintf(
                        'MCP tool `%s` of %s is already given by %s.',
                        $name,
                        $class,
                        $taken::class,
                    ));
                }

                $tools[$tool->name()] = $tool;
                $tool instanceof RenamedTool and $renamed[$tool->oldRoute()->name] = $tool;
            }
        }

        $this->tools = $tools;
        $this->renamed = $renamed;
    }

    /**
     * @return list<Tool>
     */
    public function all(): array
    {
        return \array_values($this->tools);
    }

    /**
     * @return Tool|null By its current name only.
     */
    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return RenamedTool|null The tool that had this name before the MCP contract renamed it.
     */
    public function renamed(string $oldName): ?RenamedTool
    {
        return $this->renamed[$oldName] ?? null;
    }
}
