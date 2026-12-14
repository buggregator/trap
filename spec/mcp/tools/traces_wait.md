# `traces_wait`

Waits until the traces changed after a cursor that match the filter of [`traces_list`](traces_list.md) number
`count`, and returns them: a client calls it instead of polling `traces_list` while the code it has triggered runs.

Before the contract: none in Trap, none in Server.
Schemas: [input](../schemas/traces_wait.input.json), [output](../schemas/traces_wait.output.json).

## Arguments

| Argument  | Type             | Default | Meaning                                                           |
| --------- | ---------------- | ------- | ----------------------------------------------------------------- |
| `since`   | string           |         | The `cursor` to wait from                                         |
| filter    |                  |         | The filter arguments of [`traces_list`](traces_list.md#arguments) |
| `count`   | integer, 1 to 50 | 1       | The number of traces to wait for; the most traces to return       |
| `timeout` | number, 0 to 50  | 30      | Seconds to wait at most                                           |

## Output

The output of [`traces_list`](traces_list.md#output) with the same `since`, filter, `order: oldest` and
`limit: count`, and `timed_out`. The start, the changes while waiting, the limits and the errors are those of
[`events_wait`](events_wait.md).

## Waiting for a trace to be whole

A trace comes in parts: an SDK sends its spans in batches, each service of a distributed trace its own. A trace
counts when a change makes it match the filter, as an event does in `events_wait`; a change that leaves it short
of the filter does not end the wait. So the filter is the condition to wait for, and the server checks it on each
batch:

- the spans the client needs: `spans`, as `{"trace_id": "<id>", "spans": {"op": "db*"}}`;
- the root of the service: `has_root: true`, a sign that the service is done with the request;
- a number of spans: `min_spans`;
- a failure: `has_errors: true`.

An agent waits so in one call, where checking each change itself would take a `traces_wait` and a `trace_get` per
batch. A check the filter cannot express, as "three queries to MySQL", is the client's: it waits on with the
returned cursor, reads the trace with `trace_get` and `format: spans` at each return, and stops when its check
holds or at its own deadline. No call polls: each wait returns on a change that matches.

```text
traces_list  {"limit": 0}                                          → cursor, before the client runs the code
traces_wait  {"since": cursor, "trace_id": id, "has_root": true}   → the trace once its root has arrived
trace_get    {"trace_id": id, "format": "spans"}                   → the spans to check
```

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.
