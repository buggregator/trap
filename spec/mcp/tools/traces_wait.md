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

A trace comes in parts: an SDK sends its spans in batches, each service of a distributed trace its own. A trace is
returned at its first change after `since`, likely before all its spans have arrived. The server does not know when
a trace is whole, so a client that needs some span waits on:

1. `traces_list` with `{"limit": 0}` → the cursor, before the client runs the code.
2. `traces_wait` with `{"since": "<cursor>", "trace_id": "<id>"}` → the trace when it changes, and a new cursor.
3. `trace_get` with `{"trace_id": "<id>", "format": "spans"}`: when the spans the client needs are there, it is done.
4. Otherwise `traces_wait` again with the new cursor, until the next change or the client's own deadline.

No call polls: each wait returns when the trace changes.

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.
