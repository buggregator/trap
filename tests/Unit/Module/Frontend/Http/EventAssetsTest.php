<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\Http\EventAssets;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Tests\Unit\Module\Frontend\Http\Stub\FailingUiModule;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(EventAssets::class)]
#[Test]
final class EventAssetsTest
{
    public function testFileThatIsNotThereIsNotFound(): void
    {
        $response = self::handle('/api/fail/none');

        Assert::same($response->getStatusCode(), 404);
        Assert::same(self::json($response), ['message' => 'Not found', 'code' => 404, 'kind' => 'not_found']);
    }

    public function testFailureOfARouteIsAnInternalErrorItLogs(): void
    {
        $output = new BufferedOutput(BufferedOutput::VERBOSITY_VERY_VERBOSE);
        $response = self::handle('/api/fail/file', new Logger($output));

        Assert::same($response->getStatusCode(), 500);
        Assert::same(self::json($response), ['message' => 'Broken file', 'code' => 500, 'kind' => 'internal', 'error' => 'Broken file']);
        Assert::string($output->fetch())->contains('Broken file');
    }

    public function testMethodOfNoRouteGoesFurther(): void
    {
        $container = new ObjectContainer();
        $container->set(new Modules($container, [FailingUiModule::class]));

        $response = $container->get(EventAssets::class)->handle(
            new ServerRequest('PROPFIND', '/api/fail/none'),
            static fn(): ResponseInterface => new Response(418),
        );

        Assert::same($response->getStatusCode(), 418);
    }

    public function testMethodIsReadInAnyCase(): void
    {
        Assert::same(self::handle('/api/fail/none', method: 'get')->getStatusCode(), 404);
    }

    public function testPathOfNoRouteGoesFurther(): void
    {
        $container = new ObjectContainer();
        $container->set(new Modules($container, [FailingUiModule::class]));

        $response = $container->get(EventAssets::class)->handle(
            new ServerRequest('GET', '/api/other'),
            static fn(): ResponseInterface => new Response(418),
        );

        Assert::same($response->getStatusCode(), 418);
    }

    private static function handle(string $path, ?Logger $logger = null, string $method = 'GET'): ResponseInterface
    {
        $container = new ObjectContainer();
        $container->set(new Modules($container, [FailingUiModule::class]));
        $container->set($logger ?? new Logger());

        return $container->get(EventAssets::class)->handle(
            new ServerRequest($method, $path),
            static fn(): never => throw new \LogicException('Not routed'),
        );
    }

    private static function json(ResponseInterface $response): array
    {
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::same($response->getHeaderLine('Cache-Control'), 'no-cache');

        return \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
