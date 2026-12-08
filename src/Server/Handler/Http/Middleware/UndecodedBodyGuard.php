<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Handler\Http\Middleware;

use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Server\Traffic\Parser\Http as HttpParser;
use Buggregator\Trap\Support\StreamHelper;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Answers 415 in place of a middleware that answers a request whose body stays in a content coding the server
 * can't decode: the middleware has read the body, or wants it, and the body is unreadable to it.
 *
 * The middleware runs in a fiber of its own, so the frames it makes from the unreadable body are held back
 * and dropped with its response. A request it passes on is left to the next middleware, frames and all.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class UndecodedBodyGuard implements Middleware
{
    public function __construct(
        private readonly Middleware $middleware,
        private readonly ?Logger $logger = null,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        /** @var mixed $coding */
        $coding = $request->getAttribute(HttpParser::UNDECODED_CODING);
        if (!\is_string($coding) || $coding === '') {
            return $this->middleware->handle($request, $next);
        }

        $passed = false;
        $passOn = static function (ServerRequestInterface $request) use ($next, &$passed): ResponseInterface {
            $passed = true;
            return $next($request);
        };
        $fiber = new \Fiber(fn(): ResponseInterface => $this->middleware->handle($request, $passOn));

        /** @var list<Frame> $held */
        $held = [];
        $response = null;
        try {
            /** @var mixed $value */
            $value = $fiber->start();
            while (!$fiber->isTerminated()) {
                $passed and self::release($held);
                if ($value instanceof Frame && !$passed) {
                    $held[] = $value;
                } else {
                    \Fiber::suspend($value);
                }

                /** @var mixed $value */
                $value = $fiber->resume();
            }

            /** @var mixed $response */
            $response = $fiber->getReturn();
        } catch (\Throwable $e) {
            $passed and throw $e;
        }

        if ($passed && $response instanceof ResponseInterface) {
            self::release($held);
            return $response;
        }

        $this->logger?->warning('HTTP: request rejected with 415: %s', self::message($coding));
        return self::reject($coding);
    }

    private static function reject(string $coding): ResponseInterface
    {
        $supported = StreamHelper::decodableCodings();

        return new Response(
            415,
            [
                'Content-Type' => 'text/plain',
                'Accept-Encoding' => $supported === [] ? 'identity' : \implode(', ', $supported),
            ],
            self::message($coding),
        );
    }

    /**
     * @param list<Frame> $frames Emptied.
     */
    private static function release(array &$frames): void
    {
        foreach ($frames as $frame) {
            \Fiber::suspend($frame);
        }
        $frames = [];
    }

    private static function message(string $coding): string
    {
        $extension = match ($coding) {
            'gzip', 'x-gzip', 'deflate', 'zlib' => 'ext-zlib',
            'br' => 'ext-brotli',
            'zstd' => 'ext-zstd',
            default => null,
        };
        if ($extension !== null && !StreamHelper::canDecode($coding)) {
            return "The request body is in the content coding `{$coding}`: decoding it takes {$extension}"
                . ' in the PHP that runs Trap.';
        }

        // Quoted only when it is a token, the characters a coding name may have: the header value is the client's
        $name = \preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]{1,32}$/', $coding) === 1 ? "`{$coding}`" : 'unknown';

        return "The request body is in the content coding {$name}, which Trap does not decode.";
    }
}
