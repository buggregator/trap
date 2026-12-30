<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Support\Json;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The web UI over HTTP as a single middleware: its files and pages, then the {@see Api} it reads, which answers an
 * unknown `/api/...` call of a page of the UI with a `404` rather than leave it to the HTTP dumps.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Pipeline implements Middleware
{
    public const FRONTEND_HEADER = Api::FRONTEND_HEADER;

    public function __construct(
        private readonly StaticFiles $files,
        private readonly Api $api,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        $passed = false;
        $response = $this->files->handle(
            $request,
            function (ServerRequestInterface $request) use (&$passed, $next): ResponseInterface {
                $passed = true;
                return $this->api->handle(
                    $request,
                    static fn(ServerRequestInterface $request): ResponseInterface => self::isUiApiCall($request)
                        // An endpoint the Buggregator server has and Trap has not
                        ? new Response(404, [
                            'Content-Type' => 'application/json',
                            self::FRONTEND_HEADER => Info::version(),
                        ], Json::encode(Error::notFound()))
                        : $next($request),
                );
            },
        );

        return $passed ? $response : $response->withHeader(self::FRONTEND_HEADER, Info::version());
    }

    /**
     * A call of the API from a page of this origin: only the UI has pages here.
     * Not an HTTP dump, even when no route takes it. Its test event, a Sentry error posted to
     * `/api/{project}/store/`, goes on to the modules that take events on this port.
     */
    private static function isUiApiCall(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return \str_starts_with($path, '/api/')
            && $request->getHeaderLine('Sec-Fetch-Site') === 'same-origin'
            && !($request->getMethod() === 'POST' && \preg_match('#^/api/[^/]++/store/$#', $path) === 1);
    }
}
