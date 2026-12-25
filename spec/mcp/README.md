# Buggregator MCP contract

Status: **draft**, not implemented yet.

The contract of the MCP tools that Buggregator Trap and Buggregator Server share, so that one client, such as
`Buggregator\Trap\Client\Mcp`, reads both. An agent gets the same tools; code gets outputs it can rely on.

The key words MUST, MUST NOT, SHOULD and MAY are used as in [RFC 2119](https://www.rfc-editor.org/rfc/rfc2119).
A server is Trap or Buggregator Server; a client is code or an agent that calls the tools.

| File                                             | Covers                                                                         |
| ------------------------------------------------ | ------------------------------------------------------------------------------ |
| [transport.md](transport.md)                     | HTTP, the handshake, sessions, authentication                                  |
| [conventions.md](conventions.md)                 | Names, fields, structured output, assets, renamed tools, errors                |
| [migration.md](migration.md)                     | What the contract changes for the clients of Trap 1.29, Server 2.21 and 2.23   |
| [tools/README.md](tools/README.md)               | The tools of the contract, their old names, what is specified so far           |
| [tools/event_filter.md](tools/event_filter.md)   | The filter of `events_list`, `events_wait`, `events_clear` and `events_facets` |
| [tools/events_list.md](tools/events_list.md)     | `events_list`                                                                  |
| [tools/events_wait.md](tools/events_wait.md)     | `events_wait`                                                                  |
| [tools/events_facets.md](tools/events_facets.md) | `events_facets`                                                                |
| [tools/event_get.md](tools/event_get.md)         | `event_get`                                                                    |
| [tools/event_delete.md](tools/event_delete.md)   | `event_delete`                                                                 |
| [tools/events_clear.md](tools/events_clear.md)   | `events_clear`                                                                 |
| [tools/event_pin.md](tools/event_pin.md)         | `event_pin`                                                                    |
| [tools/traces_list.md](tools/traces_list.md)     | `traces_list` and its filter                                                   |
| [tools/traces_wait.md](tools/traces_wait.md)     | `traces_wait`                                                                  |
| [tools/trace_get.md](tools/trace_get.md)         | `trace_get`                                                                    |
| [tools/logs_list.md](tools/logs_list.md)         | `logs_list` and its filter                                                     |
| [tools/logs_wait.md](tools/logs_wait.md)         | `logs_wait`                                                                    |
| [schemas/](schemas/)                             | JSON Schema of the input and the output of each specified tool                 |

## Scope

The contract covers the tools a client needs to read what an application sent: events, traces and log lines,
waiting for them, counting, deleting and pinning events. The other tools of a server, such as the profiler, the Xdebug debugger or the mock rules,
stay out of it: they serve agents and change with them.

Where the two servers behave differently today, the contract takes what is right, not what one of them does.

## Versioning

The contract has a version of its own: `1` is the first released version, `0` was the draft. A server tells the
version it implements in the result of `initialize`; see [transport.md](transport.md#handshake). Within one major
version a tool gains arguments and output fields only, and [error kinds](conventions.md#error-kinds) grow; a rename or a
removal goes through a [renamed tool](conventions.md#renamed-tools).
