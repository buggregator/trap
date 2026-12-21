# `event_pin`

Pins an event, or unpins it: the pin of the web UI. A clear keeps a pinned event, and newer events push it out last.

Before the contract: `pin_event` in Trap; none in Server, whose web UI pins events.
Schemas: [input](../schemas/event_pin.input.json), [output](../schemas/event_pin.output.json).

## Arguments

| Argument | Type             | Default | Meaning                    |
| -------- | ---------------- | ------- | -------------------------- |
| `uuid`   | string, required |         | The UUID of the event      |
| `pinned` | boolean          | `true`  | `false` unpins the event   |

## Output

```json
{"uuid": "0b9e4a1c-...", "is_pinned": true}
```

- `uuid` is the UUID the event is stored under: an event updated in place may be found by the UUID it came with too.
- `is_pinned` is whether the event is pinned now.
- A pin or an unpin does not list the event again after a cursor of `events_list`.
- The web UI shows the change when it loads the event list again, as a pin made in another tab.

## Errors

- No event of the `uuid`: a result with `isError: true` of [kind](../conventions.md#error-kinds) `not_found` that
  tells to call `events_list` for the current UUIDs.
- No `uuid`, an empty one, a `pinned` that is no boolean: an [argument error](../conventions.md#errors).

## Annotations

`readOnlyHint: false`, `destructiveHint: false`, `idempotentHint: true`, `openWorldHint: false`.

## The old route

`pin_event` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `event_pin`: it takes `id` for `uuid`,
and returns `id` for `uuid` and `pinned` for `is_pinned`.
