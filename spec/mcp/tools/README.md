# Tools

The tools of the contract, with the names they had before it. A tool marked _planned_ is part of the contract,
but its spec is not written yet: until then, its behaviour is that of Trap's [MCP docs](../../../docs/mcp.md) under
the old name.

| Tool              | Spec                                  | Trap before       | Server before            |
| ----------------- | ------------------------------------- | ----------------- | ------------------------ |
| `events_list`     | [events_list](events_list.md)         | `list_events`     | `events_list`            |
| `events_wait`     | [events_wait](events_wait.md)         | `wait_for_events` | —                        |
| `events_facets`   | [events_facets](events_facets.md)     | —                 | `events_facets`          |
| `event_get`       | [event_get](event_get.md)             | `get_event`       | `event_get`              |
| `event_delete`    | [event_delete](event_delete.md)       | `delete_event`    | `event_delete`           |
| `events_clear`    | [events_clear](events_clear.md)       | `clear_events`    | —                        |
| `event_pin`       | [event_pin](event_pin.md)             | `pin_event`       | —                        |
| `traces_list`     | [traces_list](traces_list.md)         | `list_traces`     | `sentry_traces_list`     |
| `traces_wait`     | [traces_wait](traces_wait.md)         | —                 | —                        |
| `trace_get`       | [trace_get](trace_get.md)             | `get_trace`       | `sentry_trace_get`       |
| `logs_list`       | [logs_list](logs_list.md)             | `logs_list`       | `logs_list`              |
| `logs_wait`       | [logs_wait](logs_wait.md)             | —                 | —                        |
| `service_map_get` | [service_map_get](service_map_get.md) | —                 | `service_map_get` (2.23) |

- `events_list`, `events_wait`, `events_clear` and `events_facets` share [the event filter](event_filter.md); `traces_list` and
  `traces_wait` the filter of `traces_list`; `logs_list` and `logs_wait` the filter of `logs_list`.
- Server 2.21 lists `traces_list` and `trace_get` beside `sentry_traces_list` and `sentry_trace_get`, each pair one
  handler under two names, and has `logs_list`: the names of the contract, with arguments and outputs of their own.
  Following the contract changes them in place; [migration.md](../migration.md) lists every change, for the
  `logs_list` of Trap 1.29 too. `sentry_traces_list` and `sentry_trace_get` become old routes, unlisted.

## What Trap does not do yet

The specs are ahead of Trap's code in these:

- `trace_get` lists the spans of an unknown start last, but not in the order they arrived across spans and
  transactions: the store keeps no such order.

## Old routes

The section "The old route" of a tool page says what Trap's old name of the tool takes and returns today. That
output is no part of the contract and may change with any release; see
[Renamed tools](../conventions.md#renamed-tools).

## Outside the contract

Each server keeps tools of its own outside the contract, to be renamed by [the naming rule](../conventions.md#names)
all the same: in Trap `profile_*` is to become `profiler_*`, `list_queue_jobs` `queue_jobs`, `list_feedback`
`sentry_feedback`, `list_crons` `crons_list`, and the `profile_*` tools are to take `uuid` for `id`; the `xdebug_*`
tools keep their names. Trap has not renamed them yet. `smtp_extract` has Server's name, arguments and result,
except that `code_pattern` is PCRE in Trap and RE2 in Server.
