<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\Http\Api;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Api::class)]
#[Test]
final class ApiTest
{
    public function testAnswersItsRoute(): void
    {
        $response = self::api()->handle(new ServerRequest('GET', '/api/version'), self::teapot(...));

        Assert::same($response->getStatusCode(), 200);
        Assert::true($response->hasHeader(Api::FRONTEND_HEADER));
    }

    /**
     * The routes answered with a ready response, as the text of an event: one Trap has not is a `404` of its own.
     */
    public function testAnswersItsAssetRoute(): void
    {
        $request = new ServerRequest('GET', '/api/event/0198c2d4-7a54-7b81-9b8e-3cf7c6c3a6b1/text');

        $response = self::api()->handle($request, self::teapot(...));

        Assert::same($response->getStatusCode(), 404);
        Assert::true($response->hasHeader(Api::FRONTEND_HEADER));
    }

    /**
     * The UI chains it, and so does every port: the second one lets through what the first did.
     */
    public function testRequestItLetThroughGoesThroughTheNextOneUntouched(): void
    {
        $api = self::api();
        $passed = null;

        $api->handle(
            new ServerRequest('GET', '/orders'),
            static function (ServerRequestInterface $request) use (&$passed): Response {
                $passed = $request;
                return new Response(418);
            },
        );
        \assert($passed instanceof ServerRequestInterface);
        $again = $api->handle($passed->withUri($passed->getUri()->withPath('/api/version')), self::teapot(...));

        Assert::same($again->getStatusCode(), 418);
    }

    public function testRequestOfNoRouteGoesFurther(): void
    {
        $response = self::api()->handle(new ServerRequest('GET', '/api/update'), self::teapot(...));

        Assert::same($response->getStatusCode(), 418);
        Assert::false($response->hasHeader(Api::FRONTEND_HEADER));
    }

    /**
     * The `404` of an unknown call of a page of the UI is the UI's: without it, the call is an HTTP dump.
     */
    public function testUnknownCallOfSameOriginGoesFurther(): void
    {
        $request = new ServerRequest('GET', '/api/update', ['Sec-Fetch-Site' => 'same-origin']);

        $response = self::api()->handle($request, self::teapot(...));

        Assert::same($response->getStatusCode(), 418);
    }

    private static function api(): Api
    {
        return (new ObjectContainer())->get(Api::class);
    }

    private static function teapot(): Response
    {
        return new Response(418);
    }
}
