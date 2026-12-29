<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\Http\Router;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Tests\Unit\Module\Frontend\Http\Stub\FailingUiModule;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Router::class)]
#[Covers(Error::class)]
#[Test]
final class RouterTest
{
    public function testFailureOfAControllerIsAnInternalError(): void
    {
        $response = self::router()->handle(new ServerRequest('GET', '/api/fail'), static fn(): never => throw new \LogicException('Not routed'));

        Assert::same($response->getStatusCode(), 500);
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::same(
            \json_decode((string) $response->getBody(), true),
            ['message' => 'Broken', 'code' => 500, 'kind' => 'internal', 'error' => 'Broken'],
        );
    }

    public function testBadArgumentOfARouteIsAnInvalidArgument(): void
    {
        $response = self::router()->handle(
            new ServerRequest('GET', '/api/echo?value[]=1'),
            static fn(): never => throw new \LogicException('Not routed'),
        );

        Assert::same($response->getStatusCode(), 400);
        Assert::same(\json_decode((string) $response->getBody(), true)['kind'], 'invalid_argument');
    }

    private static function router(): Router
    {
        $container = new ObjectContainer();
        $container->set(new Modules($container, [FailingUiModule::class]));

        return $container->get(Router::class);
    }
}
