<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Exception\AuthenticationFailed;
use Buggregator\Trap\Client\Mcp\Exception\CallFailed;
use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\InvalidArgument;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\ToolFailed;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Mcp\Exception\UnsupportedTool;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Client\Mcp\Internal\Transport\StreamTransport;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

#[Test]
#[Covers(Mcp::class)]
#[Covers(Mcp\Internal\Connection::class)]
final class McpTest
{
    #[AfterTest]
    public function clearEnvironment(): void
    {
        \putenv('TRAP_MCP_URL');
        \putenv('TRAP_MCP_TOKEN');
        unset($_SERVER['TRAP_MCP_URL'], $_SERVER['TRAP_MCP_TOKEN'], $_ENV['TRAP_MCP_URL'], $_ENV['TRAP_MCP_TOKEN']);
    }

    public function readsTheVariablesOfDotenvLoaders(): void
    {
        $_SERVER['TRAP_MCP_URL'] = 'http://server.test/mcp';
        $_ENV['TRAP_MCP_URL'] = 'http://env.test/mcp';
        $_ENV['TRAP_MCP_TOKEN'] = 'from-env';
        \putenv('TRAP_MCP_TOKEN=from-getenv');
        $transport = new FakeTransport(...FakeTransport::handshake());

        Mcp::create(transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://server.test/mcp');
        Assert::same($transport->requests[0]->headers['Authorization'], 'Bearer from-env');
    }

    public function emptyVariableCountsAsUnset(): void
    {
        $_SERVER['TRAP_MCP_URL'] = '';
        $_SERVER['TRAP_MCP_TOKEN'] = '';
        $transport = new FakeTransport(...FakeTransport::handshake());

        Mcp::create(transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://127.0.0.1:8000/mcp');
        Assert::false(isset($transport->requests[0]->headers['Authorization']));
    }

    public function handshakeRefusedWithRpcErrorIsUnsupportedServerOnIsReady(): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(FakeTransport::rpcError(-32600, 'No such method.')));

        Expect::exception(UnsupportedServer::class)->withMessageContaining('refused the MCP handshake with JSON-RPC error -32600');

        $mcp->isReady();
    }

    public function handshakeRefusedWithRpcErrorIsUnsupportedServerOnServer(): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(FakeTransport::rpcError(-32602, 'Bad params.')));

        Expect::exception(UnsupportedServer::class)->withMessageContaining('Bad params.');

        $mcp->server();
    }

    public function handshakeRefusedWithRpcErrorIsUnsupportedServerOnToolCall(): void
    {
        $transport = new FakeTransport(FakeTransport::rpcError(-32602, 'Bad params.'));

        try {
            Mcp::create(transport: $transport)->call('events_list');
            Assert::fail('No exception.');
        } catch (UnsupportedServer $unsupportedServer) {
            Assert::string($unsupportedServer->getMessage())->contains('handshake');
            Assert::count($transport->requests, 1);
        }
    }

    public function createDoesNoIoAndReadsTheEnvironment(): void
    {
        \putenv('TRAP_MCP_URL=http://example.test:9000/mcp');
        \putenv('TRAP_MCP_TOKEN=s3cr3t');
        $transport = new FakeTransport(...FakeTransport::handshake());

        $mcp = Mcp::create(transport: $transport);

        Assert::same($transport->requests, []);
        Assert::true($mcp->isReady());
        Assert::same($transport->requests[0]->url, 'http://example.test:9000/mcp');
        Assert::same($transport->requests[0]->headers['Authorization'], 'Bearer s3cr3t');
    }

    public function argumentsWinOverTheEnvironment(): void
    {
        \putenv('TRAP_MCP_URL=http://example.test:9000/mcp');
        \putenv('TRAP_MCP_TOKEN=s3cr3t');
        $transport = new FakeTransport(...FakeTransport::handshake());

        Mcp::create('http://127.0.0.1:1/mcp', 'other', transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://127.0.0.1:1/mcp');
        Assert::same($transport->requests[0]->headers['Authorization'], 'Bearer other');
    }

    public function defaultsToTheLocalTrapWithoutToken(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake());

        Mcp::create(transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://127.0.0.1:8000/mcp');
        Assert::false(isset($transport->requests[0]->headers['Authorization']));
    }

    public function handshakeSendsInitializeThenTheNotification(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake(session: 'abc'));

        Mcp::create(transport: $transport)->isReady();

        $initialize = $transport->requests[0];
        Assert::same($initialize->headers['Content-Type'], 'application/json');
        Assert::same($initialize->headers['Accept'], 'application/json, text/event-stream');
        Assert::false(isset($initialize->headers['Mcp-Session-Id']));
        Assert::false(isset($initialize->headers['MCP-Protocol-Version']));
        Assert::string($initialize->body)->contains('"capabilities":{}');
        $message = $transport->message(0);
        Assert::same($message['method'], 'initialize');
        Assert::same($message['params']['protocolVersion'], '2025-11-25');
        Assert::same($message['params']['clientInfo']['name'], 'buggregator-trap-client');
        $notification = $transport->requests[1];
        Assert::null($notification->id);
        Assert::same($transport->message(1), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        Assert::same($notification->headers['Mcp-Session-Id'], 'abc');
        Assert::same($notification->headers['MCP-Protocol-Version'], '2025-11-25');
    }

    public function callsCarryTheSessionAndAnEmptyObjectOfArguments(): void
    {
        $transport = new FakeTransport(
            ...FakeTransport::handshake(protocol: '2025-06-18', session: 'abc'),
        );
        $transport->push(FakeTransport::text('pong'));

        $result = Mcp::create(transport: $transport)->call('ping_tool');

        Assert::same($result->text(), 'pong');
        Assert::null($result->structured);
        Assert::same($transport->requests[2]->headers['Mcp-Session-Id'], 'abc');
        Assert::same($transport->requests[2]->headers['MCP-Protocol-Version'], '2025-06-18');
        Assert::string($transport->requests[2]->body)->contains('"arguments":{}');
    }

    public function keepsTheHandshakeAcrossCallsAndTimeoutCopies(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::text('a'), FakeTransport::text('b'));

        $mcp = Mcp::create(transport: $transport);

        $mcp->call('one');
        $mcp->withTimeout(30.0)->call('two');

        Assert::count($transport->requests, 4);
        // The client's timeout plus the server's scan limit
        Assert::same($transport->requests[2]->timeout, 15.0);
        Assert::same($transport->requests[3]->timeout, 40.0);
    }

    public function isNotReadyWhileTheConnectionIsRefused(): void
    {
        $mcp = Mcp::create('http://127.0.0.1:' . $this->freePort() . '/mcp', timeout: 2.0);

        Assert::false($mcp->isReady());
    }

    public function isReadyFailsAtOnceForAHostThatIsNotKnown(): never
    {
        $failure = StreamTransport::connectFailure(
            'http://nonexistent.invalid:1/mcp',
            0,
            'php_network_getaddresses: getaddrinfo for nonexistent.invalid failed: Name or service not known',
        );
        $mcp = Mcp::create('http://nonexistent.invalid:1/mcp', transport: new FakeTransport($failure));

        Expect::exception(ConnectionFailed::class)->withMessageContaining('Name or service not known');

        $mcp->isReady();
    }

    public function isNotReadyWhileANameLookupFailsForNow(): void
    {
        $failure = StreamTransport::connectFailure(
            'http://trap:8000/mcp',
            0,
            'php_network_getaddresses: getaddrinfo for trap failed: Temporary failure in name resolution',
        );
        $mcp = Mcp::create('http://trap:8000/mcp', transport: new FakeTransport($failure));

        Assert::false($mcp->isReady());
    }

    public function rawCallsGetTheServerTimeOfTheirTool(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::text('a'), FakeTransport::text('b'), FakeTransport::text('c'), FakeTransport::text('d'));

        $mcp = Mcp::create(transport: $transport);

        $mcp->call('logs_wait', ['timeout' => 10]);
        $mcp->call('traces_wait', []);
        $mcp->call('events_list', []);
        $mcp->call('events_wait', ['timeout' => 'soon']);

        // The client's timeout, the scan limit, and a wait asked for or the default 30 seconds
        Assert::same(
            \array_map(static fn(Mcp\Internal\Transport\Request $request): float => $request->timeout, \array_slice($transport->requests, 2)),
            [25.0, 45.0, 15.0, 45.0],
        );
    }

    public function emptySuperglobalDoesNotHideTheProcessEnvironment(): void
    {
        $_SERVER['TRAP_MCP_URL'] = '';
        $_ENV['TRAP_MCP_URL'] = '';
        \putenv('TRAP_MCP_URL=http://getenv.test/mcp');
        $_SERVER['TRAP_MCP_TOKEN'] = '';
        $_ENV['TRAP_MCP_TOKEN'] = 'from-env';
        $transport = new FakeTransport(...FakeTransport::handshake());

        Mcp::create(transport: $transport)->isReady();

        Assert::same($transport->requests[0]->url, 'http://getenv.test/mcp');
        Assert::same($transport->requests[0]->headers['Authorization'], 'Bearer from-env');
    }

    public function isReadyRunsTheHandshakeEachTime(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake(), ...FakeTransport::handshake());
        $mcp = Mcp::create(transport: $transport);

        $mcp->isReady();
        $mcp->isReady();

        Assert::count($transport->requests, 4);
    }

    #[DataSet([new ConnectionFailed('refused')], 'refused')]
    #[DataSet([new ConnectionFailed('slow', timedOut: true)], 'timed out')]
    #[DataSet([new Response(502)], '502')]
    #[DataSet([new Response(503)], '503')]
    #[DataSet([new Response(504)], '504')]
    public function isNotReadyWhileUnreachable(ConnectionFailed|Response $answer): void
    {
        $mcp = Mcp::create(transport: new FakeTransport($answer));

        Assert::false($mcp->isReady());
    }

    public function failedHandshakeIsTriedAgain(): void
    {
        $transport = new FakeTransport(new ConnectionFailed('refused'), ...FakeTransport::handshake());
        $transport->push(FakeTransport::text('ok'));

        $mcp = Mcp::create(transport: $transport);

        Assert::false($mcp->isReady());
        Assert::same($mcp->call('tool')->text(), 'ok');
    }

    public function missingTokenFailsAtOnce(): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(new Response(401, ['WWW-Authenticate' => 'Bearer'])));

        Expect::exception(AuthenticationFailed::class)->withMessageContaining('TRAP_MCP_TOKEN');

        $mcp->isReady();
    }

    public function wrongTokenFailsAtOnce(): never
    {
        $mcp = Mcp::create(token: 'wrong', transport: new FakeTransport(new Response(401)));

        Expect::exception(AuthenticationFailed::class)->withMessageContaining('refused the token');

        $mcp->isReady();
    }

    #[DataSet([403], '403')]
    #[DataSet([404], '404')]
    #[DataSet([405], '405')]
    #[DataSet([500], '500')]
    public function otherStatusFailsAtOnce(int $status): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(new Response($status, [], 'Not here.')));

        Expect::exception(ConnectionFailed::class)->withMessageContaining("HTTP {$status}: Not here.");

        $mcp->isReady();
    }

    public function errorWithoutIdIsProtocolError(): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(new Response(
            200,
            ['Content-Type' => 'text/event-stream'],
            '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}',
        )));

        Expect::exception(ProtocolError::class)->withMessageContaining('Parse error');

        $mcp->isReady();
    }

    public function pageOnWrongPathIsProtocolError(): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(new Response(200, ['Content-Type' => 'text/html'], '<html>')));

        Expect::exception(ProtocolError::class)->withMessageContaining('no JSON-RPC response: <html>');

        $mcp->isReady();
    }

    #[DataSet([null, '2025-11-25', 'no version of the Buggregator MCP contract'], 'no contract')]
    #[DataSet(['0', '2025-11-25', 'contract 0'], 'draft contract')]
    #[DataSet(['1', '2025-03-26', 'MCP protocol 2025-03-26'], 'old protocol')]
    public function unsupportedServerFailsAtOnce(?string $contract, string $protocol, string $message): never
    {
        $mcp = Mcp::create(transport: new FakeTransport(...FakeTransport::handshake($contract, $protocol)));

        Expect::exception(UnsupportedServer::class)->withMessageContaining($message);

        $mcp->isReady();
    }

    public function serverTellsItselfAndItsTools(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::rpc(['tools' => [['name' => 'events_list']], 'nextCursor' => 'p2']));
        $transport->push(FakeTransport::rpc(['tools' => [['name' => 'events_wait']]]));

        $mcp = Mcp::create(transport: $transport);

        $server = $mcp->server();

        Assert::same([$server->name, $server->version, $server->protocolVersion, $server->contract], [
            'Buggregator Trap',
            '1.30.0',
            '2025-11-25',
            '1',
        ]);
        Assert::true($server->hasTool('events_wait'));
        Assert::false($server->hasTool('profiler_top'));
        Assert::same($transport->message(3)['params'], ['cursor' => 'p2']);
        Assert::count($transport->requests, 4);
    }

    public function droppedSessionRunsTheHandshakeAgain(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake(session: 'old'));
        $transport->push(new Response(404), ...FakeTransport::handshake(session: 'new'));
        $transport->push(FakeTransport::text('ok'));

        $result = Mcp::create(transport: $transport)->call('tool');

        Assert::same($result->text(), 'ok');
        Assert::false(isset($transport->requests[3]->headers['Mcp-Session-Id']));
        Assert::same($transport->requests[5]->headers['Mcp-Session-Id'], 'new');
    }

    public function notFoundWithoutSessionIsConnectionFailed(): never
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(new Response(404));

        Expect::exception(ConnectionFailed::class)->withMessageContaining('HTTP 404');

        Mcp::create(transport: $transport)->call('tool');
    }

    #[DataSet(['invalid_argument', InvalidArgument::class, 'invalid_argument'], 'invalid argument')]
    #[DataSet(['not_found', NotFound::class, 'not_found'], 'not found')]
    #[DataSet(['limit_exceeded', ToolFailed::class, 'limit_exceeded'], 'limit')]
    #[DataSet(['unavailable', ToolFailed::class, 'unavailable'], 'unavailable')]
    #[DataSet(['kind_of_later', ToolFailed::class, 'internal'], 'unknown kind')]
    #[DataSet([null, ToolFailed::class, 'internal'], 'no kind')]
    public function toolErrorIsThrownByItsKind(?string $kind, string $class, string $expected): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::toolError('No event 0b9e.', $kind));

        try {
            Mcp::create(transport: $transport)->call('event_get', ['uuid' => '0b9e']);
            Assert::fail('No exception.');
        } catch (CallFailed $callFailed) {
            Assert::instanceOf($callFailed, $class);
            Assert::same([$callFailed->kind, $callFailed->method, $callFailed->target, $callFailed->arguments], [$expected, 'tools/call', 'event_get', ['uuid' => '0b9e']]);
            Assert::same($callFailed->getMessage(), '`event_get` failed: No event 0b9e.');
        }
    }

    public function invalidParamsOfListedToolIsInvalidArgument(): never
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::rpcError(-32602, 'bad limit'));
        $transport->push(FakeTransport::rpc(['tools' => [['name' => 'events_list']]]));

        Expect::exception(InvalidArgument::class)->withMessageContaining('bad limit');

        Mcp::create(transport: $transport)->call('events_list', ['limit' => -1]);
    }

    public function invalidParamsOfUnlistedToolIsUnsupportedTool(): never
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::rpcError(-32602, 'Unknown tool: nope'));
        $transport->push(FakeTransport::rpc(['tools' => [['name' => 'events_list']]]));

        Expect::exception(UnsupportedTool::class)->withMessageContaining('no tool `nope`');

        Mcp::create(transport: $transport)->call('nope');
    }

    public function otherRpcErrorIsProtocolError(): never
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(FakeTransport::rpcError(-32603, 'boom'));

        Expect::exception(ProtocolError::class)->withMessageContaining('-32603: boom')->withCode(-32603);

        Mcp::create(transport: $transport)->call('tool');
    }

    public function argumentsMustBeAMap(): never
    {
        Expect::exception(\InvalidArgumentException::class);

        /** @psalm-suppress InvalidArgument */
        Mcp::create(transport: new FakeTransport())->call('tool', ['a', 'b']);
    }

    public function urlMustBeHttp(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('http://');

        Mcp::create('127.0.0.1:8000/mcp', transport: new FakeTransport());
    }

    public function timeoutMustBePositive(): never
    {
        Expect::exception(\InvalidArgumentException::class);

        Mcp::create(timeout: 0.0, transport: new FakeTransport());
    }

    public function markTakesTheCursorsOfNowOfEveryStream(): void
    {
        $transport = new FakeTransport(...FakeTransport::handshake());
        $transport->push(
            FakeTransport::tool(['events' => [], 'cursor' => 'e.1:5', 'has_more' => false]),
            FakeTransport::tool(['traces' => [], 'cursor' => 't.1:2', 'has_more' => false]),
            FakeTransport::tool(['logs' => [], 'cursor' => 'l.1:9', 'has_more' => false, 'total' => 0]),
        );

        $mark = Mcp::create(transport: $transport)->mark();

        Assert::same([$mark->events, $mark->traces, $mark->logs], ['e.1:5', 't.1:2', 'l.1:9']);
        Assert::same($transport->toolCalls(), [
            ['tool' => 'events_list', 'limit' => 0],
            ['tool' => 'traces_list', 'limit' => 0],
            ['tool' => 'logs_list', 'limit' => 0],
        ]);
        // The client's timeout plus the server's scan limit
        Assert::same($transport->requests[2]->timeout, 15.0);
    }

    private function freePort(): int
    {
        $socket = \socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP) ?: throw new \RuntimeException('No socket.');
        \socket_bind($socket, '127.0.0.1', 0);
        \socket_getsockname($socket, $address, $port);
        \socket_close($socket);

        return (int) $port;
    }
}
