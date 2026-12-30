<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Api\Exception\InvalidArgument;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Exception\RequestFailed;
use Buggregator\Trap\Client\Api\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Connection;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Client\Api\Internal\Transport\StreamTransport;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

#[Test]
#[Covers(Api::class)]
#[Covers(Connection::class)]
#[Covers(Caller::class)]
final class ApiTest
{
    #[AfterTest]
    public function clearEnvironment(): void
    {
        \putenv('TRAP_URL');
        unset($_SERVER['TRAP_URL'], $_ENV['TRAP_URL']);
    }

    public function createDoesNoIoAndReadsTheEnvironment(): void
    {
        \putenv('TRAP_URL=http://example.test:9000');
        $transport = new FakeTransport(FakeTransport::settings());

        $api = Api::create(transport: $transport);

        Assert::same($transport->requests, []);
        Assert::true($api->isReady());
        Assert::same($transport->requests[0]->method, 'GET');
        Assert::same($transport->requests[0]->url, 'http://example.test:9000/api/settings');
        Assert::same($transport->requests[0]->headers, ['Accept' => 'application/json']);
        Assert::same($transport->requests[0]->body, '');
    }

    public function readsTheVariableOfDotenvLoaders(): void
    {
        $_SERVER['TRAP_URL'] = 'http://server.test';
        $_ENV['TRAP_URL'] = 'http://env.test';
        $transport = new FakeTransport(FakeTransport::settings());

        Api::create(transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://server.test/api/settings');
    }

    public function emptySuperglobalDoesNotHideTheProcessEnvironment(): void
    {
        $_SERVER['TRAP_URL'] = '';
        $_ENV['TRAP_URL'] = '';
        \putenv('TRAP_URL=http://getenv.test');
        $transport = new FakeTransport(FakeTransport::settings());

        Api::create(transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://getenv.test/api/settings');
    }

    public function argumentWinsOverTheEnvironment(): void
    {
        \putenv('TRAP_URL=http://example.test:9000');
        $transport = new FakeTransport(FakeTransport::settings());

        Api::create('http://127.0.0.1:1', transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://127.0.0.1:1/api/settings');
    }

    #[DataSet([null, 'http://127.0.0.1:8000/api/settings'], 'default')]
    #[DataSet(['http://trap.test/', 'http://trap.test/api/settings'], 'trailing slash')]
    #[DataSet(['https://proxy.test/trap/', 'https://proxy.test/trap/api/settings'], 'path of a proxy')]
    #[DataSet(['HTTP://trap.test', 'HTTP://trap.test/api/settings'], 'upper-case scheme')]
    public function routesGoUnderTheRoot(?string $url, string $settings): void
    {
        $transport = new FakeTransport(FakeTransport::settings());

        Api::create($url, transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, $settings);
    }

    #[DataSet(['ftp://trap.test'], 'other scheme')]
    #[DataSet(['http://'], 'no host')]
    #[DataSet(['trap.test:8000'], 'no scheme')]
    #[DataSet(['http://trap.test/?a=1'], 'query')]
    #[DataSet(['http://trap.test/#top'], 'fragment')]
    public function urlMustBeAnHttpRoot(string $url): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('must be an http:// or https:// URL');

        Api::create($url);
    }

    #[DataSet([0.0])]
    #[DataSet([-1.0])]
    #[DataSet([\INF])]
    public function timeoutMustBePositive(float $timeout): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('above 0');

        Api::create(timeout: $timeout);
    }

    public function isReadyReadsTheSettingsEachTime(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::settings());
        $api = Api::create(transport: $transport);

        $api->isReady();
        $api->isReady();

        Assert::count($transport->requests, 2);
    }

    #[DataSet([new ConnectionFailed('refused')], 'refused')]
    #[DataSet([new ConnectionFailed('slow', timedOut: true)], 'timed out')]
    #[DataSet([new Response(502)], '502')]
    #[DataSet([new Response(503)], '503')]
    #[DataSet([new Response(504)], '504')]
    public function isNotReadyWhileUnreachable(ConnectionFailed|Response $answer): void
    {
        Assert::false(Api::create(transport: new FakeTransport($answer))->isReady());
    }

    public function isReadyFailsAtOnceForAHostThatIsNotKnown(): never
    {
        $api = Api::create(transport: new FakeTransport(
            StreamTransport::connectFailure('http://nowhere.test', 0, 'getaddrinfo for nowhere.test failed: Name or service not known'),
        ));

        Expect::exception(ConnectionFailed::class)->withMessageContaining('not known');

        $api->isReady();
    }

    #[DataSet([403])]
    #[DataSet([500])]
    public function otherStatusFailsAtOnce(int $status): never
    {
        $api = Api::create(transport: new FakeTransport(new Response($status, [], 'Forbidden')));

        Expect::exception(ConnectionFailed::class)->withMessageContaining("answered HTTP {$status}: Forbidden");

        $api->isReady();
    }

    public function serverWithoutTheApiIsUnsupported(): never
    {
        $api = Api::create(transport: new FakeTransport(new Response(404)));

        Expect::exception(UnsupportedServer::class)->withMessage(
            'http://127.0.0.1:8000 answered `404` to `GET /api/settings`: no Trap HTTP API is there. A Trap before'
            . ' 1.31 serves it only with `--ui`, Trap 1.31 and later on every port unless `--api` keeps it to one.',
        );

        $api->isReady();
    }

    #[DataSet([['version' => '1.31.0-trap'], 'The server 1.31.0-trap at http://127.0.0.1:8000 tells no version of the HTTP API'], 'no API version')]
    #[DataSet([['version' => '1.31.0-trap', 'api' => ['version' => '2']], 'The server 1.31.0-trap at http://127.0.0.1:8000 implements version 2 of the HTTP API'], 'other API version')]
    #[DataSet([['api' => ['version' => '2']], 'The server (no version) at http://127.0.0.1:8000 implements version 2 of the HTTP API'], 'no server version')]
    public function otherApiVersionIsUnsupported(array $settings, string $server): never
    {
        $api = Api::create(transport: new FakeTransport(FakeTransport::json($settings)));

        Expect::exception(UnsupportedServer::class)->withMessage("{$server}; the client reads 1. Use a Trap that implements it.");

        $api->isReady();
    }

    public function pageOnWrongPathIsProtocolError(): never
    {
        $api = Api::create(transport: new FakeTransport(new Response(200, ['Content-Type' => 'text/html'], '<html>')));

        Expect::exception(ProtocolError::class)
            ->withMessage('http://127.0.0.1:8000 answered `GET /api/settings` with no JSON object: <html>');

        $api->isReady();
    }

    public function serverTellsItself(): void
    {
        $info = Api::create(transport: new FakeTransport(FakeTransport::settings('1', '1.31.0-trap')))->server();

        Assert::same($info->version, '1.31.0-trap');
        Assert::same($info->apiVersion, '1');
    }

    public function keepsTheSettingsAcrossRequestsAndTimeoutCopies(): void
    {
        $cursor = FakeTransport::json(['cursor' => 'c1', 'timestamp' => 1.0]);
        $transport = new FakeTransport(FakeTransport::settings(), $cursor, $cursor);
        $api = Api::create(transport: $transport);

        $api->mark();
        $api->withTimeout(1.0)->mark();

        Assert::count($transport->requests, 3);
        Assert::same($transport->requests[2]->timeout, 1.0);
    }

    public function failedSettingsAreReadAgain(): void
    {
        $transport = new FakeTransport(
            new ConnectionFailed('refused'),
            FakeTransport::settings(),
            FakeTransport::json(['cursor' => 'c1']),
        );
        $api = Api::create(transport: $transport);

        Assert::false($api->isReady());
        $api->mark();

        Assert::same(\array_column($transport->calls(), 'path'), ['/api/events/cursor']);
        Assert::count($transport->requests, 3);
    }

    public function markTakesOneCursorOfEveryStream(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::json(['cursor' => 'c1', 'timestamp' => 1.0]));

        $mark = Api::create(transport: $transport)->mark();

        Assert::same([$mark->events, $mark->traces, $mark->logs], ['c1', 'c1', 'c1']);
        Assert::same($transport->calls(), [['method' => 'GET', 'path' => '/api/events/cursor', 'query' => [], 'body' => null]]);
    }

    public function emptyCursorIsProtocolError(): never
    {
        $api = Api::create(transport: new FakeTransport(FakeTransport::settings(), FakeTransport::json(['cursor' => ''])));

        Expect::exception(ProtocolError::class)->withMessageContaining('empty cursor');

        $api->mark();
    }

    #[DataSet(['invalid_argument', InvalidArgument::class, 'invalid_argument'], 'invalid argument')]
    #[DataSet(['not_found', NotFound::class, 'not_found'], 'not found')]
    #[DataSet(['limit_exceeded', RequestFailed::class, 'limit_exceeded'], 'limit')]
    #[DataSet(['kind_of_later', RequestFailed::class, 'internal'], 'unknown kind')]
    #[DataSet([null, RequestFailed::class, 'internal'], 'no kind')]
    public function errorIsThrownByItsKind(?string $kind, string $class, string $expected): void
    {
        $api = Api::create(transport: new FakeTransport(FakeTransport::settings(), FakeTransport::error(409, 'No.', $kind)));

        try {
            $api->mark();
            Assert::fail('No exception.');
        } catch (RequestFailed $e) {
            Assert::same($e::class, $class);
            Assert::same($e->kind, $expected);
            Assert::same($e->status, 409);
            Assert::same($e->method, 'GET');
            Assert::same($e->path, '/api/events/cursor');
            Assert::same($e->getMessage(), '`GET /api/events/cursor` failed: No.');
        }
    }

    #[DataSet([" \n\t", 'http://127.0.0.1:8000 answered HTTP 500.'], 'blank body')]
    #[DataSet([" Oops\n", 'http://127.0.0.1:8000 answered HTTP 500: Oops'], 'body in blanks')]
    public function otherStatusTellsTheBodyInBlanks(string $body, string $message): never
    {
        $api = Api::create(transport: new FakeTransport(new Response(500, [], $body)));

        Expect::exception(ConnectionFailed::class)->withMessage($message);

        $api->isReady();
    }

    #[DataSet([198, 'c'], '200 bytes')]
    #[DataSet([199, '...'], '201 bytes')]
    public function otherStatusTellsTheFirst200BytesOfTheBody(int $middle, string $end): never
    {
        $api = Api::create(transport: new FakeTransport(new Response(500, [], 'a' . \str_repeat('b', $middle) . 'c')));

        Expect::exception(ConnectionFailed::class)
            ->withMessage('http://127.0.0.1:8000 answered HTTP 500: a' . \str_repeat('b', $middle) . $end);

        $api->isReady();
    }

    public function answerThatIsNoJsonObjectTellsTheStartOfTheBody(): never
    {
        $body = 'a' . \str_repeat('b', 199) . 'c';
        $api = Api::create(transport: new FakeTransport(new Response(200, [], $body)));

        Expect::exception(ProtocolError::class)->withMessage(
            'http://127.0.0.1:8000 answered `GET /api/settings` with no JSON object: a' . \str_repeat('b', 199) . '...',
        );

        $api->isReady();
    }

    public function statusOf300IsAFailure(): void
    {
        $api = Api::create(transport: new FakeTransport(FakeTransport::settings(), FakeTransport::error(300, 'Moved.', 'internal')));

        try {
            $api->mark();
            Assert::fail('No exception.');
        } catch (RequestFailed $e) {
            Assert::same([$e->status, $e->getMessage()], [300, '`GET /api/events/cursor` failed: Moved.']);
        }
    }

    public function connectionReadsTheSettingsBeforeItsFirstRequest(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::json([]), FakeTransport::json([]));
        $connection = new Connection('http://trap.test', $transport);

        $connection->send('GET', '/api/a', [], null, 1.0);
        $connection->send('GET', '/api/b', [], null, 1.0);

        Assert::same(\array_column($transport->requests, 'url'), [
            'http://trap.test/api/settings',
            'http://trap.test/api/a',
            'http://trap.test/api/b',
        ]);
    }

    public function connectionRefusesAPathWithoutALeadingSlash(): never
    {
        $connection = new Connection('http://trap.test', new FakeTransport(FakeTransport::settings()));

        Expect::exception(\InvalidArgumentException::class)->withMessage('A path of the API starts with `/`, got `api/a`.');

        $connection->send('GET', 'api/a', [], null, 1.0);
    }

    public function errorWithoutMessageIsConnectionFailed(): never
    {
        $api = Api::create(transport: new FakeTransport(FakeTransport::settings(), new Response(500, [], 'Oops')));

        Expect::exception(ConnectionFailed::class)->withMessageContaining('answered HTTP 500: Oops');

        $api->mark();
    }

    public function eventIsReadByItsPayload(): void
    {
        $uuid = '0198c2d4-7a54-7b81-9b8e-3cf7c6c3a6b1';
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::json(self::payload($uuid)));

        $event = Api::create(transport: $transport)->event($uuid);

        Assert::same($event->uuid, $uuid);
        Assert::same($transport->calls()[0]['path'], "/api/event/{$uuid}/payload");
        Assert::same($transport->requests[1]->url, "http://127.0.0.1:8000/api/event/{$uuid}/payload");
    }

    public function findEventIsNullForAnEventThatIsNotThere(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::error(404, 'No event', 'not_found'));

        Assert::null(Api::create(transport: $transport)->findEvent('e1'));
        Assert::same(\array_column($transport->calls(), 'path'), ['/api/event/e1/payload']);
    }

    #[DataSet(['a b'], 'space')]
    #[DataSet(['../settings'], 'another path')]
    public function eventOfAUuidOtherThanHexIsNotFoundWithoutARequest(string $uuid): void
    {
        $transport = new FakeTransport();
        $api = Api::create(transport: $transport);

        try {
            $api->event($uuid);
            Assert::fail('No exception.');
        } catch (NotFound $e) {
            Assert::same($e->method, 'GET');
            Assert::same($e->path, '/api/event/' . \rawurlencode($uuid) . '/payload');
            Assert::same($e->parameters, []);
            Assert::same($e->kind, 'not_found');
            Assert::same($e->status, 404);
            Assert::string($e->getMessage())->contains("No event of the UUID `{$uuid}`");
        }
        Assert::null($api->findEvent($uuid));
        Assert::same($transport->requests, []);
    }

    #[DataSet(['a/b c?'], 'slash, space and question mark')]
    #[DataSet(['a.b'], 'dot')]
    public function traceOfAnIdOtherThanWordCharactersIsNotFoundWithoutARequest(string $traceId): void
    {
        $transport = new FakeTransport();
        $api = Api::create(transport: $transport);

        try {
            $api->trace($traceId);
            Assert::fail('No exception.');
        } catch (NotFound $e) {
            Assert::same($e->method, 'GET');
            Assert::same($e->path, '/api/traces/' . \rawurlencode($traceId) . '/spans');
            Assert::same($e->parameters, []);
            Assert::same($e->kind, 'not_found');
            Assert::same($e->status, 404);
            Assert::string($e->getMessage())->contains("No trace of the ID `{$traceId}`");
        }
        Assert::null($api->findTrace($traceId));
        Assert::same($transport->requests, []);
    }

    public function findTraceIsNullForATraceThatIsNotThere(): void
    {
        $transport = new FakeTransport(FakeTransport::settings(), FakeTransport::error(404, 'No trace', 'not_found'));

        Assert::null(Api::create(transport: $transport)->findTrace('abc', 50));
        Assert::same($transport->calls()[0], [
            'method' => 'GET',
            'path' => '/api/traces/abc/spans',
            'query' => ['max_spans' => '50'],
            'body' => null,
        ]);
    }

    #[DataSet([['a' => 'x'], 'a=x'], 'string')]
    #[DataSet([['a' => 1, 'b' => 1.5, 'c' => 2.0, 'd' => -3.0, 'e' => 0.0], 'a=1&b=1.5&c=2&d=-3&e=0'], 'numbers')]
    #[DataSet([['a' => 1765102242.0, 'b' => 1765102242.5], 'a=1765102242&b=1765102242.5'], 'timestamps')]
    #[DataSet([['a' => 1.0e15, 'b' => -1.0e15, 'c' => 999999999999999.0], 'a=1000000000000000.0&b=-1000000000000000.0&c=999999999999999'], 'whole floats from 1e15 as JSON')]
    #[DataSet([['where' => ['status' => 200.0, 'ratio' => 0.5]], 'where%5Bstatus%5D=200&where%5Bratio%5D=0.5'], 'where of floats')]
    #[DataSet([['a' => true, 'b' => false], 'a=true&b=false'], 'booleans')]
    #[DataSet([['type' => ['smtp', 'sentry']], 'type=smtp&type=sentry'], 'list')]
    #[DataSet([['where' => ['to' => '*@x.test', 'level' => ['error', 'warning']]], 'where%5Bto%5D=%2A%40x.test&where%5Blevel%5D=error&where%5Blevel%5D=warning'], 'object of fields')]
    #[DataSet([['q' => 'a b&c'], 'q=a%20b%26c'], 'encoded')]
    public function queryEncodesTheParameters(array $parameters, string $query): void
    {
        Assert::same(Connection::query($parameters), $query);
    }

    public function queryRefusesAnObject(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('a string, a number or a boolean');

        Connection::query(['a' => new \stdClass()]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(string $uuid): array
    {
        return [
            'uuid' => $uuid,
            'type' => 'var-dump',
            'project' => 'default',
            'timestamp' => 1.5,
            'is_pinned' => false,
            'summary' => 'dump',
            'payload' => [],
        ];
    }
}
