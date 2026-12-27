<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Application\Module\Module;

/**
 * A module that shows its events to the MCP tools and the HTTP API in its own way. The views of the modules are asked
 * before the summary from the payload and the views of {@see ProvidesDefaultViews}.
 *
 * @internal
 */
interface ProvidesEventViews extends Module
{
    /**
     * Views are created as container singletons.
     *
     * @return list<class-string<EventView>>
     */
    public function eventViews(): array;
}
