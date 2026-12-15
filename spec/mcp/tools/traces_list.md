# `traces_list`

Lists the traces changed after a cursor that match a filter, one row per trace, and returns the cursor to read the
next ones from. A trace holds the Sentry transactions and spans and the OpenTelemetry spans of one trace ID.

Before the contract: `list_traces` in Trap; `sentry_traces_list` in Server, renamed `traces_list` in Server 2.21.
Schemas: [input](../schemas/traces_list.input.json), [output](../schemas/traces_list.output.json).

## Arguments

| Argument          | Type                         | Default  | Meaning                                                                        |
| ----------------- | ---------------------------- | -------- | ------------------------------------------------------------------------------ |
| `since`           | string                       |          | The `cursor` of a previous call: the traces changed after it                   |
| `trace_id`        | string or list               |          | Only these traces                                                              |
| `project`         | string or list               |          | Only the part of each trace sent to these projects                             |
| `source`          | `sentry` or `otel`           |          | Only the traces with a part from this source                                   |
| `has_errors`      | boolean                      | `false`  | Only the traces with an error; see [Errors](#errors-of-a-trace)                |
| `n_plus_one`      | boolean                      | `false`  | Only the traces with a repeated query                                          |
| `service`         | string or list               |          | Only the traces with a part of these services                                  |
| `name`            | string                       |          | Only the traces whose `transaction_name` matches                               |
| `min_duration_ms` | number                       |          | Only the traces that last this long or longer                                  |
| `spans`           | object or list               |          | Only the traces with spans that match; see [Span conditions](#span-conditions) |
| `min_spans`       | integer, 1 or more           |          | Only the traces of at least this many spans (`span_count`)                     |
| `has_root`        | boolean                      |          | `true`: only the traces whose root has arrived; `false`: not yet               |
| `from`, `to`      | [time](event_filter.md#time) |          | Only the traces last changed in this span of time                              |
| `search`          | string                       |          | [Words](event_filter.md#search) the spans of a trace hold                      |
| `regex`           | boolean                      | `false`  | `search` is a PCRE pattern                                                     |
| `order`           | `oldest` or `newest`         | `oldest` | As in [Reading a stream](../conventions.md#reading-a-stream)                   |
| `limit`           | integer, 0 to 100            | 20       | The most traces; `0`: the cursor of now                                        |

- `project` narrows the trace too: a row sums up only the part of the trace sent to those projects.
- `service` and `name` match the whole value in any case, with `*` for any characters: `GET /api/*`. `service`
  matches any service of the trace; `*` takes a trace without services too.
- `search` looks through the names of the spans (a Sentry span is named `op: description`), their status messages,
  attributes and events, such as an exception with its message, and the attributes of OpenTelemetry resources.
- `min_duration_ms` compares `duration_ms` of the row, the whole trace; a trace of unknown duration does not match.
- A condition that takes nothing, as an empty list or an empty string, fails the call, as in
  [the event filter](event_filter.md#conditions-that-take-nothing), and so does `regex: true` without `search`. `limit: 0` takes no other argument, but one at its
  default; see [Arguments](../conventions.md#arguments).

### Span conditions

`spans` asks for spans of the trace: one condition, an object, or a list of them. A trace matches when each
condition is met by a span of it; two conditions may be met by the same span. "A `POST /checkout` entry and a
query to MySQL":

```json
{"spans": [{"op": "http.server", "description": "POST /checkout"}, {"op": "db*", "attributes": {"db.system": "mysql"}}]}
```

A condition holds the fields of a [span of `trace_get`](trace_get.md#format-spans), all of which the span must
match, at least one:

| Field          | Matches                                                                                         |
| -------------- | ----------------------------------------------------------------------------------------------- |
| `op`           | The operation, as `db.sql.query`                                                                |
| `description`  | The description, as the SQL or the URL; an OpenTelemetry span's name                            |
| `service_name` | The service                                                                                     |
| `source`       | `sentry` or `otel`                                                                              |
| `peer_type`    | `db`, `http`, `cache`, `queue`, `unknown`                                                       |
| `is_error`     | `true` for a failed span, `false` for another                                                   |
| `attributes`   | An object: each attribute given must match, as [`where`](event_filter.md#fields) matches fields |

- A string matches the whole value in any case, with `*` for any characters; a number an equal number; a list of
  values any of them, in every field but `is_error`, which takes one boolean. A span without the field does not match. A condition with a field no span has, with no
  field, or with an empty string or an empty list, fails the call.
- Every transaction counts as a span here, the root transaction too, unlike `spans` of `trace_get`, which leaves
  the root out: `{"op": "http.server"}` matches the root. A transaction and a span of the same ID are one span, the
  span, as in `spans` of `trace_get`.
- The conditions look at the part of the trace sent to `project` when it is given.

### Whether the root has arrived

`has_root: true` keeps the traces whose [root](#the-root-of-a-trace) transaction has arrived: a Sentry transaction,
or the entry span of an OpenTelemetry service, which the SDK exports when it ends, after its children. So the root
tells that the service is done with the request, though a distributed trace may still get the parts of other
services.

## Output

```json
{
    "traces": [
        {
            "trace_id": "5b8efff798038103d269b633813fc60c",
            "transaction_id": "a1f0c3...",
            "transaction_name": "POST /checkout",
            "op": "http.server",
            "status": "error",
            "root_status": "ok",
            "timestamp": 1765102242.033412,
            "updated_timestamp": 1765102243.512001,
            "duration_ms": 412.5,
            "services": ["shop", "payments"],
            "sources": ["sentry", "otel"],
            "projects": ["default"],
            "span_count": 37,
            "error_count": 2,
            "failed_spans": 1,
            "exceptions": 1,
            "error_logs": 0,
            "n_plus_one_count": 1
        }
    ],
    "cursor": "t.5f3a9c1e:118",
    "has_more": false
}
```

| Field               | Type           | Meaning                                                                                              |
| ------------------- | -------------- | ---------------------------------------------------------------------------------------------------- |
| `trace_id`          | string         | The ID to pass to `trace_get`                                                                        |
| `transaction_id`    | string or null | The root transaction; null while none has arrived                                                    |
| `transaction_name`  | string or null | The name of the root; see [The root of a trace](#the-root-of-a-trace)                                |
| `op`                | string or null | The operation of the root, as `http.server`                                                          |
| `status`            | string         | Of the whole trace: `error` when `error_count` is above 0, else `root_status`, `ok` when it is empty |
| `root_status`       | string         | The status of the root as sent; empty when it sent none                                              |
| `timestamp`         | number or null | When the root started                                                                                |
| `updated_timestamp` | number         | The time of the latest change of the trace; see [The cursor](#the-cursor)                            |
| `duration_ms`       | number or null | From the earliest start to the latest end of any span, work after the root ends included             |
| `services`          | list           | The services of the trace, in the order they started                                                 |
| `sources`           | list           | `sentry`, `otel`: Sentry first                                                                       |
| `projects`          | list           | The projects the parts of the trace were sent to                                                     |
| `span_count`        | integer        | The spans and transactions                                                                           |
| `error_count`       | integer        | `failed_spans` + `exceptions` + `error_logs`                                                         |
| `failed_spans`      | integer        | The spans and transactions of a failure status                                                       |
| `exceptions`        | integer        | The Sentry errors of the trace                                                                       |
| `error_logs`        | integer        | The log lines of the trace of the level `error` or `fatal`, of every source                          |
| `n_plus_one_count`  | integer        | The groups of repeated queries `trace_get` lists in `n_plus_one`                                     |

`status`, `root_status` and the counts are those of the trace list of the web UI 1.48, `error_logs` of every log
source, as Trap's web UI counts it; Server 2.21 left the Monolog records out.

### The root of a trace

The root is a transaction of the trace: a Sentry transaction, or the entry span of an OpenTelemetry service. Of
several, a transaction without a parent goes before one with a parent, as an entry span continuing a remote call;
then the earlier start, a known one before an unknown one; then the lower ID. `transaction_id`, `transaction_name`,
`op`, `root_status` and `timestamp` are those of the root.

While no transaction has arrived, the root is a span: the earliest span without a parent, and, when every span has
one, the earliest span whose parent has not arrived. Then `transaction_id` is null, and `transaction_name`, `op`,
`root_status` and `timestamp` are the description, the operation, the status as sent and the start of that span:
the description of a span is an OpenTelemetry span's name, and of a Sentry span its description without the op.

### Errors of a trace

A span fails with an OpenTelemetry status of `ERROR`, or a Sentry status of `internal_error`, `unknown_error` or
`error`. `has_errors: true` keeps the traces whose `error_count` is above 0: a failed span, a Sentry error of the
trace, or an error log line of it.

## The cursor

A trace changes when a span or a transaction of it arrives, and whenever one of its counts changes: a Sentry error
or an error or fatal log line of it arriving, a Monolog record of it replaced into or out of those levels, an error
event of it deleted with `event_delete`. Other log lines change nothing of the row, nor the trace. A log line or an
error of any source pushed out by a limit or removed by a clear, as `events_clear`, changes the counts, not the
trace: it is no news of the trace. So `has_errors: true` with `since`,
and `traces_wait` with it, see a trace whose error came after its spans.
A changed trace is listed again, once, at its latest change, and `updated_timestamp` is the time of that change.
The rest is as in [`events_list`](events_list.md#the-cursor), and so is the
[time limit](events_list.md#time-limit), which a long `search` may reach.

## Errors

As in [`events_list`](events_list.md#errors).

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.

## The old route

`list_traces` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `traces_list`:

- It takes its arguments of before only: `since`, `limit`, `project`, `source`, `errors_only` where `has_errors`
  is now, `from`, `to`, `service`, `name`, `min_duration_ms`, `search` and `regex`. The arguments `traces_list`
  gained fail the call: `trace_id`, `n_plus_one`, `spans`, `min_spans`, `has_root` and `order`. Their values take the new forms too: a number for `from` and `to`, and
  `limit: 0`.
- `errors_only` keeps the traces with a failed span or transaction, as before: unlike `has_errors`, not those with
  only a Sentry error or an error log line.
- Its rows are those of before: `id`, `name`, `service` (of the root), `services`, `sources`, `projects`, `spans`
  (the span count), `duration_ms`, `error` (a failed span or transaction), `findings` (the count of every kind of
  finding, not only repeated queries) and `updated` as ISO 8601.
- `search` takes words, as in `traces_list`.
- It shares the cursor of `traces_list`: it lists a trace again when only its counts change, and `updated` is the
  time of the latest change, as `updated_timestamp`. Before the contract it did so for spans and transactions only.

## For the clients of Server 2.21

Server 2.21 has `traces_list` under this name already, so following the contract changes it in place:
[migration.md](../migration.md#traces_list) lists every change. `sentry_traces_list` becomes its old route.
