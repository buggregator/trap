# Conventions

## Names

- A tool is named `<subject>_<action>`: the plural for a collection (`events_list`, `events_wait`), the singular for
  one item (`event_get`, `event_pin`). A tool of one product area starts with it (`profiler_top`, `xdebug_stack`).
- Arguments and output fields are `snake_case`.
- An argument that names an item carries its kind: `uuid` for an event, `trace_id` for a trace.

## Event fields

An event in an output has the fields of the event the web UI gets, as both servers already send them to the same
frontend:

| Field         | Type    | Present                                     | Meaning                                                  |
| ------------- | ------- | ------------------------------------------- | -------------------------------------------------------- |
| `uuid`        | string  | always                                      | The ID of the event                                      |
| `type`        | string  | always                                      | `var-dump`, `smtp`, `monolog`, `sentry`, `profiler`, ... |
| `project`     | string  | always                                      | `default` for an event sent without a project            |
| `timestamp`   | number  | always                                      | When the event was caught; see [Time](#time)             |
| `is_pinned`   | boolean | always                                      | Pinned: kept by a clear, pushed out last                 |
| `is_sticky`   | boolean | when true                                   | Came to stay on top of the list of the web UI            |
| `replace_key` | string  | when the event is updated in place by a key | The key                                                  |

A tool adds fields of its own to these, such as `summary`; a field means the same in every tool.

## Time

- A time in an output is `timestamp`: Unix seconds as a number, with the microseconds as its fraction, as
  `1765104642.033412`. There is no ISO 8601 copy of it.
- A time in an argument, as `from` and `to`, takes a `timestamp` as well as the forms the argument describes.
  An event's own `timestamp` passed back as `from` or `to` takes that event in.

## Structured output

- A tool that returns an object declares its `outputSchema` and sends the object as `structuredContent`.
- `content` does not repeat the object as JSON text by default: a client of the contract reads `structuredContent`.
  A server MAY offer a switch for older clients that read only `content`; with it on, `content` starts with a text
  item of the object as JSON. Trap: `TRAP_MCP_CONTENT_JSON=1`.
- `content` still carries what is no copy of the object: the text of a tool that returns text, and the
  [links to assets](#assets).
- A tool that returns text sends it as one text item of `content`, without `structuredContent`.

## Assets

Bytes are never inlined in an output: no attachment, no body of binary data, no base64. An output gives an asset by
its metadata and its URI, and the client reads the bytes with `resources/read` when it needs them.

- The URI is `buggregator://events/{uuid}/assets/{asset}`. `{asset}` is an opaque ID of the asset within the event.
- An output lists the assets of an item in `assets`, one object each:

  | Field       | Type           | Meaning                                       |
  | ----------- | -------------- | --------------------------------------------- |
  | `uri`       | string         | The URI to pass to `resources/read`           |
  | `name`      | string         | The file name, as sent                        |
  | `mime_type` | string or null | The media type, as sent; null when none was   |
  | `size`      | integer        | The size in bytes                             |

- `content` holds a `resource_link` item for each of them too, for the MCP clients that follow such links.
- A server that has assets declares the `resources` capability and lists the URI template with
  `resources/templates/list`. `resources/list` MAY be empty: events come and go too often for a list of them.
- `resources/read` returns the bytes as one `blob` item, base64, with its `mimeType`. An unknown URI, or the asset of
  an event deleted since, gets the JSON-RPC error `-32002` (resource not found).
- Text that is the content of an event stays in the output: the text and HTML of a mail, the value of a dump, a text
  body of a request. Only bytes go to assets.

## Omitted content

A tool that cannot return a whole item, as a payload larger than its limit, returns the item without that part
and tells so in a field named `<part>_omitted`:

```json
"payload_omitted": {"reason": "too_large", "size": 13002342, "limit": 1048576}
```

- The omitted part is absent, not null: a client checks for the part itself.
- `reason` is one of the values the tool lists; `size` and `limit` are in bytes of the encoded JSON.

## Arguments

- An argument a tool does not declare fails the call with the list of the arguments it takes, and nothing runs.
  Ignored, a misspelt filter would widen the call.
- A condition that takes nothing, as an empty list, fails the call rather than being left out.

## Errors

| Case                                                     | Answer                                          |
| -------------------------------------------------------- | ----------------------------------------------- |
| Unknown tool, a missing or malformed argument            | JSON-RPC error `-32602` (invalid params)        |
| The tool ran and failed: no such event, a filter's limit | A result with `isError: true` and the reason    |
| Unknown resource                                         | JSON-RPC error `-32002`                         |

The message of an error says what to do next when there is something to do, as which tool gives the current IDs.

## Renamed tools

A tool renamed by the contract keeps its old name as a route to the same handler for the rest of the major version
of the server:

- The old name is not listed by `tools/list`: an agent sees the new tools only. It is callable: code written for it
  goes on working.
- The old route takes the old arguments and returns the old output, whatever the new tool changed. Its errors name
  the old arguments too: a caller that retried with a new name would be refused.
- Its result carries `_meta: {"buggregator.dev/deprecated": "renamed to <new name>"}`. A server SHOULD log the
  first call of each old name in a run.
- Once removed, a call of the old name gets an error that names the new one, not an unknown tool.
