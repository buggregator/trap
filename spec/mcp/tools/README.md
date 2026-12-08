# Tools

The tools of the contract, with the names they had before it. A tool marked _planned_ is part of the contract,
but its spec is not written yet: until then, its behaviour is that of Trap's [MCP docs](../../../docs/mcp.md) under
the old name.

| Tool           | Spec                          | Trap before       | Server before        |
| -------------- | ----------------------------- | ----------------- | -------------------- |
| `events_list`  | [events_list](events_list.md) | `list_events`     | `events_list`        |
| `events_wait`  | _planned_                     | `wait_for_events` | —                    |
| `event_get`    | [event_get](event_get.md)     | `get_event`       | `event_get`          |
| `event_delete` | _planned_                     | `delete_event`    | `event_delete`       |
| `events_clear` | _planned_                     | `clear_events`    | —                    |
| `event_pin`    | _planned_                     | `pin_event`       | —                    |
| `traces_list`  | _planned_                     | `list_traces`     | `sentry_traces_list` |
| `trace_get`    | _planned_                     | `get_trace`       | `sentry_trace_get`   |
| `traces_wait`  | _planned_                     | —                 | —                    |

`events_list`, `events_wait` and `events_clear` share [the event filter](event_filter.md).

## Planned changes

What the specs still to write are to settle, as agreed so far:

- `event_delete`: `uuid` or `uuids`, as `id` and `ids` before.
- `trace_get`: the spans as structured output, besides the text; `trace_id` as the argument.
- `traces_wait`: waits until a trace matches, as `events_wait` does for events.
- `traces_list` covers OpenTelemetry traces too, so its name has no `sentry_`.

## Outside the contract

Each server keeps tools of its own outside the contract, renamed by [the naming rule](../conventions.md#names)
all the same: in Trap `profile_*` becomes `profiler_*`, `list_queue_jobs` `queue_jobs`, `list_feedback`
`sentry_feedback`, `list_crons` `crons_list`; the `xdebug_*` tools keep their names.
