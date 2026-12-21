# `events_wait`

Waits until the events changed after a cursor that match a [filter](event_filter.md) number `count`, and returns
them: a client calls it instead of polling `events_list` while the code it has triggered runs.

Before the contract: `wait_for_events` in Trap; none in Server.
Schemas: [input](../schemas/events_wait.input.json), [output](../schemas/events_wait.output.json).

## Arguments

| Argument     | Type                   | Default   | Meaning                                                      |
| ------------ | ---------------------- | --------- | ------------------------------------------------------------ |
| `since`      | string                 |           | The `cursor` to wait from; see [The start](#the-start)       |
| filter       |                        |           | The arguments of [the event filter](event_filter.md)         |
| `count`      | integer, 1 to 50       | 1         | The number of events to wait for; the most events to return  |
| `timeout`    | number, 0 to 50        | 30        | Seconds to wait at most                                      |
| `include`    | `summary` or `text`    | `summary` | As in [`events_list`](events_list.md)                        |
| `max_length` | integer, 100 to 50 000 | 2 000     | As in [`events_list`](events_list.md)                        |

## Output

The output of [`events_list`](events_list.md#output) with the same `since`, filter, `include`, `max_length`,
`order: oldest` and `limit: count`, and `timed_out`:

```json
{
    "events": [
        {
            "uuid": "7c1d2e3f-...",
            "type": "monolog",
            "project": "default",
            "timestamp": 1765102242.033412,
            "is_pinned": false,
            "summary": "ERROR app: Payment declined",
            "fields": {"level": "ERROR", "channel": "app"}
        }
    ],
    "cursor": "e.5f3a9c1e:14",
    "has_more": false,
    "timed_out": false
}
```

- The call returns once that output holds `count` events, with `timed_out: false`. When the texts of `include: text`
  fill it first, it returns at once with `has_more: true`, as more events would not fit.
- After `timeout` seconds it returns what that output holds then, possibly no events, with `timed_out: true`. That is
  not an error: the client waits again with the returned `cursor`.
- `cursor` and `has_more` are those of `events_list`: passing the returned `cursor` to `events_list` or to the next
  wait misses no event.

## The start

- With `since`, the events changed after that cursor count, the ones that came before the call too: a wait for events
  already there returns at once. A client takes the cursor before it triggers the code, with `events_list` and
  `limit: 0`, so the events the code sends before the wait starts are not missed.
- Without `since`, or with an empty one, only the events changed after the call starts count.
- A cursor of another store, as of an earlier run of Trap, counts all the events, as in `events_list`.
- The durations of `from` and `to`, as `5m`, count back from the start of the wait.

## Changes while waiting

- An event updated in place while the call waits is listed once, at its latest change.
- An event deleted, or updated so that it no longer matches, is not listed and does not count.

## Limits

- `timeout` stays below 60 seconds, where common MCP clients, as the TypeScript SDK and Codex, give up on a call by
  default. To wait longer, a client waits again with the returned cursor.
- A wait in a JSON-RPC batch fails with a result of [kind](../conventions.md#error-kinds) `invalid_argument`: a
  batch is answered once all its calls are done, so the wait would hold up the rest.
- A server checks the events within the [time limit](events_list.md#time-limit) of `events_list` on each change; a
  check that runs out of time goes on at once from where it stopped. With `timeout: 0` the events already there after
  an older `since` still get that time limit.
- The wait stops when the client closes the connection, and returns nothing. A client that cancels with
  `notifications/cancelled` and keeps the connection open MAY get the wait running until it is done: a stateless
  server does not match the notification to the call.

## Errors

As in [`events_list`](events_list.md#errors); `count` and `timeout` out of their ranges are argument errors too.

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.

## The old route

`wait_for_events` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `events_wait`: it takes the same
arguments, and its events have the fields of [the old `list_events`](events_list.md#the-old-route).
