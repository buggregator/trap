<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Pipeline as MiddlewaresPipeline;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Support\Json;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The HTTP API: the JSON routes under `/api/` and the files of the events. The UI reads it, and so does any client.
 *
 * One port may chain it twice, in the UI and on every port: a request it let through once goes on untouched.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Api implements Middleware
{
    public const FRONTEND_HEADER = 'X-Trap-Frontend';

    /** The request attribute of a request no route took. */
    private const PASSED = 'trap.api.passed';

    /**
     * Marks the response of the pipeline end: no route took the request.
     * A route may answer 404 by itself, as for an unknown event.
     */
    private const UNHANDLED_HEADER = 'X-Trap-Frontend-Unhandled';

    /** @var MiddlewaresPipeline<Middleware, ResponseInterface> */
    private MiddlewaresPipeline $pipeline;

    public function __construct(
        EventAssets $assets,
        Router $router,
    ) {
        /** @var MiddlewaresPipeline<Middleware, ResponseInterface> */
        $this->pipeline = MiddlewaresPipeline::build(
            [$assets, $router],
            /** @see Middleware::handle() */
            'handle',
            static fn(): ResponseInterface => new Response(404, [self::UNHANDLED_HEADER => '1']),
            ResponseInterface::class,
        );
    }

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        if ($request->getAttribute(self::PASSED) === true) {
            return $next($request);
        }

        /** @var ResponseInterface $response */
        $response = ($this->pipeline)($request);

        if ($response->hasHeader(self::UNHANDLED_HEADER)) {
            if (!self::isUiApiCall($request)) {
                return $next($request->withAttribute(self::PASSED, true));
            }

            // An endpoint the Buggregator server has and Trap has not
            $response = new Response(404, ['Content-Type' => 'application/json'], Json::encode(Error::notFound()));
        }

        return $response->withHeader(self::FRONTEND_HEADER, Info::version());
    }

    /**
     * A call of the API from a page of this origin: only the UI has pages here.
     * Not an HTTP dump, even when no route takes it.
     */
    private static function isUiApiCall(ServerRequestInterface $request): bool
    {
        return \str_starts_with($request->getUri()->getPath(), '/api/')
            && $request->getHeaderLine('Sec-Fetch-Site') === 'same-origin';
    }
}
