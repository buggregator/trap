<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\BadRouteArgument;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\HttpCode;
use Buggregator\Trap\Module\Frontend\Message\Status;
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
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Router implements Middleware
{
    /**
     * The argument a controller method takes the HTTP request by: `?ServerRequestInterface $__request = null`.
     * Null over the WebSocket RPC, which has no request of its own.
     */
    public const REQUEST = '__request';

    private readonly CommonRouter $router;

    public function __construct(
        private readonly Logger $logger,
        UiControllers $controllers,
    ) {
        $this->router = CommonRouter::compose(...$controllers->api());
    }

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        try {
            $method = Method::fromString($request->getMethod());

            $handler = $this->router->match($method, (string) $request->getUri());

            if ($handler === null) {
                return $next($request);
            }

            $refusal = PageOrigin::refusal($request);
            if ($refusal !== null) {
                return $refusal;
            }

            // Params: the query, and the JSON body of a request other than GET
            $params = $request->getQueryParams();
            if ($method !== Method::Get) {
                $body = self::bodyFields($request);
                if ($body === null) {
                    // Not ignored: with its filters lost, a delete of some events deletes all
                    return self::badRequest('The body must be a JSON object.');
                }

                $params = [...$params, ...$body];
            }

            // Last, so a body or query field of the name can't stand for it
            $params[self::REQUEST] = $request;

            /** @var mixed $message */
            $message = $handler(...\array_filter($params, \is_string(...), \ARRAY_FILTER_USE_KEY));

            $status = $message instanceof HttpCode ? $message->httpCode() : 200;

            return new Response(
                $status,
                [
                    'Content-Type' => 'application/json',
                    'Cache-Control' => 'no-cache',
                ],
                // A flame chart nests as deep as the recursion in the profiled code
                $status === Status::NO_CONTENT ? '' : Json::encode($message, depth: 10_000),
            );
        } catch (\Throwable $e) {
            if (isset($method) && BadRouteArgument::isOf($e, $this->router->resolve($method, (string) $request->getUri()))) {
                return self::badRequest($e->getMessage());
            }

            $this->logger->exception($e);

            return new Response(
                500,
                [
                    'Content-Type' => 'application/json',
                    'Cache-Control' => 'no-cache',
                ],
                // `error` as before Trap's own `{message, code, kind}`
                Json::encode(new Error($e->getMessage(), 500, ['error' => $e->getMessage(), 'message' => $e->getMessage()])),
            );
        }
    }

    /**
     * The fields of the JSON object in the body: none for an empty body, null for a body of anything else.
     */
    private static function bodyFields(ServerRequestInterface $request): ?array
    {
        $body = \trim((string) $request->getBody());
        if ($body === '') {
            return [];
        }

        // Decoded to an array, `[]` would pass for `{}`
        if (!\str_starts_with($body, '{')) {
            return null;
        }

        try {
            /** @var mixed $fields */
            $fields = Json::decode($body);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($fields) ? $fields : null;
    }

    private static function badRequest(string $message): ResponseInterface
    {
        return new Response(
            400,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'],
            Json::encode(new Error($message, 400)),
        );
    }
}
