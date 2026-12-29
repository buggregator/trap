<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\BadRouteArgument;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\UiControllers;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Handler\Router\Router as CommonRouter;
use Buggregator\Trap\Server\Logger;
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

    public function __construct(
        UiControllers $controllers,
        private readonly Logger $logger,
    ) {
        $this->router = CommonRouter::compose(...$controllers->assets());
    }

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        // A method no route takes, as `PROPFIND`, is no file
        $method = Method::tryFrom(\strtoupper($request->getMethod()));
        $handler = $method === null ? null : $this->router->match($method, (string) $request->getUri());

        if ($method === null || $handler === null) {
            return $next($request);
        }

        $refusal = PageOrigin::refusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            /** @var ResponseInterface $response */
            $response = $handler(...[Router::REQUEST => $request]) ?? self::error(Error::notFound());
        } catch (\Throwable $e) {
            // A bad parameter, as `?max_length[]=1`, is the client's
            if (BadRouteArgument::isOf($e, $this->router->resolve($method, (string) $request->getUri()))) {
                return self::error(new Error($e->getMessage(), 400));
            }

            $this->logger->exception($e);

            // `error` as the JSON routes keep it
            return self::error(new Error($e->getMessage(), 500, ['error' => $e->getMessage(), 'message' => $e->getMessage()]));
        }

        return $response;
    }

    private static function error(Error $error): ResponseInterface
    {
        return new Response(
            $error->code,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'],
            Json::encode($error),
        );
    }
}
