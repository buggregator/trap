# Buggregator MCP contract

Status: **draft**, not implemented yet.

The contract of the MCP tools that Buggregator Trap and Buggregator Server share, so that one client, such as
`Buggregator\Trap\Client\Mcp`, reads both. An agent gets the same tools; code gets outputs it can rely on.

The key words MUST, MUST NOT, SHOULD and MAY are used as in [RFC 2119](https://www.rfc-editor.org/rfc/rfc2119).
A server is Trap or Buggregator Server; a client is code or an agent that calls the tools.

| File                                           | Covers                                                               |
| ---------------------------------------------- | -------------------------------------------------------------------- |
| [transport.md](transport.md)                   | HTTP, the handshake, sessions, authentication                        |
| [conventions.md](conventions.md)               | Names, fields, structured output, assets, renamed tools, errors      |
| [tools/README.md](tools/README.md)             | The tools of the contract, their old names, what is specified so far |
| [tools/event_filter.md](tools/event_filter.md) | The filter of `events_list`, `events_wait` and `events_clear`        |
| [tools/events_list.md](tools/events_list.md)   | `events_list`                                                        |
| [tools/events_wait.md](tools/events_wait.md)   | `events_wait`                                                        |
| [tools/event_get.md](tools/event_get.md)       | `event_get`                                                          |
| [tools/event_delete.md](tools/event_delete.md) | `event_delete`                                                       |
| [tools/events_clear.md](tools/events_clear.md) | `events_clear`                                                       |
| [tools/event_pin.md](tools/event_pin.md)       | `event_pin`                                                          |
| [schemas/](schemas/)                           | JSON Schema of the input and the output of each specified tool       |

## Scope

The contract covers the tools a client needs to read what an application sent: events, traces, waiting for them,
deleting and pinning them. The other tools of a server, such as the profiler, the Xdebug debugger or the mock rules,
stay out of it: they serve agents and change with them.

Where the two servers behave differently today, the contract takes what is right, not what one of them does.

## Versioning

The contract has a version of its own, `0` while it is a draft. A server tells the version it implements in the
result of `initialize`; see [transport.md](transport.md#handshake). Within one major version a tool gains arguments
and output fields only; a rename or a removal goes through a [renamed tool](conventions.md#renamed-tools).
