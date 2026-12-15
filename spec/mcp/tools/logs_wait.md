# `logs_wait`

Waits until the log lines added after a cursor that match the filter of [`logs_list`](logs_list.md) number
`count`, and returns them: a client waits for an error log of any source while the code it has triggered runs.

Before the contract: none in Trap, none in Server.
Schemas: [input](../schemas/logs_wait.input.json), [output](../schemas/logs_wait.output.json).

## Arguments

| Argument  | Type              | Default | Meaning                                                       |
| --------- | ----------------- | ------- | ------------------------------------------------------------- |
| `since`   | string            |         | The `cursor` to wait from                                     |
| filter    |                   |         | The filter arguments of [`logs_list`](logs_list.md#arguments) |
| `count`   | integer, 1 to 200 | 1       | The number of lines to wait for; the most lines to return     |
| `timeout` | number, 0 to 50   | 30      | Seconds to wait at most                                       |

## Output

The output of [`logs_list`](logs_list.md#output) with the same `since`, filter, `order: oldest` and `limit: count`,
and `timed_out`. The start, the `timeout`, the time limit of a check and the errors are those of
[`events_wait`](events_wait.md); `count` goes up to 200 here. A line added or
changed after `since` counts, as `logs_list` lists it, a Monolog record updated in place by its `replace_key` too,
once, at its latest change; one gone before the wait returns, a record whose event is deleted or a line pushed out
of the store, is not listed and does not count.

The errors of one request, as they come: `{"since": "<cursor>", "trace_id": "<id>", "level": ["error", "fatal"]}`.

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.
