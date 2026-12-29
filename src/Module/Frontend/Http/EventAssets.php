<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\BadRouteArgument;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\UiControllers;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Handler\Router\Router as CommonRouter;
use Buggregator\Trap\Support\Json;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The files of the events: attachments, raw bytes. A script of a page of another origin or of none is refused,
 * as by the UI API; a link or an image of such a page still opens them: a browser sends no `Origin` with their GET.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class EventAssets implements Middleware
{
    private readonly CommonRouter $router;

    public function __construct(UiControllers $controllers)
    {
        $this->router = CommonRouter::compose(...$controllers->assets());
    }

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        $method = $request->getMethod();

        $handler = $this->router->match(Method::fromString($method), (string) $request->getUri());

        if ($handler === null) {
            return $next($request);
        }

        $refusal = PageOrigin::refusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            /** @var ResponseInterface $response */
            $response = $handler(...[Router::REQUEST => $request]) ?? new Response(404);
        } catch (\Throwable $e) {
            // A bad parameter, as `?max_length[]=1`, is the client's
            BadRouteArgument::isOf($e, $this->router->resolve(Method::fromString($method), (string) $request->getUri()))
                or throw $e;

            return new Response(
                400,
                ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'],
                Json::encode(new Error($e->getMessage(), 400)),
            );
        }

        return $response;
    }
}
