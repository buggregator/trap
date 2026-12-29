<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http\Stub;

use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Psr\Http\Message\ResponseInterface;

final class FailingAssets
{
    #[StaticRoute(Method::Get, 'api/fail/file')]
    public function fail(): never
    {
        throw new \RuntimeException('Broken file');
    }

    #[StaticRoute(Method::Get, 'api/fail/none')]
    public function none(): ?ResponseInterface
    {
        return null;
    }
}
