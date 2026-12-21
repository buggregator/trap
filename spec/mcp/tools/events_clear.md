# `events_clear`

Deletes the events that match a [filter](event_filter.md), or all of them, but the pinned ones.

Before the contract: `clear_events` in Trap; none in Server.
Schemas: [input](../schemas/events_clear.input.json), [output](../schemas/events_clear.output.json).

## Arguments

| Argument         | Type    | Default | Meaning                                                        |
| ---------------- | ------- | ------- | -------------------------------------------------------------- |
| `since`          | string  |         | The events changed after it; see [The cursor](#the-cursor)     |
| filter           |         |         | The arguments of [the event filter](event_filter.md)           |
| `include_pinned` | boolean | `false` | Delete the matching pinned events too                          |

## Output

```json
{"removed": 12, "kept_pinned": 1}
```

| Field         | Type    | Present                          | Meaning                                 |
| ------------- | ------- | -------------------------------- | --------------------------------------- |
| `removed`     | integer | always                           | The number of deleted events, 0 or more |
| `kept_pinned` | integer | when matching pinned events stay | Their number                            |
| `incomplete`  | `true`  | when out of time                 | See [Time limit](#time-limit)           |
| `cursor`      | string  | with `incomplete`                | The `since` of the next call            |

- Without arguments the call deletes every event but the pinned ones.
- A pinned event, pinned in the web UI or with [`event_pin`](event_pin.md), stays unless `include_pinned` is
  `true`. An agent passes it only when the user asks to delete the pinned events.
- An event changed while the call runs is left out: it did not match as it is now.
- The web UI drops the deleted events on its next load; a page already open MAY keep showing them.

## The cursor

`since` takes the `cursor` of `events_list`, `events_wait` or an incomplete `events_clear`. A malformed cursor fails
the call, unlike in `events_list`: a typo must not turn "the newer ones" into every event. A cursor `events_clear`
cannot place in its store fails the call too, and deletes nothing: one of [another store](../conventions.md#reading-a-stream), as of an
earlier run of Trap, and one of another stream, as of `logs_list` or `traces_list`. `events_list` reads a cursor of
another store as all
the events, which only lists more; here it would delete them.

Any argument sent as `null`, `since` or a filter argument alike, fails the call too, and deletes nothing; so does
`since` sent as an empty string. Unlike in the other tools, they do not count as left out: a client whose cursor or
filter variable is empty would delete every event otherwise. To clear all the events, leave the arguments out. A server on the MCP Go SDK declares the tool's `inputSchema` from
`events_clear.input.json`, `since` a string of at least one character, rather than inferring it from a Go struct:
an inferred pointer field takes `null`, which decodes as a missing `since` and would clear every event. Its
handler also reads the raw arguments, and fails when `since` is present but null or empty.

## Time limit

A server MAY stop checking events after a time limit, as a `search` over many large events takes long. Then it
deletes the matching events found so far and returns `incomplete: true` with a `cursor`: the client calls again with
the same filter and that cursor as `since` to delete the rest. The limit is at most 10 seconds; Trap stops after 5.

The events are matched in full before the first one is deleted: a filter that fails, as a pattern that hits a PCRE
limit, a result of [kind](../conventions.md#error-kinds) `limit_exceeded`, deletes nothing.

## Errors

A malformed `since`, a malformed argument, an argument the tool doesn't take and a
[condition that takes nothing](event_filter.md#conditions-that-take-nothing) are
[argument errors](../conventions.md#errors), and
nothing is deleted.

## Annotations

`readOnlyHint: false`, `destructiveHint: true`, `idempotentHint: true`, `openWorldHint: false`.

## The old route

`clear_events` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `events_clear`: it takes the same
arguments and returns the same output. The rules that keep a call from deleting every event hold for it too: any
argument sent as `null`, a malformed or empty `since`, and a cursor of another store or stream fail the call.
