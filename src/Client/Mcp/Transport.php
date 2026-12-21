<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp;

use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Transport\Request;
use Buggregator\Trap\Client\Mcp\Transport\Response;
use Buggregator\Trap\Client\Mcp\Transport\StreamTransport;

/**
 * Sends one HTTP request of the MCP Streamable HTTP transport and returns its answer.
 *
 * The client builds the requests and reads the answers; a transport moves bytes. The default one is
 * {@see StreamTransport}; tests plug in a fake one.
 *
 * @internal Not ready for other implementations: one would have to find the answer in an event stream itself.
 */
interface Transport
{
    /**
     * An answer of `text/event-stream` comes back as the `data` of the event that carries the JSON-RPC `id` of the
     * request; a stream that ends without it fails as a connection that broke off.
     *
     * @throws ConnectionFailed Without a status, when no answer came: the connection was refused or reset, or the
     *         answer took longer than {@see Request::$timeout}.
     */
    public function send(Request $request): Response;
}
