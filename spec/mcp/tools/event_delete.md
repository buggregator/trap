# `event_delete`

Deletes events by their UUIDs.

Before the contract: `delete_event` in Trap; `event_delete` with one `uuid` in Server.
Schemas: [input](../schemas/event_delete.input.json), [output](../schemas/event_delete.output.json).

## Arguments

| Argument | Type                     | Meaning                                        |
| -------- | ------------------------ | ---------------------------------------------- |
| `uuid`   | string                   | The UUID of one event                          |
| `uuids`  | list of 1 to 200 strings | The UUIDs of several events, instead of `uuid` |

Exactly one of the two is given.

## Output

```json
{"deleted": 2, "not_found": ["0b9e4a1c-..."]}
```

- `deleted` is the number of events deleted, 1 or more.
- `not_found` lists the given UUIDs of no stored event; it is absent when every UUID was found.
- A server keeps no trace of a deleted event, so a UUID deleted before, pushed out by newer events or mistyped is
  the same: it is in `not_found`.
- A repeated UUID, or two UUIDs of one event, delete it once.
- The web UI drops the deleted events on its next load; a page already open MAY keep showing them.

## Errors

- None of the UUIDs is of a stored event: a result with `isError: true` of [kind](../conventions.md#error-kinds)
  `not_found` that tells to call `events_list` for the current UUIDs. Nothing is deleted.
- Both `uuid` and `uuids`, or neither, an empty string, an empty list or more than 200 UUIDs: an [argument error](../conventions.md#errors).

## Annotations

`readOnlyHint: false`, `destructiveHint: true`, `idempotentHint: true`, `openWorldHint: false`. A repeated call
deletes nothing more: it fails, as its UUIDs are unknown then.

## The old route

`delete_event` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `event_delete`: it takes `id` for
`uuid` and `ids` for `uuids`, and returns the same output.

The Server's `event_delete` has no old route: its name is the new one, and `uuid` stays. Its clients get an object
instead of the text `Event <uuid> deleted`, and a UUID of no stored event now fails the call with a result of
kind `not_found`, where Server 2.21 answered that it was deleted.
