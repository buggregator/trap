<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\HttpDump\Http;

use Buggregator\Trap\Module\HttpDump\Frame;
use Buggregator\Trap\Server\Handler\Http\TakesUndecodedBody;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dumps the request that reached the end of the pipeline: no module answered it. A body the server can't decode
 * is dumped as sent.
 *
 * @internal
 */
final class Dump implements TakesUndecodedBody
{
    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        /** @var mixed $time */
        $time = $request->getAttribute('begin_at');

        \Fiber::suspend(new Frame($request, $time instanceof \DateTimeImmutable ? $time : new \DateTimeImmutable()));

        return new Response(404);
    }
}
