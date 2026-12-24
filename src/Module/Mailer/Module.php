<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mailer;

use Buggregator\Trap\Module\Console\ProvidesRenderers;
use Buggregator\Trap\Module\Frontend\ProvidesUi;
use Buggregator\Trap\Module\Mailer\Console\Renderer;
use Buggregator\Trap\Module\Mailer\Frontend\ApiController;
use Buggregator\Trap\Module\Mailer\Frontend\AssetsController;
use Buggregator\Trap\Module\Mailer\Frontend\Mapper;
use Buggregator\Trap\Module\Mailer\Mcp\ExtractFromMail;
use Buggregator\Trap\Module\Mailer\Sender\MailToFileSender;
use Buggregator\Trap\Module\Mailer\Traffic\Dispatcher;
use Buggregator\Trap\Module\Mcp\ProvidesMcpTools;
use Buggregator\Trap\Server\Event\ProvidesEvents;
use Buggregator\Trap\Server\Proto\ProvidesFrameTypes;
use Buggregator\Trap\Server\Sender\ProvidesSenders;
use Buggregator\Trap\Server\Traffic\ProvidesDispatchers;

/**
 * @internal
 */
final class Module implements
    ProvidesDispatchers,
    ProvidesFrameTypes,
    ProvidesRenderers,
    ProvidesSenders,
    ProvidesUi,
    ProvidesEvents,
    ProvidesMcpTools
{
    #[\Override]
    public function dispatchers(): array
    {
        return [Dispatcher::class];
    }

    #[\Override]
    public function frameTypes(): array
    {
        return [Frame::TYPE => Frame::class];
    }

    #[\Override]
    public function renderers(): array
    {
        return [Renderer::class];
    }

    #[\Override]
    public function senders(): array
    {
        return ['mail-to-file' => MailToFileSender::class];
    }

    #[\Override]
    public function uiApiControllers(): array
    {
        return [ApiController::class];
    }

    #[\Override]
    public function uiAssetsControllers(): array
    {
        return [AssetsController::class];
    }

    #[\Override]
    public function eventMappers(): array
    {
        return [Frame::class => Mapper::class];
    }

    #[\Override]
    public function eventTypes(): array
    {
        return ['smtp'];
    }

    #[\Override]
    public function mcpTools(): array
    {
        return [ExtractFromMail::class];
    }
}
