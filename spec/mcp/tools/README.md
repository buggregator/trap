# Tools

The tools of the contract, with the names they had before it. A tool marked _planned_ is part of the contract,
but its spec is not written yet: until then, its behaviour is that of Trap's [MCP docs](../../../docs/mcp.md) under
the old name.

| Tool           | Spec                            | Trap before       | Server before        |
| -------------- | ------------------------------- | ----------------- | -------------------- |
| `events_list`  | [events_list](events_list.md)   | `list_events`     | `events_list`        |
| `events_wait`  | [events_wait](events_wait.md)   | `wait_for_events` | —                    |
| `event_get`    | [event_get](event_get.md)       | `get_event`       | `event_get`          |
| `event_delete` | [event_delete](event_delete.md) | `delete_event`    | `event_delete`       |
| `events_clear` | [events_clear](events_clear.md) | `clear_events`    | —                    |
| `event_pin`    | [event_pin](event_pin.md)       | `pin_event`       | —                    |
| `traces_list`  | [traces_list](traces_list.md)   | `list_traces`     | `sentry_traces_list` |
| `traces_wait`  | [traces_wait](traces_wait.md)   | —                 | —                    |
| `trace_get`    | [trace_get](trace_get.md)       | `get_trace`       | `sentry_trace_get`   |
| `logs_list`    | [logs_list](logs_list.md)       | `logs_list`       | `logs_list`          |
| `logs_wait`    | [logs_wait](logs_wait.md)       | —                 | —                    |

- `events_list`, `events_wait` and `events_clear` share [the event filter](event_filter.md); `traces_list` and
  `traces_wait` the filter of `traces_list`; `logs_list` and `logs_wait` the filter of `logs_list`.
- Server 2.21 lists `traces_list` and `trace_get` beside `sentry_traces_list` and `sentry_trace_get`, each pair one
  handler under two names, and has `logs_list`: the names of the contract, with arguments and outputs of their own.
  Following the contract changes them in place; [migration.md](../migration.md) lists every change, for the
  `logs_list` of Trap 1.29 too. `sentry_traces_list` and `sentry_trace_get` become old routes, unlisted.

## What Trap does not do yet

The specs are ahead of Trap's code in these:

- An empty string in a filter argument of `logs_list` but `source` and `level` is no condition rather than failing.
- `clear_events` takes a cursor of another run, an empty `since` and a filter argument sent as `null` as no
  condition, rather than failing, and so may delete every unpinned event.
- Cursors carry no mark of their stream, so a cursor of another stream reads as one of another run, not as an
  argument error: `events_clear` with a cursor of `list_traces` deletes every unpinned event.
- The JSON copy in `content` does not follow `MCP-Protocol-Version`: Trap sends it always.
- `events_list` with `limit: 0` refuses any other argument, also one sent at its default, as `order: "oldest"`.

- `search` of the event tools matches one substring, not [words](event_filter.md#search).
- The events have no `trace_id` field for `where`.
- `traces_list`, `traces_wait` and `trace_get` are still `list_traces` and `get_trace`, with the fields of before.
- `logs_list` lacks what [migration.md](../migration.md#trap-129) lists as added, and still takes `offset`;
  `logs_wait` is missing.
- The results of the tools carry the JSON copy in `content` always: `TRAP_MCP_CONTENT_JSON` does not exist yet.
- The `trace_id` filter of `logs_list` matches the case as sent, not [any case](../conventions.md#trace-ids); only
  `get_trace` tries the lower case.
- A trace changes with its spans and transactions only, not with its counts.
- `event_get` has no `format: payload` and no assets.

## Old routes

The section "The old route" of a tool page says what Trap's old name of the tool takes and returns today. That
output is no part of the contract and may change with any release; see
[Renamed tools](../conventions.md#renamed-tools).

## Outside the contract

Each server keeps tools of its own outside the contract, renamed by [the naming rule](../conventions.md#names)
all the same: in Trap `profile_*` becomes `profiler_*`, `list_queue_jobs` `queue_jobs`, `list_feedback`
`sentry_feedback`, `list_crons` `crons_list`; the `xdebug_*` tools keep their names.
