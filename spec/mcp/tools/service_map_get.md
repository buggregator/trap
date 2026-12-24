# `service_map_get`

Which services call which, from the stored Sentry and OpenTelemetry traces: the service map of the web UI, without
its time buckets.

Before the contract: none in Trap; `service_map_get` in Server 2.23, changed in place, see
[For the clients of Server 2.23](#for-the-clients-of-server-223).
Schemas: [input](../schemas/service_map_get.input.json), [output](../schemas/service_map_get.output.json).

## Arguments

| Argument     | Type                         | Default       | Meaning                                                       |
| ------------ | ---------------------------- | ------------- | ------------------------------------------------------------- |
| `project`    | string or list               |               | Only the calls and requests sent to these projects            |
| `from`, `to` | [time](event_filter.md#time) | the last hour | Only the calls and requests that started in this span of time |

- Without `from` and `to` the map covers the last hour. With only `to` it has no start: every call up to `to`.
  `from: 0` has no start either, as `window: all` of Server 2.23: without `to`, every stored call, of an unknown
  start too, and `rpm` over the time the calls cover. Otherwise a call or request of an unknown start is in no
  period: with a `to`, `from: 0` takes every call up to `to` of a known start.
- An empty `project`, a string or a list, fails the call, as a [condition that takes nothing](event_filter.md#conditions-that-take-nothing).

## Output

```json
{
    "from_timestamp": 1766596400.12,
    "to_timestamp": 1766600000.12,
    "nodes": [
        {"id": "billing", "label": "billing", "kind": "service", "request_count": 12, "error_count": 0,
         "error_rate": 0, "rpm": 0.2, "avg_duration_ms": 48.25, "p95_duration_ms": 90.5},
        {"id": "pg", "label": "DB: pg", "kind": "external", "request_count": 30, "error_count": 1,
         "error_rate": 0.033, "rpm": 0.5, "avg_duration_ms": 3.1, "p95_duration_ms": 7.75}
    ],
    "edges": [
        {"source": "billing", "target": "pg", "op_type": "db", "request_count": 30, "error_count": 1,
         "error_rate": 0.033, "rpm": 0.5, "avg_duration_ms": 3.1, "p95_duration_ms": 7.75, "trace_count": 12,
         "traces": [{"trace_id": "5b8efff798038103d269b633813fc60c", "timestamp": 1766599990.5, "duration_ms": 7.75, "is_error": true}]}
    ]
}
```

- A call is a span with a peer address, as `db` `pg` or `http` `billing`. Its `target` is the service that served
  it, the one whose entry transaction or span has the call as its parent; else the peer address, always the address
  for a database, cache or queue.
- `nodes` are the services by name, then what they call by address. A `service` served a request or made a call;
  an `external` node is any other target, counted by the calls into it. `label` is the `id`; a database, a cache
  or a queue has its kind before it, as `DB: pg`, `Cache: redis`, `Queue: jobs`.
- `edges` are the calls from one node to another of one `op_type`, the most frequent first.
- A service counts its requests, the entry transactions it served; an edge and an external node count their calls.
  `error_rate` is `error_count` over `request_count`, to three decimals; `rpm` the requests per minute of the period.
  `avg_duration_ms` and `p95_duration_ms` are [milliseconds with a fraction](../conventions.md#time), null without
  a known duration; `p95_duration_ms` is the nearest rank.
- `trace_count` counts the traces with such a call. `traces` lists three of them at most, the failed ones first,
  then the newest: `timestamp` is the start of the earliest call of the trace (null when unknown), `duration_ms` the
  longest call (0 when unknown), `is_error` whether a call failed. Read one with [`trace_get`](trace_get.md).
- `from_timestamp` and `to_timestamp` bound the period `rpm` is of. `from_timestamp` is `from`, an hour before now
  without `from` and `to`, and with only `to` or `from: 0` the earliest call or request, else an hour before the end.
  `to_timestamp` is `to`, else now or the latest call or request, whichever is later. A period that would end at
  or before its start ends a minute after it.

## Errors

An argument error, as a malformed time or `from` later than `to`, is an [argument error](../conventions.md#errors).

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.

## For the clients of Server 2.23

Server 2.23 has `service_map_get` under this name already, so following the contract changes it in place:

| Server 2.23                                                            | Under the contract                                                    |
| ---------------------------------------------------------------------- | --------------------------------------------------------------------- |
| `window`: `15m`, `1h`, `24h`, `7d` or `all`                            | Gone: `from` with a duration, as `{"from": "15m"}`; `from: 0` for all |
| `project` a string                                                     | A string or a list                                                    |
| `from`, `to` as ISO 8601, `window_minutes`                             | `from_timestamp`, `to_timestamp`, numbers                             |
| `traces[].start_ts` as ISO 8601                                        | `traces[].timestamp`, a number                                        |
| `avg_duration_ms`, `p95_duration_ms`, `duration_ms` whole milliseconds | Numbers with a fraction                                               |
| An empty `project`: any project                                        | The call fails; leave the argument out                                |
| Added                                                                  | `from`, `to`                                                          |
