<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Handler\Http\Middleware;

use Buggregator\Trap\Module\HttpDump\Frame as HttpFrame;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Http\Middleware\UndecodedBodyGuard;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Traffic\Parser\Http as HttpParser;
use Buggregator\Trap\Support\StreamHelper;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(UndecodedBodyGuard::class)]
final class UndecodedBodyGuardTest
{
    public function testDecodedRequestReachesTheMiddlewareAsItIs(): void
    {
        [$response, $suspended] = self::run(self::module(), new ServerRequest('POST', '/'));

        Assert::same($response->getStatusCode(), 200);
        Assert::count($suspended, 1);
    }

    public function testMiddlewareAnsweringAnUndecodableBodyIsOverruledWith415(): void
    {
        StreamHelper::canDecode('br') and throw new SkipTest('ext-brotli is loaded.');
        $output = new BufferedOutput();

        [$response, $suspended] = self::run(self::module(), self::undecoded('br'), new Logger($output));

        Assert::same($response->getStatusCode(), 415);
        Assert::same($suspended, [], 'The frame made of the unreadable body is dropped.');
        Assert::same(
            (string) $response->getBody(),
            'The request body is in the content coding `br`: decoding it takes ext-brotli in the PHP that runs Trap.',
        );
        Assert::string($response->getHeaderLine('Accept-Encoding'))->contains('gzip')->contains('deflate');
        Assert::string($output->fetch())->contains('HTTP: request rejected with 415: The request body is in');
    }

    public function testMiddlewareFailingOnAnUndecodableBodyIsOverruledWith415(): void
    {
        $module = new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                throw new \RuntimeException('Unreadable.');
            }
        };

        [$response] = self::run($module, self::undecoded('compress'));

        Assert::same($response->getStatusCode(), 415);
    }

    public function testRequestPassedOnKeepsTheNextResponseAndFrames(): void
    {
        $module = new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                return $next($request);
            }
        };
        $next = static function (ServerRequestInterface $request): ResponseInterface {
            \Fiber::suspend(null);
            \Fiber::suspend(new HttpFrame($request, new \DateTimeImmutable()));
            return new Response(404);
        };

        [$response, $suspended] = self::run($module, self::undecoded('compress'), next: $next);

        Assert::same($response->getStatusCode(), 404);
        Assert::count($suspended, 2);
        Assert::null($suspended[0]);
        Assert::instanceOf($suspended[1], HttpFrame::class);
    }

    public function testFramesHeldBeforeThePassAreReleasedInOrder(): void
    {
        $module = new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                \Fiber::suspend(new HttpFrame($request->withAttribute('n', 1), new \DateTimeImmutable()));
                \Fiber::suspend(new HttpFrame($request->withAttribute('n', 2), new \DateTimeImmutable()));
                return $next($request);
            }
        };
        $next = static function (ServerRequestInterface $request): ResponseInterface {
            \Fiber::suspend(new HttpFrame($request->withAttribute('n', 3), new \DateTimeImmutable()));
            return new Response(404);
        };

        [$response, $suspended] = self::run($module, self::undecoded('compress'), next: $next);

        Assert::same($response->getStatusCode(), 404);
        Assert::same(
            \array_map(static fn(HttpFrame $frame): mixed => $frame->request->getAttribute('n'), $suspended),
            [1, 2, 3],
        );
    }

    public function testExceptionAfterThePassIsRethrown(): never
    {
        $module = new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                return $next($request);
            }
        };
        $next = static fn(): ResponseInterface => throw new \LogicException('Downstream failed.');

        Expect::exception(\LogicException::class)->withMessage('Downstream failed.');

        self::run($module, self::undecoded('compress'), next: $next);
    }

    /**
     * The fiber suspensions of the middleware that don't carry a frame still reach the loop: it lets other fibers run.
     */
    public function testSuspensionsWithoutFrameAreLetThrough(): void
    {
        $module = new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                \Fiber::suspend(null);
                \Fiber::suspend(new HttpFrame($request, new \DateTimeImmutable()));
                return new Response(200);
            }
        };

        [$response, $suspended] = self::run($module, self::undecoded('compress'));

        Assert::same($response->getStatusCode(), 415);
        Assert::same($suspended, [null]);
    }

    #[DataSet(['compress', '`compress`, which Trap does not decode.'], 'token')]
    #[DataSet(['<script>', 'unknown, which Trap does not decode.'], 'not a token')]
    #[DataSet(['zstd', '`zstd`: decoding it takes ext-zstd in the PHP that runs Trap.'], 'extension')]
    public function testMessageNamesTheCodingWhenItIsAToken(string $coding, string $end): void
    {
        StreamHelper::canDecode($coding) and throw new SkipTest("`{$coding}` is decodable here.");

        [$response] = self::run(self::module(), self::undecoded($coding));

        Assert::string((string) $response->getBody())->endsWith($end);
    }

    public function testExtensionIsNotBlamedWhenItIsLoaded(): void
    {
        StreamHelper::canDecode('gzip') or throw new SkipTest('ext-zlib is not loaded.');

        [$response] = self::run(self::module(), self::undecoded('gzip'));

        Assert::string((string) $response->getBody())->notContains('ext-zlib');
    }

    private static function module(): Middleware
    {
        return new class implements Middleware {
            public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
            {
                \Fiber::suspend(new HttpFrame($request, new \DateTimeImmutable()));
                return new Response(200);
            }
        };
    }

    private static function undecoded(string $coding): ServerRequestInterface
    {
        return (new ServerRequest('POST', '/', ['Content-Encoding' => $coding], 'body'))
            ->withAttribute(HttpParser::UNDECODED_CODING, $coding);
    }

    /**
     * @param null|\Closure(ServerRequestInterface): ResponseInterface $next
     *
     * @return array{ResponseInterface, list<mixed>} The response and the values the guard suspended with.
     */
    private static function run(
        Middleware $middleware,
        ServerRequestInterface $request,
        ?Logger $logger = null,
        ?\Closure $next = null,
    ): array {
        $guard = new UndecodedBodyGuard($middleware, $logger);
        $next ??= static fn(): ResponseInterface => new Response(404);
        $fiber = new \Fiber(static fn(): ResponseInterface => $guard->handle($request, $next));

        $suspended = [];
        /** @var mixed $value */
        $value = $fiber->start();
        while (!$fiber->isTerminated()) {
            $suspended[] = $value;
            $value = $fiber->resume();
        }

        return [$fiber->getReturn(), $suspended];
    }
}
