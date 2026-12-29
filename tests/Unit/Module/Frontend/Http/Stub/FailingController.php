<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http\Stub;

use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;

final class FailingController
{
    #[StaticRoute(Method::Get, 'api/fail')]
    public function fail(): never
    {
        throw new \RuntimeException('Broken');
    }

    #[StaticRoute(Method::Get, 'api/echo')]
    public function echo(#[QueryParam] ?string $value = null): array
    {
        return ['value' => $value];
    }
}
