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

A trace, a span and a log line take their field names from the web UI the same way: from the payloads of
`/api/traces` and `/api/logs` of the frontend both servers serve. Three rules of this page win over the web UI:

- a [time](#time) is a number, named `timestamp` or `<what>_timestamp`, as `received_at` becomes `timestamp`;
- the ID of an event is `uuid` wherever it shows, as the `id` of a related error of a trace. A log line keeps its
  own `id`, which for a Monolog record equals the `uuid` of its event;
- a field the contract gives another meaning than the web UI gets another name. Where the two servers already
  mean different things by one name, the contract picks one meaning and keeps the name: `related_log_count` and
  `error_logs` count every log source, as Server 2.21 counts the first and Trap the second.

An empty map is `null` where the web UI gets `null` for it, as `attributes` of a span or a log line.

## Time

- A time in an output is a number: Unix seconds, with the microseconds as its fraction, as `1765104642.033412`.
  There is no ISO 8601 copy of it, even where the web UI gets ISO 8601, as `received_at` of a trace.
- The main time of an item is `timestamp`: when an event was caught, a log line made, a trace started. Another time
  of the same item is `<what>_timestamp`, as `end_timestamp` or `updated_timestamp`.
- A time a sender left out, or sent out of the years 1970 to 9999, is `null`, where the tool says it may be.
- A time in an argument, as `from` and `to`, takes a number as well as the forms the argument describes. An item's
  own time that the filter matches, passed back as `from` or `to`, takes that item in: the `timestamp` of an event
  or a log line, the `updated_timestamp` of a trace.

## Trace IDs

A trace ID, of an argument or a filter, matches in any case: a trace ID copied in capitals from a log finds the
trace and its log lines. Trace IDs are hexadecimal, so case tells nothing apart.

## Reading a stream

Events, traces and log lines come as streams a client reads on, and every `*_list` tool of them reads alike:

- `since` takes the opaque `cursor` of a previous call: only the items added or changed after it. A cursor belongs
  to its stream, the `*_list` and `*_wait` of events, of traces or of log lines, and `events_clear` for events. A
  cursor starts with the mark of its stream, the same on every server: `e.` for events, `t.` for traces, `l.` for
  log lines; the rest is the server's own. A cursor of another stream, of this store, another or another server,
  is an [argument error](#errors): taken as one of another store, it would read as "all the items", and
  `events_clear` would delete every event. A client reads nothing out of a cursor; the mark is for the servers.
- A cursor belongs to the store of its stream, not to the process: a server whose store outlives a run, as on a
  database, keeps its cursors valid across runs. A cursor of another store, one the server no longer has, as of an
  earlier run of Trap, whose store lives in memory: the `*_list` and `*_wait` tools read it as all the items, and
  `events_clear` refuses it. The tool pages say "of another store" for it.
- The returned `cursor` is the `since` of the next call; with `order: oldest`, passing it on misses no item.
- `limit: 0` returns no items, only the cursor of the latest change: the point a client takes before it runs the
  code it watches.
- `order: oldest` pages through the items in the order they changed; `order: newest` returns the latest `limit` of
  them, newest first. `has_more` tells that matching items were left out. A tool MAY sort `newest` by a time of
  the item rather than by its change, and then says so, as `logs_list`.
- Each stream has a `*_wait` tool: it returns once items changed after `since` match the filter of its `*_list`
  tool, or when its `timeout` runs out. A client waits on, with the returned cursor, instead of polling.
- A tool MAY page by `offset` too, where a server had it before the contract, as `logs_list`.
- A `*_list` tool MAY stop checking items after a time limit, as [`events_list`](tools/events_list.md#time-limit)
  does: it returns the matching items found so far with `has_more: true`, and with `order: oldest` the `cursor` goes
  on from the first item left unchecked.

## Structured output

- A tool that returns an object declares its `outputSchema` and sends the object as `structuredContent`.
- A tool whose `format` argument picks between text and an object, as `event_get` and `trace_get`, declares no
  `outputSchema`: MCP requires `structuredContent` from a tool that declares one, and its text has none. It sends the
  object as `structuredContent` all the same, and its `*.output.json` here describes that object.
- `content` does not repeat the object as JSON text by default: a client of the contract reads `structuredContent`.
  This departs from the SHOULD of MCP to send that copy, on purpose: it doubles every result in the context of an
  agent whose host passes both. A server MAY offer a switch for older clients that read only `content`; with it on,
  `content` starts with a text item of the object as JSON. Trap: `TRAP_MCP_CONTENT_JSON=1`. A server on the MCP Go
  SDK sets `Content` to an empty, non-nil list, or the SDK adds the copy itself.
- A server MUST send the JSON copy, switch or not, to a client of protocol `2025-03-26`: that version has no
  `structuredContent`, and the copy is all such a client gets. A stateless server tells the version of a call by
  its `MCP-Protocol-Version` header, a request without it being of `2025-03-26`; see
  [transport.md](transport.md#client). A Go SDK handler reads the header from the request of the call.
- The `inputSchema` and `outputSchema` a server sends are whole: no `$ref` to another document. The schemas here
  refer to each other to be read once; a server inlines them. MCP SDKs resolve a schema without a loader, and a
  reference they cannot follow fails the tool list.
- An `inputSchema` a server sends is flat: `type: object`, every argument in its own `properties` with its type,
  description and default, `additionalProperties: false`, and no `allOf`, `anyOf` or `oneOf` at its root. Model
  hosts refuse a tool whose input schema combines schemas at the root, the Anthropic API among them, and that fails
  the whole request; the MCP Go SDK fills in only the defaults of the root `properties`. The input files here
  combine a tool's own arguments with a filter file by `allOf`, with an `{}` placeholder per filter argument, and
  `unevaluatedProperties: false`: to inline one, put the filter's property schemas in place of the placeholders and
  drop the `allOf`. A rule between arguments, as "exactly one of `uuid` and `uuids`", is no root combiner either:
  the tool checks it and answers an argument error.
- Elsewhere, to inline, put each referred definition in place of its `$ref`, or move all of them to the `$defs` of
  the root and point the `$ref`s there; a `#/...` pointer of a file pasted deeper no longer finds its target. Drop
  `$id` and `$schema`, of the root too: MCP 2025-11-25 reads a schema without `$schema` as 2020-12, and older
  clients compiled with another draft refuse the 2020-12 URI. A property schema is an object, `{}` at the least, never `true`: the
  MCP schema types `properties` as objects, and the TypeScript SDK refuses a tool list with a boolean one.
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
- `reason` is one of the values the tool lists, and the other fields are those of the reason:
  - `too_large`: `size` and `limit`, in bytes of the encoded JSON;
  - `too_many`: `count` and `limit`, in items, as `spans_omitted` of `trace_get`; the first `limit` items are
    returned.

## Arguments

- An argument a tool does not declare fails the call with the list of the arguments it takes, and nothing runs.
  Ignored, a misspelt filter would widen the call.
- A server MAY declare arguments of its own beyond those of the contract, as the filters Server 2.21 had: a client
  of the contract does not send them, and an agent sees them in `tools/list`. They narrow the call only.
- A condition that takes nothing, as an empty list, fails the call rather than being left out. A tool MAY take an
  empty string as no condition, where a server took it so before the contract, and for the other strings of the
  same filter so that they read alike; its page says for which arguments, as `logs_list`, `traces_list` and
  `trace_get`.
- An argument sent with the default its schema declares, or as `null`, means the same as one left out, but where a
  tool page says otherwise, as `events_clear`, which refuses any argument sent as `null`: a server MAY
  fill in the defaults before the tool runs, as the MCP Go SDK does. A rule that an argument must not be sent, as
  with `limit: 0`, holds for an argument other than its default. A server whose SDK checks the arguments against
  the schema first MAY refuse a `null` as an argument error; a client leaves an argument out rather than sending
  `null`.

## Errors

| Case                                                                | Answer                                       |
| ------------------------------------------------------------------- | -------------------------------------------- |
| Unknown tool                                                        | JSON-RPC error `-32602` (invalid params)     |
| A missing or malformed argument, an argument the tool does not take | A result with `isError: true` and the reason |
| The tool ran and failed: no such event, a filter's limit            | A result with `isError: true` and the reason |
| Unknown resource                                                    | JSON-RPC error `-32002`                      |

- An argument error is a result with `isError`, as MCP 2025-11-25 has input validation errors: the model sees the
  reason and fixes its call, where a host may hide a protocol error from it.
- A server whose SDK checks the arguments against the schema before the tool runs, as the MCP Go SDK does, MAY
  answer such an error with `-32602`. A client takes either as a failed call.
- The message of an error says what to do next when there is something to do, as which tool gives the current IDs.
- Where a tool page says a case "fails the call", it is an argument error unless it names `-32602`.

## Renamed tools

A tool renamed by the contract keeps its old name as a route to the same handler for the rest of the major version
of the server:

- The old name is not listed by `tools/list`: an agent sees the new tools only. It is callable: code written for it
  goes on working; code that read the JSON copy in `content` needs the switch of
  [Structured output](#structured-output) on.
- The old route takes the old arguments and returns the old output, whatever the new tool changed. Its errors name
  the old arguments too: a caller that retried with a new name would be refused. A rule of the new tool that keeps
  a call from deleting data holds for the old route too, as the rules on `since` of `events_clear`.
- What the contract changes for every tool changes for an old route too: the JSON copy in `content` only on the
  switch of [Structured output](#structured-output). An old argument takes the
  new forms of its value as well, as a number for `from` and `to`, and `limit: 0` where the old output has a
  `cursor` to return; an old route whose output has none, as `sentry_traces_list`, keeps its old meaning of
  `limit: 0`. The page of each tool lists the
  rest.
- Its result carries `_meta: {"buggregator.dev/deprecated": "renamed to <new name>"}`. A server SHOULD log the
  first call of each old name in a run.
- Once removed, a call of the old name gets an error that names the new one, not an unknown tool.
