<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http\Stub;

use Buggregator\Trap\Module\Frontend\ProvidesUi;

final class FailingUiModule implements ProvidesUi
{
    #[\Override]
    public function uiApiControllers(): array
    {
        return [FailingController::class];
    }

    #[\Override]
    public function uiAssetsControllers(): array
    {
        return [FailingAssets::class];
    }
}
