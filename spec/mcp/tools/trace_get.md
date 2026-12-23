# `trace_get`

Reads one trace by its ID: as text to read, by default, or as its spans, errors and repeated queries, for code.

Before the contract: `get_trace` in Trap, which gave text; `sentry_trace_get` in Server, renamed `trace_get` in
Server 2.21, which gives a tree of spans as JSON.
Schemas: [input](../schemas/trace_get.input.json), [output](../schemas/trace_get.output.json).

## Arguments

| Argument     | Type                  | Default | Meaning                                                            |
| ------------ | --------------------- | ------- | ------------------------------------------------------------------ |
| `trace_id`   | string, required      |         | From `traces_list`, the `trace_id` field of an event or a log line |
| `project`    | string                |         | Only the part of the trace sent to this project                    |
| `format`     | `text` or `spans`     | `text`  | What to return                                                     |
| `max_length` | integer, 100 or more  | 50 000  | `text` only: the length to cut the text at                         |
| `max_spans`  | integer, 1 to 2 000   | 300     | `spans` only: the most spans to return, the earliest first         |

`max_length` with `format: spans`, or `max_spans` with `format: text`, fails the call.

## `format: text`

One text item in `content`, no `structuredContent`. So the tool declares no `outputSchema`; see
[Structured output](../conventions.md#structured-output). The text holds:

1. The header line: the trace ID, the number of spans, the services, sources and projects, the status and the time
   of the last change.
2. The findings, as repeated queries, the heaviest first; left out when there are none.
3. The tree of the spans, as Trap's console prints an OpenTelemetry trace.

A text longer than `max_length` characters is cut, and the text says so. A text is for reading: its layout is not
part of the contract.

## `format: spans`

The trace as an object in `structuredContent`:

```json
{
    "trace_id": "5b8efff798038103d269b633813fc60c",
    "duration_ms": 412.5,
    "transaction": {
        "id": "a1f0c3...",
        "transaction_name": "POST /checkout",
        "op": "http.server",
        "status": "ok",
        "is_error": false,
        "timestamp": 1765102242.033412,
        "end_timestamp": 1765102242.441002,
        "duration_ms": 407.59,
        "sources": ["sentry", "otel"],
        "span_id": "3a9d5f1b7c2e4801",
        "parent_span_id": null,
        "source": "sentry",
        "service_name": "shop",
        "profile_uuid": null,
        "attributes": {"http.request.method": "POST"}
    },
    "summary": {
        "status": "error",
        "span_count": 37,
        "error_count": 2,
        "failed_spans": 1,
        "exceptions": 1,
        "error_logs": 0
    },
    "spans": [
        {
            "span_id": "7c2e48013a9d5f1b",
            "parent_span_id": "3a9d5f1b7c2e4801",
            "op": "db.sql.query",
            "description": "SELECT * FROM products WHERE id = ?",
            "status": "ok",
            "start_offset_ms": 12.4,
            "duration_ms": 1.9,
            "is_error": false,
            "source": "sentry",
            "service_name": "shop",
            "peer_type": "db",
            "peer_address": "mysql:3306",
            "attributes": {"db.system": "mysql"}
        }
    ],
    "n_plus_one": [
        {
            "transaction_id": "a1f0c3...",
            "query": "SELECT * FROM products WHERE id = ?",
            "count": 5,
            "total_ms": 9.5,
            "origin": "/app/src/Checkout/PriceCalculator.php:31",
            "span_ids": ["7c2e48013a9d5f1b", "7c2e48013a9d5f1c", "7c2e48013a9d5f1d", "7c2e48013a9d5f1e", "7c2e48013a9d5f1f"]
        }
    ],
    "related_errors": [
        {
            "uuid": "0b9e4a1c-...",
            "span_id": "7c2e48013a9d5f1b",
            "exception_type": "RuntimeException",
            "exception_value": "Payment declined",
            "frame": {"file": "src/Checkout/Pay.php", "line": 57, "function": "App\\Checkout\\Pay::charge"},
            "timestamp": 1765102242.401
        }
    ],
    "related_log_count": 4
}
```

- `transaction` is the [root](traces_list.md#the-root-of-a-trace) transaction; null while none has arrived. Its
  `parent_span_id`, `is_error` and `attributes` are those of a span: `parent_span_id` is not null when the root
  continues a remote call; `is_error` as in
  [Errors of a trace](traces_list.md#errors-of-a-trace); `attributes`, null when it has none, are those of an
  OpenTelemetry entry span or of a Sentry span-stream segment, and `contexts.trace.data` of a Sentry transaction.
- A span of the root's ID, sent beside the root transaction, stands for the root: it stays in `spans`, `summary`
  counts it and not the transaction, and a client takes it for the root node of the tree. `transaction` keeps the
  fields of the transaction as sent, so any of them, as `status`, `is_error` or `attributes`, may differ from that
  span's. `max_spans` may cut that span as any other, as when its start is unknown and it comes last; it is counted
  in `spans_omitted` then, and `transaction` is all a client has of the root.
- `start_offset_ms` of a span counts from `transaction.timestamp`; while `transaction` or its `timestamp` is null,
  from the earliest known start of any span, so no span has a negative one then. A span that started before the
  root transaction has a negative one.
- `summary` holds the counts and the `status` of the trace of [`traces_list`](traces_list.md#output).
- `spans` is a flat list, the earliest start first, the spans of an unknown start last in the order they arrived:
  `max_spans` keeps the first of this order. A client builds the tree by `parent_span_id`. The list holds every
  span, and every other transaction as the span where a request entered another service, with
  `is_transaction: true` and its `transaction_id`. A span whose parent is not in the trace has that ID all the same.
- A span of an unknown start or end has a `start_offset_ms` or `duration_ms` of null.
- `trace_id` matches in any case, as every [trace ID](../conventions.md#trace-ids). An empty `project` fails
  the call; leave it out for the whole trace.
- `status` of a span is as sent, which differs between Sentry and OpenTelemetry: `is_error` tells a failure of
  either, as in [Errors of a trace](traces_list.md#errors-of-a-trace).
- `peer_type` and `peer_address` tell what the span called, as the web UI shows it: `db`, `http`, `cache`, `queue`
  or `unknown`, and the host, as `mysql:3306`, or null. A transaction in `spans` has both null.
- `n_plus_one` lists the groups of repeated queries: the query with its values as `?`, the number of spans and their
  summed duration, where in the code, when the spans tell it, and the IDs of the spans.
- `related_errors` lists the Sentry errors of the trace, the newest first, as the web UI does, with `uuid` for its
  `id`: the `uuid` for `event_get`, the span they were raised in when the SDK tells it, the type and value of the
  exception, and `frame`: the innermost frame of the application, else the innermost one, as `file`, `line` and
  `function`, or null without a stack trace.
- `related_log_count` counts the log lines of the trace, of every source, as Server 2.21 counts them:
  `logs_list` with the `trace_id` lists them. Trap's web UI leaves the Monolog records out of its own count, as its
  tab lists the Sentry logs only; the tool does not.
- `duration_ms` is of the whole trace, from the earliest start to the latest end of any span, as `duration_ms` of
  its `traces_list` row; `transaction.duration_ms` is of the root alone.
- More spans than `max_spans`: the earliest `max_spans` are returned, and
  `"spans_omitted": {"reason": "too_many", "count": 1200, "limit": 300}` tells how many there were: `count` is the
  length `spans` would have, without the root transaction: one less than `summary.span_count`, or the same when a
  span has the root's ID and stays in the list in its place. The
  summary, the
  repeated queries, the related errors and `related_log_count` cover the whole trace all the same.
- `attributes` of a span is null when it has none.

## Errors

- No trace of the `trace_id`, or none of the `project`: a result with `isError: true` of
  [kind](../conventions.md#error-kinds) `not_found` that tells to call `traces_list` for the current IDs.
- No `trace_id`, an unknown `format`, an argument of the other format, an argument the tool does not take:
  an [argument error](../conventions.md#errors).

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.

## The old route

`get_trace` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `trace_get`: it takes `id` for
`trace_id`, and `max_length`, and returns the text.

## For the clients of Server 2.21

Server 2.21 has `trace_get` under this name already, so following the contract changes it in place:
[migration.md](../migration.md#trace_get) lists every change. `sentry_trace_get` becomes its old route.
