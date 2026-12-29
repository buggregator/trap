<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Info;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The web UI over HTTP as a single middleware: its files and pages, then the {@see Api} it reads.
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
                return $this->api->handle($request, $next);
            },
        );

        return $passed ? $response : $response->withHeader(self::FRONTEND_HEADER, Info::version());
    }
}
