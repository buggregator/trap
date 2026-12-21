# Transport

The contract runs over the MCP [Streamable HTTP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports#streamable-http)
transport: JSON-RPC 2.0 messages in the bodies of `POST` requests to one endpoint. Unix sockets and stdio are not
part of the contract: a server MAY offer them to agents, a client of the contract does not use them.

## Server

- A server MUST serve the endpoint over HTTP whenever its MCP server is on; the path is `/mcp` by default.
- A server MUST answer a `POST` with `Content-Type: application/json`, one JSON-RPC response per request.
- A server MUST NOT require a session: a request without `Mcp-Session-Id` is served as any other.
- A server MUST support the protocol versions `2025-11-25`, `2025-06-18` and `2025-03-26`.
- A request with an `Origin` header of a host other than a loopback one gets `403`, as MCP asks servers to check
  the origin against DNS rebinding, unless the server is set up to allow that origin. A request without `Origin`,
  as from an agent or a test, is served.

## Client

A client MUST work with any MCP server too, so it accepts more than a server of the contract sends:

- It sends `Accept: application/json, text/event-stream`.
- It reads a response of `text/event-stream` as well: the JSON-RPC response is the `data` of the event that carries
  the `id` of the request; other events, such as notifications, are skipped.
- When the response to `initialize` carries `Mcp-Session-Id`, the client sends that header with every next request.
- After `initialize` it sends `MCP-Protocol-Version` with the negotiated version on every request, as MCP 2025-06-18
  asks: a stateless server reads the version of each call from it, and takes a request without it for
  `2025-03-26`, as MCP says.
- Its HTTP timeout is longer than the longest wait it asks for; see [`events_wait`](tools/README.md).

## Handshake

Before the first call the client sends `initialize`, then the `notifications/initialized` notification.
A stateless server keeps nothing of it, but the client learns from the result:

- the protocol version both sides speak;
- `serverInfo.name` and `serverInfo.version`: the product and its version, for messages and logs; a client does not
  branch on them;
- the contract version, in `_meta`:

```json
{
    "protocolVersion": "2025-11-25",
    "serverInfo": {"name": "Buggregator Trap", "version": "1.27.0"},
    "capabilities": {"tools": {"listChanged": false}, "resources": {"subscribe": false, "listChanged": false}},
    "_meta": {"buggregator.dev/contract": "1"}
}
```

A client finds what a server supports with `tools/list`: the tools it lists and the arguments in their
`inputSchema`. A server without `buggregator.dev/contract` implements no version of the contract.

## Authentication

A server MAY ask for a token. Then every request carries it:

```http
Authorization: Bearer <token>
```

- The `Bearer` scheme is matched in any case.
- A request without the token or with another scheme gets `401` with `WWW-Authenticate: Bearer`; one with a wrong
  token gets `401` with `WWW-Authenticate: Bearer error="invalid_token"`. Neither gets a JSON-RPC body.
- The token check goes before any other: a request without the token learns nothing of the server.
