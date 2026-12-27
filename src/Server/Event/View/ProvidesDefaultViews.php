<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Application\Module\Module;

/**
 * A module with views for any event, asked last: after the views of {@see ProvidesEventViews} and the summary from
 * the payload, in the module list order.
 *
 * @internal
 */
interface ProvidesDefaultViews extends Module
{
    /**
     * Views are created as container singletons.
     *
     * @return list<class-string<EventView>>
     */
    public function defaultViews(): array;
}
