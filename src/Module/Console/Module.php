<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Console;

use Buggregator\Trap\Module\Console\View\ConsoleText;
use Buggregator\Trap\Server\Event\View\ProvidesDefaultViews;
use Buggregator\Trap\Server\Sender\ProvidesSenders;

/**
 * @internal
 */
final class Module implements ProvidesSenders, ProvidesDefaultViews
{
    #[\Override]
    public function defaultViews(): array
    {
        return [ConsoleText::class];
    }

    #[\Override]
    public function senders(): array
    {
        return ['console' => ConsoleSender::class];
    }
}
