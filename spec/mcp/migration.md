# What the contract changes for clients

The tools of the contract that a server already had under the same name have no old route: following the contract
changes them in place. This page lists every such change, for the clients of the last release of each server. A
tool the contract renames still answers to its old name for a while, with its old argument names; its output there
is no part of the contract. See [Renamed tools](conventions.md#renamed-tools).

`event_get` and `event_delete` of Server 2.21 list their changes on their own pages:
[`event_get`](tools/event_get.md#the-old-route), [`event_delete`](tools/event_delete.md#the-old-route).
`events_list` has its section [below](#events_list).

## Every tool

| Before                                                                    | Under the contract                                                                                                                   |
| ------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| The JSON of a result in a text item of `content` (Trap 1.29, Server 2.21) | In `structuredContent`; the text copy only on a switch of the server, Trap's `TRAP_MCP_CONTENT_JSON=1`, or for protocol `2025-03-26` |
| Times as ISO 8601 strings                                                 | Numbers of Unix seconds; see [Time](conventions.md#time)                                                                             |
| Durations and offsets in whole milliseconds (Server 2.21)                 | Numbers with a fraction, as `412.5`: `duration_ms`, `start_offset_ms`                                                                |
| A trace ID matched as sent                                                | In any case; see [Trace IDs](conventions.md#trace-ids)                                                                               |
| A failed call tells its reason only                                       | Its kind too, in `_meta` `buggregator.dev/error`; see [Error kinds](conventions.md#error-kinds)                                      |

## Trap 1.29

`logs_list` is the only tool of Trap 1.29 under a name of the contract.

- `timestamp` of a line is a number of Unix seconds, not an ISO 8601 string.
- `content` no longer carries the JSON copy of the result, unless `TRAP_MCP_CONTENT_JSON=1`; `structuredContent`
  holds it, as in Trap 1.29.
- Added: `since`, `cursor`, `has_more`, `order`, `limit: 0`, `regex`, a list in `project`.
- `offset` is gone: page with the cursor and `order: oldest`, or narrow with `to`.
- An empty string in a filter argument fails the call, as an empty list does; Trap 1.29 took it as no condition,
  but in `source`, `level`, `from` and `to`, where it already failed.
- The lines come in the order they were added, the oldest first, by default; Trap 1.29 gave the newest first. Pass
  `order: newest` for the order of before.

The renamed tools of Trap 1.29, as `list_events` and `list_traces`, become old routes: they take their old
arguments, and their output follows [Renamed tools](conventions.md#renamed-tools), no part of the contract. Trap
returns the old output for now, as the tool pages say. `clear_events` changes: a cursor of an earlier run, a cursor of another stream, any argument sent as null, and `since` sent as null
or empty fail the call and delete nothing, where Trap 1.29 deleted every unpinned event matching the rest of the
filter. These guard against losing data, so they hold for the old route as for the new tool.

## Server 2.21

### Transport

- A request with an `Origin` header of a host other than a loopback one gets `403`, unless the server is set up to
  allow that origin; Server 2.21 served it. A browser-based MCP client on another host needs its origin allowed.
  Agents and code send no `Origin` and are served as before.
- Server 2.21 runs the Streamable HTTP handler of the Go SDK with its defaults; [transport.md](transport.md)
  changes it:
  - it answered a `POST` with `text/event-stream`, and answers with `application/json` now;
  - it issued `Mcp-Session-Id`, answered `404` for an unknown session and served `GET` and `DELETE`; it keeps no
    session now, and a client that sends no session ID is served;
  - it served every path; the endpoint is `/mcp` now, unless set up otherwise;
  - it took only `Bearer <token>` as written and answered a bare `401`; it takes the scheme in any case now, and
    its `401` carries `WWW-Authenticate`.

  A client that follows [transport.md](transport.md#client) works with both the old and the new behaviour.

### `events_list`

| Server 2.21                                                                                           | Under the contract                                                                                                                                                                         |
| ----------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| A bare list of events                                                                                 | `{"events": [...], "cursor", "has_more"}`                                                                                                                                                  |
| Each event: `uuid`, `type`, `timestamp`, `project`, `is_pinned`                                       | The [event fields](conventions.md#event-fields) and `summary`, `fields`                                                                                                                    |
| `project` and `is_pinned` left out when empty or false                                                | Always present                                                                                                                                                                             |
| The newest first                                                                                      | The oldest change first; `order: newest` for the newest                                                                                                                                    |
| `limit` 20 by default; 0 or below: 20; above 100: 100                                                 | 50 by default; `0`: only the cursor; below 0 or above 200: the call fails                                                                                                                  |
| Filters `host`, `env`, `user`, `channel`, `level`, `release`, `tag`, `trace`, `exclude_host`, `query` | Kept as arguments of its own, beside [the event filter](tools/event_filter.md): `where` covers `level`, `channel`, `environment`, `release`, `trace_id`, and `search` the words of `query` |
| `type` and `project`, one each                                                                        | One or a list                                                                                                                                                                              |
| An empty `type` or `project`: no condition                                                            | The call fails, as a [condition that takes nothing](tools/event_filter.md#conditions-that-take-nothing): leave the argument out                                                            |
| Added                                                                                                 | `since`, `order`, `include`, `max_length`, `from`, `to`, `where`, `search`, `regex`                                                                                                        |

### `traces_list`

Server 2.21 lists both `sentry_traces_list` and `traces_list`, one handler under two names. Under the contract
`traces_list` changes as follows, and `sentry_traces_list` becomes its [old route](conventions.md#renamed-tools), unlisted.

| Server 2.21                                                 | Under the contract                                                                                                                                     |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `{"data": [...], "meta": {"returned", "total", "scanned"}}` | `{"traces": [...], "cursor", "has_more"}`; no total                                                                                                    |
| The newest root start first                                 | The oldest change first; `order: newest` for the latest change first                                                                                   |
| `received_at`, ISO 8601                                     | `timestamp`, a number                                                                                                                                  |
| `n_plus_one_groups`                                         | `n_plus_one_count`                                                                                                                                     |
| `error_logs` of the Sentry and OpenTelemetry logs           | Of every source, Monolog records too: `error_count`, `status`, `has_errors` follow                                                                     |
| `name` contains the text                                    | `name` matches the whole value, `*` for any characters: `*orders*`                                                                                     |
| `min_duration_ms` of the root transaction                   | Of the whole trace, `duration_ms` of the row                                                                                                           |
| `window`: traces that started within it                     | Gone: `from` with a duration, as `{"from": "15m"}`, takes the traces last changed within it                                                            |
| An empty `project` or `name`: no condition                  | The call fails; leave the argument out                                                                                                                 |
| `limit` 0 or below: the default; above 100: 100             | `0`: only the cursor; below 0 or above 100: the call fails                                                                                             |
| Only the traces with a transaction                          | Traces of spans alone too, with `transaction_id` null                                                                                                  |
| `op` an empty string when none                              | Null                                                                                                                                                   |
| `n_plus_one: true` looks through the newest 1 000 traces    | Through all of them                                                                                                                                    |
| Row fields                                                  | Added: `projects`, `updated_timestamp`                                                                                                                 |
| Added                                                       | `since`, `order`, `trace_id`, `source`, `has_errors`, `service`, `from`, `to`, `search`, `regex`, `spans`, `min_spans`, `has_root`, lists in `project` |

### `trace_get`

Server 2.21 lists both `sentry_trace_get` and `trace_get`. Under the contract `trace_get` changes as follows, and
`sentry_trace_get` becomes its [old route](conventions.md#renamed-tools), unlisted.

| Server 2.21                                                                          | Under the contract                                                                                                                                    |
| ------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| JSON by default                                                                      | Text by default; `format: spans` for the object                                                                                                       |
| A tree of spans in `children`                                                        | A flat list of `spans` with `parent_span_id`                                                                                                          |
| Empty span fields left out                                                           | Every field present, null when empty; `is_transaction` and `transaction_id` only on a transaction                                                     |
| `description` cut at 500 characters                                                  | Not cut                                                                                                                                               |
| Per span `origin`                                                                    | Left out; the place of a repeated query is in `n_plus_one`                                                                                            |
| `errors`                                                                             | `related_errors`, with `uuid`                                                                                                                         |
| `n_plus_one[].example_span_ids`, at most 3                                           | `span_ids`, all of them                                                                                                                               |
| `spans_truncated: {"shown", "total"}`                                                | `spans_omitted: {"reason": "too_many", "count", "limit"}`                                                                                             |
| Top-level `span_count`                                                               | `summary.span_count`                                                                                                                                  |
| `summary.error_logs` of the Sentry and OpenTelemetry logs                            | Of every source; `error_count` and `status` follow                                                                                                    |
| Top-level `queue_jobs`                                                               | Left out: the queue jobs of a trace have no tool of the contract                                                                                      |
| `transaction.start_ts`, `end_ts`, ISO 8601                                           | `transaction.timestamp`, `end_timestamp`, numbers                                                                                                     |
| `transaction.op`, `transaction.service_name` an empty string when none               | Null                                                                                                                                                  |
| `errors[].span_id`, `exception_type`, `exception_value` an empty string when none    | `related_errors[]` ones null                                                                                                                          |
| `errors[].received_at`, ISO 8601                                                     | `related_errors[].timestamp`, a number                                                                                                                |
| A trace without a transaction: not found                                             | Found, with `transaction` null                                                                                                                        |
| `max_spans` 0 or below: the default; above 2 000: 2 000                              | The call fails                                                                                                                                        |
| `max_spans` without a format                                                         | Fails, as text is the default: pass `format: spans` with it                                                                                           |
| An empty `project`: the whole trace                                                  | The call fails; leave it out for the whole trace                                                                                                      |
| `start_offset_ms` 0 for a span of unknown start, or when the root's start is unknown | Null for a span of unknown start; from the earliest known start when the root's is unknown                                                            |
| `peer_type` left out when `unknown`                                                  | `unknown`                                                                                                                                             |
| Added                                                                                | Arguments `format`, `max_length`; span fields `source`, `peer_address`, `attributes`; `transaction` fields `parent_span_id`, `is_error`, `attributes` |

`duration_ms` of the whole trace and `related_log_count` of every source keep their names and meanings; the
durations may have a fraction now, as in [Every tool](#every-tool).

### `logs_list`

| Server 2.21                                                                              | Under the contract                                               |
| ---------------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| `{"total", "data": [...]}`                                                               | `{"logs": [...], "total", "cursor", "has_more"}`                 |
| The newest first                                                                         | The oldest added first; `order: newest` for the newest           |
| `timestamp`, ISO 8601 with milliseconds, as `"2025-12-07T10:10:42.033Z"`; `""` when none | A number; null when none                                         |
| `channel`, `service_name`, `trace_id`, `span_id` an empty string when none               | Null                                                             |
| `level_name` of a Sentry log: the normalised level                                       | The level as sent                                                |
| `window`                                                                                 | Gone: `from` with a duration, as `{"from": "15m"}`, and `to`     |
| An empty string in a filter argument: no condition                                       | The call fails; leave the argument out                           |
| `limit` 0 or below: the default; above 200: 200                                          | `0`: only the cursor; below 0 or above 200: the call fails       |
| Added                                                                                    | `since`, `order`, `regex`, lists in `source`, `level`, `project` |

## Server 2.23

`service_map_get` lists its changes on its own page:
[`service_map_get`](tools/service_map_get.md#for-the-clients-of-server-223).

### `events_facets`

| Server 2.23                                                                                                              | Under the contract                                                                                                            |
| ------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------- |
| A bare object: facet key → list of `{value, count}`, 20 at most                                                          | `{"total", "facets": {name: {"values", "distinct"}}, "complete"}`; `limit` sets the values of each facet, 20 by default       |
| Facets `host`, `env`, `user`, `channel`, `level`, `release`, `tag:<name>`                                                | `type`, `project` and the [event fields](tools/event_filter.md#fields); a server MAY count more fields                        |
| Values as strings                                                                                                        | As the field holds them: a string, a number                                                                                   |
| Filters `type`, `project`, `host`, `env`, `user`, `channel`, `level`, `release`, `tag`, `trace`, `exclude_host`, `query` | [The event filter](tools/event_filter.md), as of `events_list`; the others kept as arguments of its own, as for `events_list` |
| Added                                                                                                                    | `fields`, `limit`, `from`, `to`, `where`, `search`, `regex`                                                                   |
