# `logs_list`

Lists the log lines of every source in one stream: the Monolog records, which are events too, and the Sentry and
OpenTelemetry logs, which are not. It is the stream of the Logs page of the web UI 1.48.

Before the contract: `logs_list` in Trap 1.29 and in Server 2.21, without a cursor. The name stays, so it has no
old route: [migration.md](../migration.md#logs_list) lists what changes for the clients of each.
Schemas: [input](../schemas/logs_list.input.json), [output](../schemas/logs_list.output.json).

## Arguments

| Argument     | Type                         | Default | Meaning                                                              |
| ------------ | ---------------------------- | ------- | -------------------------------------------------------------------- |
| `since`      | string                       |         | The `cursor` of a previous call: the lines added or changed after it |
| `source`     | string or list               |         | `monolog`, `sentry`, `otel`                                          |
| `level`      | string or list               |         | Of [the levels](#levels): `trace` to `fatal`                         |
| `channel`    | string                       |         | Only the Monolog records of this channel, as sent                    |
| `service`    | string                       |         | Only the Sentry and OpenTelemetry logs of this service               |
| `trace_id`   | string                       |         | Only the lines of this trace: the logs of one request                |
| `span_id`    | string                       |         | Only the lines of this span; Monolog records have none               |
| `project`    | string or list               |         | Only the lines of these projects                                     |
| `from`, `to` | [time](event_filter.md#time) |         | Only the lines made in this span of time                             |
| `window`     | duration, deprecated         |         | As `from` with a duration: `15m`, `1h`                               |
| `search`     | string                       |         | [Words](event_filter.md#search) of the message or of a value         |
| `regex`      | boolean                      | `false` | `search` is a PCRE pattern                                           |
| `order`      | `newest` or `oldest`         | see     | See [Order](#order)                                                  |
| `limit`      | integer, 0 to 200            | 50      | The most lines; `0`: the cursor of now                               |
| `offset`     | integer                      | 0       | `order: newest` only: how many of the newest lines to skip           |

- `source` and `level` take a list, or a comma list for the clients of Server 2.21, in any case. An unknown value
  fails the call.
- `channel` and `service` match the whole value as sent; the spaces at either end of the argument are dropped, as
  Server 2.21 drops them.
- `search` looks through the message and the string and number values of `attributes`, not the keys; of a Sentry
  attribute, `{"type": ..., "value": ...}`, only the `value`.
- `from` and `to` match the time the line was made; a Monolog record has the time it was caught. A line without a
  `timestamp` is left out by either. `window` is for the clients of Server 2.21; with `from` or `to` it fails the call.
- An empty `since` counts as not sent, for the default `order` and the rule of `offset` too.
- An empty string in `source`, `level`, `channel`, `service`, `trace_id`, `span_id`, `project` or `search` is no
  condition, as in Server 2.21 and, but for `source` and `level`, in Trap 1.29. An empty list fails the call, as in
  [the event filter](event_filter.md#conditions-that-take-nothing), and so does `regex: true` without a `search` or
  with an empty one.
- `window` reads as in [`traces_list`](traces_list.md#arguments): as Server 2.21 read it.
- `trace_id` matches in any case, as every [trace ID](../conventions.md#trace-ids).
- `limit: 0` takes no other argument; `offset` above 0 with `order: oldest` or with `since` fails the call. An
  argument at its default counts as not sent; see [Arguments](../conventions.md#arguments). `order` has no schema
  default, so `limit: 0` takes any `order`, which changes nothing, as `order: oldest` passes with it in every stream.

## Levels

One vocabulary for the three sources: `trace`, `debug`, `info`, `warn`, `error`, `fatal`.

| Monolog                          | Level   |
| -------------------------------- | ------- |
| `DEBUG`                          | `debug` |
| `INFO`, `NOTICE`                 | `info`  |
| `WARNING`                        | `warn`  |
| `ERROR`                          | `error` |
| `CRITICAL`, `ALERT`, `EMERGENCY` | `fatal` |

A Sentry or OpenTelemetry log takes the level its name maps to, as `WARNING` to `warn`. A level name of no match
stays as sent, in lower case: `level` of an output may be another string, as `verbose`. A line sent without a level
is `info`. `level_name` keeps the level as it was sent, empty when none was.

## Output

```json
{
    "logs": [
        {
            "source": "monolog",
            "id": "7c1d2e3f-...",
            "level": "error",
            "level_name": "ERROR",
            "body": "Payment declined",
            "channel": "app",
            "service_name": null,
            "trace_id": "5b8efff798038103d269b633813fc60c",
            "span_id": null,
            "timestamp": 1765102242.033412,
            "project": "default",
            "attributes": {"context": {"order_id": 42}, "extra": null}
        }
    ],
    "total": 1,
    "cursor": "l.5f3a9c1e:132",
    "has_more": false
}
```

| Field          | Type           | Meaning                                                                              |
| -------------- | -------------- | ------------------------------------------------------------------------------------ |
| `source`       | string         | `monolog`, `sentry` or `otel`                                                        |
| `id`           | string         | The ID of the line; of a Monolog record, the `uuid` of its event for `event_get`     |
| `level`        | string         | Of [the levels](#levels), else the level as sent in lower case                       |
| `level_name`   | string         | The level as sent; empty when none was                                               |
| `body`         | string         | The message                                                                          |
| `channel`      | string or null | Of a Monolog record                                                                  |
| `service_name` | string or null | Of a Sentry or OpenTelemetry log                                                     |
| `trace_id`     | string or null | For `trace_get`; of a Monolog record, from `extra.trace_id` or `context.trace_id`    |
| `span_id`      | string or null | Of a Sentry or OpenTelemetry log                                                     |
| `timestamp`    | number or null | When the line was made; null when it was sent without a time, or out of 1970 to 9999 |
| `project`      | string         | `default` for a line sent without one                                                |
| `attributes`   | object or null | `context` and `extra` of a Monolog record; the attributes of a log as sent           |

- `attributes` of a Monolog record is `{"context": ..., "extra": ...}`, each as sent: an object, a list (`[]` for
  an empty one) or null. Of a Sentry or OpenTelemetry log, it is null when the log has none. A Sentry attribute is
  `{"type": ..., "value": ...}`, as sent.
- `total` counts all the lines of the stream that match the filter, whatever `since`, `order`, `limit` and
  `offset`; with `limit: 0`, all the lines of the stream. When the [time limit](#the-cursor) ends the call, it counts
  the matching lines checked so far: a lower bound.

## Order

The default is `newest` without `since`, as before the contract, and `oldest` with it, as for every stream: a
client that reads on with the cursor misses no line.

- `newest`: of the matching lines, added after `since` when it is given, the first `limit` by `timestamp`, newest
  first, the lines without one last. `has_more` tells that matching lines come past `offset` + `limit`, or were left
  unchecked by the time limit; the lines `offset` skipped do not count. `cursor` points at the
  latest line added, whatever was returned: the next call with it as `since` gets only the lines added after this
  call, and a line left out by `limit` never comes with it. `offset` pages further back without `since`, as before
  the contract.
- `oldest`: the lines in the order they were added, the first first. The returned `cursor` goes on from the last
  line listed, so a client pages through all of them, and a line that arrives late with an older `timestamp`, as
  from a batching exporter, still comes.

`since` and the cursor follow the order the lines were added, not their `timestamp`: an OpenTelemetry exporter sends
a batch of lines seconds after they were made.

## The cursor

- The cursor is opaque. A line is listed after it when it was added or changed after it. A Sentry or OpenTelemetry
  log never changes. A Monolog record changes when its event is updated in place by its `replace_key`: it is listed
  again, once, with the same `id`, its latest `body` and `level`. A record deleted as an event is gone from the
  stream.
- A cursor of [another store](../conventions.md#reading-a-stream), as of an earlier run of Trap, lists all the lines, as without `since`; a cursor of another stream, as
  of `events_list`, is an argument error.
- The [time limit](events_list.md#time-limit) of `events_list` holds here too: a long `search` may end the call
  with `has_more: true` and fewer than `limit` lines.

## Errors

As in [`events_list`](events_list.md#errors).

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.
