# `events_list`

Lists the events changed after a cursor that match a [filter](event_filter.md), and returns the cursor to read the
next ones from.

Before the contract: `list_events` in Trap; `events_list` in Server, without a cursor.
Schemas: [input](../schemas/events_list.input.json), [output](../schemas/events_list.output.json).

## Arguments

| Argument     | Type                   | Default   | Meaning                                                          |
| ------------ | ---------------------- | --------- | ---------------------------------------------------------------- |
| `since`      | string                 |           | The `cursor` of a previous call: the events changed after it     |
| filter       |                        |           | The arguments of [the event filter](event_filter.md)             |
| `order`      | `oldest` or `newest`   | `oldest`  | See [Order](#order)                                              |
| `include`    | `summary` or `text`    | `summary` | `text` adds the text of each event                               |
| `max_length` | integer, 100 to 50 000 | 2 000     | `include: text` only: the length to cut each text at             |
| `limit`      | integer, 0 to 200      | 50        | The most events; `0`: [the cursor of now](#the-cursor-of-now)    |

## Output

```json
{
    "events": [
        {
            "uuid": "0b9e4a1c-...",
            "type": "monolog",
            "project": "default",
            "timestamp": 1765102242.033412,
            "is_pinned": false,
            "summary": "ERROR app: Payment declined",
            "fields": {"level": "ERROR", "channel": "app"}
        }
    ],
    "cursor": "e.5f3a9c1e:14",
    "has_more": false
}
```

- Each event has the [event fields](../conventions.md#event-fields), `summary`, and `fields` when it has any.
- `include: text` adds `text`: the text as `event_get` with `format: text` gives it, without the header line, cut to
  `max_length` characters with a notice.
- `has_more: true` means matching events were left out: past `limit`, past the [text budget](#text-budget), or past
  the [time limit](#time-limit).

## The cursor

- `cursor` is opaque: a client passes it back as `since` and reads nothing out of it.
- An event is listed after the cursor when it was added or updated after it. An event updated in place, as by its
  `replace_key`, is listed again, once, at its latest change. A pin or an unpin is no change.
- A cursor of [another store](../conventions.md#reading-a-stream), as of an earlier run of Trap, or of another
  server, lists all the events, as without `since`; a malformed
  one too. (`events_clear` fails on a malformed one instead.) A cursor of another stream, of this server or another, as
  of `logs_list`, is an argument error; see [Reading a stream](../conventions.md#reading-a-stream).
- No event is missed between calls: an event added while a call runs comes with the next call that passes the
  returned cursor.

## The cursor of now

`limit: 0` returns `{"events": [], "cursor": "...", "has_more": false}` with the cursor of the latest change, and
checks no events. A client takes it before it runs the code it watches, then reads or waits for what the code sends:

1. `events_list` with `{"limit": 0}` → `{"cursor": "e.5f3a9c1e:12", ...}`.
2. The client runs the code.
3. `events_wait` with `{"since": "e.5f3a9c1e:12", "type": "smtp"}`, or `events_list` with the same `since`.

`limit: 0` takes no other argument: a filter, `since` or `include` with it is an argument error, as it would
change nothing. An argument sent as `null`, or as its default, counts as not sent; see
[Arguments](../conventions.md#arguments).

## Order

- `oldest`, the default: the events in the order of their latest change, oldest first. The returned `cursor` goes on
  from the last event listed, so a client pages through all of them.
- `newest`: the latest `limit` matching events, newest first. `has_more` tells that older ones were left out, and
  `cursor` still points at the latest change: the next call with it gets only the events changed after this one.
  The events left out are never listed with that cursor.

## Text budget

The texts of one response take 500 000 characters at most. The call stops before the event whose text would pass
that, with `has_more: true`, even when fewer than `limit` events are listed: with `order: oldest` the `cursor` goes
on from that event.

## Time limit

A server MAY stop checking events after a time limit, as a `search` over many large events takes long. Then it
returns the matching events found so far with `has_more: true`:

- with `order: oldest`, the `cursor` goes on from the first event left unchecked: call again with it;
- with `order: newest`, the `cursor` still points at the latest change: call again without it.

The limit is at most 10 seconds; Trap stops after 5.

## Errors

A malformed argument, an argument the tool doesn't take, a [condition that takes nothing](event_filter.md#conditions-that-take-nothing)
and `limit: 0` with another argument are [argument errors](../conventions.md#errors). A filter that fails while it
runs, as a pattern that hits a PCRE limit, is a result with `isError: true` too, of
[kind](../conventions.md#error-kinds) `limit_exceeded`.

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.

## The old route

`list_events` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `events_list`:

- It takes the same arguments; their values take the new forms too, as a number for `from` and `to` and `limit: 0`.
- Its events have `id` for `uuid` and `time` for `timestamp`: ISO 8601 with milliseconds and the offset, as
  `2026-12-07T10:10:42.033+00:00`; `pinned: true` and `sticky: true` only when they hold, without `is_pinned` and
  `is_sticky`.
- The Server's `events_list` has no old route: its name is the new one. [migration.md](../migration.md#events_list)
  lists what changes for its clients.
