<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Profile;

use Buggregator\Trap\Server\Application\Module\Module;

/**
 * A module that builds profiles from the documents other modules receive.
 *
 * @internal
 */
interface ProvidesProfileReceivers extends Module
{
    /**
     * @return array<non-empty-string, class-string<ProfileReceiver>> Receivers by the format of the document,
     *         a {@see ProfileReceivers} constant.
     */
    public function profileReceivers(): array;
}
