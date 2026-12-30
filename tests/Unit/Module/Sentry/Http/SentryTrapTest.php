<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Sentry\Http;

use Buggregator\Trap\Module\Profiler\Frame as ProfilerFrame;
use Buggregator\Trap\Module\Profiler\Frame\Type as ProfilerType;
use Buggregator\Trap\Module\Sentry\Frame;
use Buggregator\Trap\Module\Sentry\Frame\SentryEnvelope;
use Buggregator\Trap\Module\Sentry\Frame\SentryStore;
use Buggregator\Trap\Module\Sentry\Http\SentryTrap;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Bootstrap;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Profile\ProfileReceivers;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Covers(SentryTrap::class)]
#[Test]
final class SentryTrapTest
{
    public static function provideSentryStoreRequests(): \Generator
    {
        yield 'with sentry auth header' => [
            ['X-Sentry-Auth' => 'Sentry sentry_key=test'],
            '/api/sentry/store/',
            true,
        ];

        yield 'with buggregator event header' => [
            ['X-Buggregator-Event' => 'sentry'],
            '/api/sentry/store/',
            true,
        ];

        yield 'with sentry user info' => [
            [],
            'https://sentry:password@example.com/api/sentry/store/',
            false,
        ];
    }

    public static function provideNonSentryRequests(): \Generator
    {
        yield 'envelope without content type' => [
            ['Content-Type' => 'application/json'],
            '/api/sentry/envelope/',
        ];

        yield 'store without identifiers' => [
            [],
            '/api/sentry/store/',
        ];

        yield 'store of another site without identifiers' => [
            ['Sec-Fetch-Site' => 'cross-site'],
            '/api/shop/store/',
        ];

        yield 'a page of the UI on a deeper path' => [
            ['Sec-Fetch-Site' => 'same-origin'],
            '/api/shop/x/store/',
        ];

        yield 'a page of the UI with no project' => [
            ['Sec-Fetch-Site' => 'same-origin'],
            '/api/%20/store/',
        ];

        yield 'text/plain outside envelope path' => [
            ['Content-Type' => 'text/plain;charset=UTF-8'],
            '/api/sentry/store/',
        ];

        yield 'text/html on envelope path' => [
            ['Content-Type' => 'text/html'],
            '/api/1/envelope/',
        ];

        yield 'GET without content type on envelope path' => [
            [],
            '/api/1/envelope/',
            'GET',
        ];
    }

    public static function provideSentryEnvelopeRequests(): \Generator
    {
        yield [
            '/api/sentry/envelope/',
            ['Content-Type' => 'application/x-sentry-envelope'],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];

        yield [
            '/api/1/envelope/',
            ['Content-Type' => 'application/x-sentry-envelope'],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];

        yield 'browser SDK text/plain with charset' => [
            '/api/1/envelope/',
            ['Content-Type' => 'text/plain;charset=UTF-8'],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];

        yield 'bare text/plain' => [
            '/api/1/envelope/',
            ['Content-Type' => 'text/plain'],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];

        yield 'text/plain with whitespace before parameters' => [
            '/api/1/envelope/',
            ['Content-Type' => 'text/plain ; charset=UTF-8'],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];

        yield 'browser SDK binary envelope without content type' => [
            '/api/1/envelope/',
            [],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];

        yield 'envelope type with parameters and mixed case' => [
            '/api/1/envelope/',
            ['Content-Type' => 'Application/X-Sentry-Envelope; charset=utf-8'],
            "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"test\"}",
        ];
    }

    public function testHandlePassesThroughNonSentryRequests(): void
    {
        // Arrange
        $expectedResponse = new Response(200);
        $request = $this->request();
        $next = static fn() => $expectedResponse;

        // Act
        $middleware = new SentryTrap();
        $result = $middleware->handle($request, $next);

        // Assert
        Assert::same($result, $expectedResponse);
    }

    #[DataProvider('provideSentryEnvelopeRequests')]
    public function testHandleProcessesEnvelopeRequest(
        string $uri,
        array $headers,
        string $envelopeData,
    ): void {
        // Arrange
        $request = $this->request(uri: $uri, headers: $headers, body: $envelopeData);

        // Act
        [$response, $frames] = $this->handleInFiber($request);

        // Assert
        Assert::same($response->getStatusCode(), 200);
        Assert::same($response->getHeaderLine('Access-Control-Allow-Origin'), '*');
        Assert::instanceOf($frames[0], SentryEnvelope::class);
    }

    public function testEnvelopeWithNonFiniteNumbersKeepsAllItems(): void
    {
        $request = $this->request(
            uri: '/api/1/envelope/',
            headers: ['Content-Type' => 'application/x-sentry-envelope'],
            body: "{\"event_id\":\"test123\"}\n{\"type\":\"event\"}\n{\"message\":\"x\",\"extra\":{\"v\":1e999}}\n"
                . "{\"type\":\"trace_metric\"}\n{\"items\":[{\"name\":\"m\",\"value\":1,\"attributes\":{\"a\":-1e999}}]}",
        );

        [$response, $frames] = $this->handleInFiber($request);

        Assert::same($response->getStatusCode(), 200);
        Assert::instanceOf($frames[0], SentryEnvelope::class);
        Assert::count($frames[0]->items, 2);
        Assert::same($frames[0]->items[0]->payload['extra'], ['v' => 'Infinity']);
        Assert::same($frames[0]->items[1]->payload['items'][0]['attributes'], ['a' => '-Infinity']);
        Assert::string((string) $frames[0])->contains('"v":"Infinity"');
    }

    public function testStoreWithNonFiniteNumbersEncodes(): void
    {
        $request = $this->request(
            uri: '/api/1/store/',
            headers: ['X-Sentry-Auth' => 'Sentry sentry_key=x'],
            body: '{"event_id":"x","extra":{"v":1e999,"w":[-1e999]}}',
        );

        [$response, $frames] = $this->handleInFiber($request);

        Assert::same($response->getStatusCode(), 200);
        Assert::instanceOf($frames[0], SentryStore::class);
        Assert::same((string) $frames[0], '{"event_id":"x","extra":{"v":"Infinity","w":["-Infinity"]}}');
    }

    #[DataProvider('provideSentryStoreRequests')]
    public function testHandleProcessesStoreRequests(array $headers, string $uri, bool $catch): void
    {
        // Arrange
        $storeData = [
            'type' => 'store',
            'event_id' => 'test123',
            'timestamp' => 1234567890,
        ];
        $request = $this->request(
            uri: $uri,
            headers: $headers,
            body: $storeData,
        );

        // Act
        [$response, $frames] = $this->handleInFiber($request);

        // Assert
        if (!$catch) {
            Assert::count($frames, 0);
            return;
        }
        Assert::same($response->getStatusCode(), 200);
        Assert::instanceOf($frames[0], SentryStore::class);
        Assert::same($frames[0]->message, $storeData);
    }

    public function testTakesTheTestEventOfTheWebUiIntoTheProjectOfItsPath(): void
    {
        $request = $this->request(
            uri: '/api/my%20shop/store/',
            headers: ['Sec-Fetch-Site' => 'same-origin', 'X-Buggregator-Project' => 'other'],
            body: ['event_id' => 'test123', 'level' => 'info'],
        );

        [$response, $frames] = $this->handleInFiber($request);

        Assert::same($response->getStatusCode(), 200);
        Assert::instanceOf($frames[0], SentryStore::class);
        Assert::same($frames[0]->project, 'my shop');
    }

    #[DataProvider('provideNonSentryRequests')]
    public function testHandleRejectsNonSentryRequests(array $headers, string $uri, string $method = 'POST'): void
    {
        // Arrange
        $expectedResponse = new Response(200);
        $request = $this->request(method: $method, uri: $uri, headers: $headers);
        $next = static fn() => $expectedResponse;

        // Act
        $middleware = new SentryTrap();
        $result = $middleware->handle($request, $next);

        // Assert
        Assert::same($result, $expectedResponse);
    }

    public function testHandleReturns400ForInvalidJson(): void
    {
        // Arrange
        $request = $this->request(
            uri: '/api/sentry/store/',
            headers: ['X-Sentry-Auth' => 'test'],
            body: 'invalid json',
        );
        $output = new BufferedOutput();

        // Act
        $middleware = new SentryTrap(new Logger($output));
        $result = $middleware->handle($request, static fn() => new Response(500));

        // Assert
        Assert::same($result->getStatusCode(), 400);
        Assert::string($output->fetch())->contains('Sentry: request rejected with 400: Syntax error');
    }

    public function testHandleReturns400OnGeneralException(): void
    {
        // Arrange
        $body = \Mockery::mock(StreamInterface::class)->shouldIgnoreMissing();
        $body->shouldReceive('getSize')->andThrow(new \RuntimeException('Test error'));

        $request = $this->request(
            uri: '/api/sentry/envelope/',
            headers: ['Content-Type' => 'application/x-sentry-envelope'],
        )->withBody($body);

        // Act
        $middleware = new SentryTrap();
        $result = $middleware->handle($request, static fn() => new Response(500));

        // Assert
        Assert::same($result->getStatusCode(), 400);
    }

    public function testProcessStoreReturns413ForOversizedBody(): void
    {
        // Arrange
        $body = \Mockery::mock(StreamInterface::class)->shouldIgnoreMissing();
        $body->shouldReceive('getSize')->andReturn(3 * 1024 * 1024);

        $request = $this->request(
            uri: '/api/sentry/store/',
            headers: ['X-Sentry-Auth' => 'test'],
        )->withBody($body);
        $output = new BufferedOutput();

        // Act
        $middleware = new SentryTrap(new Logger($output));
        $result = $middleware->handle($request, static fn() => new Response(500));

        // Assert
        Assert::same($result->getStatusCode(), 413);
        Assert::string($output->fetch())->contains('Sentry: event rejected with 413');
    }

    public function testProcessStoreUsesBeginAtAttribute(): void
    {
        // Arrange
        $customTime = new \DateTimeImmutable('2023-01-01 12:00:00');
        $storeData = [
            'type' => 'store',
            'event_id' => 'test123',
            'timestamp' => 1234567890,
        ];
        $request = $this->request(
            uri: '/api/sentry/store/',
            headers: ['X-Sentry-Auth' => 'test'],
            body: $storeData,
            attributes: ['begin_at' => $customTime],
        );

        // Act
        [, $frames] = $this->handleInFiber($request);

        // Assert
        Assert::count($frames, 1);
        Assert::equals($frames[0]->time, $customTime);
    }

    public function testHandsProfilesToTheProfiler(): void
    {
        $output = new BufferedOutput();
        $request = $this->request(
            uri: '/api/42/envelope/',
            headers: ['Content-Type' => 'application/x-sentry-envelope'],
            body: \file_get_contents(__DIR__ . '/../../../../Stub/sentry-profile.envelope'),
        );

        [$response, $frames] = $this->handleInFiber($request, middleware: new SentryTrap(
            new Logger($output),
            self::profileReceivers(),
        ));

        Assert::same($response->getStatusCode(), 200);
        Assert::count($frames, 2);
        Assert::instanceOf($frames[0], SentryEnvelope::class);
        Assert::same(\array_map(static fn($item): mixed => $item->headers['type'], $frames[0]->items), ['transaction']);
        Assert::instanceOf($frames[1], ProfilerFrame::class);
        Assert::same($frames[1]->payload->type, ProfilerType::Sentry);
        Assert::same($frames[1]->payload->getProfile()->metadata['transaction_id'], 'c071a06fa18d443b8485d1c1e406e715');
        Assert::same($output->fetch(), '');
    }

    public function testDropsAProfileThatIsNotOne(): void
    {
        $output = new BufferedOutput();
        $request = $this->request(
            uri: '/api/42/envelope/',
            headers: ['Content-Type' => 'application/x-sentry-envelope'],
            body: "{}\n{\"type\":\"transaction\"}\n{\"type\":\"transaction\"}\n{\"type\":\"profile\"}\n{\"profile\":[]}\n",
        );

        [$response, $frames] = $this->handleInFiber($request, middleware: new SentryTrap(
            new Logger($output),
            self::profileReceivers(),
        ));

        Assert::same($response->getStatusCode(), 200);
        Assert::count($frames, 1);
        Assert::same(\array_map(static fn($item): mixed => $item->headers['type'], $frames[0]->items), ['transaction']);
        Assert::string($output->fetch())->contains('Sentry: profile dropped: No `profile.frames` list in the item.');
    }

    public function testKeepsProfilesWithoutAProfiler(): void
    {
        $request = $this->request(
            uri: '/api/42/envelope/',
            headers: ['Content-Type' => 'application/x-sentry-envelope'],
            body: \file_get_contents(__DIR__ . '/../../../../Stub/sentry-profile.envelope'),
        );

        [, $frames] = $this->handleInFiber($request);

        Assert::count($frames, 1);
        Assert::same(
            \array_map(static fn($item): mixed => $item->headers['type'], $frames[0]->items),
            ['transaction', 'profile'],
        );
    }

    private static function profileReceivers(): ProfileReceivers
    {
        $container = Bootstrap::init()->finish();
        $container->set(new Modules($container));

        return $container->get(ProfileReceivers::class);
    }

    private function handleInFiber(
        ServerRequestInterface $request,
        ?callable $next = null,
        SentryTrap $middleware = new SentryTrap(),
    ): array {
        $next ??= static fn() => new Response(500);

        [$response, $frames] = $this->runInFiber(static function () use ($middleware, $request, $next) {
            try {
                return $middleware->handle($request, $next);
            } catch (\FiberError) {
                return new Response(200);
            }
        });

        return [$response, $frames];
    }

    /**
     * @param \Closure(): Response $callback
     * @return array{Response, list<Frame>}
     */
    private function runInFiber(\Closure $callback): array
    {
        $frames = [];
        $fiber = new \Fiber($callback);
        $frame = $fiber->start();
        if ($frame !== null) {
            $frames[] = $frame;
        }

        do {
            if ($fiber->isTerminated()) {
                return [$fiber->getReturn(), $frames];
            }

            $frame = $fiber->resume();
            if ($frame !== null) {
                $frames[] = $frame;
            }
        } while (true);
    }

    private function request(
        string $method = 'POST',
        string $uri = '/api/test',
        array $headers = [],
        string|array|null $body = null,
        array $attributes = [],
    ): ServerRequestInterface {
        $request = new ServerRequest($method, $uri);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $bodyStream = \is_array($body)
                ? Stream::create(\json_encode($body))
                : Stream::create($body);
            $request = $request->withBody($bodyStream);
        }

        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
    }
}
