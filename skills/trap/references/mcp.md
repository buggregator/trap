# Reading events

Trap's MCP server answers at `http://127.0.0.1:8000/mcp` while Trap runs with `--mcp`. Its tools read the events
Trap has caught, the Sentry and OpenTelemetry traces and logs it has received and the Xdebug sessions of `--xdebug`. The full
reference: <https://github.com/buggregator/trap/blob/master/docs/mcp.md>.

## Two clients

With Trap's tools in your tool list, call them directly. Otherwise `scripts/mcp.php` of this skill calls the same
tools over plain HTTP and prints the result: the JSON of a tool that returns an object, else its text. It exits
with `1` and the message when the call fails.

```bash
php <skill-dir>/scripts/mcp.php tools                  # the tool names
php <skill-dir>/scripts/mcp.php tools events_list      # the description and argument schema of one
php <skill-dir>/scripts/mcp.php events_list limit=0    # the cursor of now
php <skill-dir>/scripts/mcp.php events_wait since=e.5f3a9c1e:12 type=monolog where.level=error
php <skill-dir>/scripts/mcp.php event_get uuid=0b9e4a1c-...
echo '{"type": ["sentry", "monolog"], "from": "5m"}' | php <skill-dir>/scripts/mcp.php events_list -
```

- `key=value` takes numbers, `true`, `false` and `null` as such and anything else as a string; dots nest:
  `where.level=error`.
- `key:=<json>` takes raw JSON: a list, or a string of digits as `search:='"42"'` in bash, `'search:="42"'` in
  PowerShell.
- One JSON object as the only argument, or `-` to read it from stdin; pipe it from stdin in Windows PowerShell 5.1,
  which mangles quotes in arguments.
- An argument the tool doesn't take fails the call before it is sent, so a typo can't widen an `events_clear`.
- `TRAP_MCP_URL` (default `http://127.0.0.1:8000/mcp`), or `TRAP_MCP_PORT` alone, and `TRAP_MCP_TOKEN` select
  the server, as for Trap itself.

Any other HTTP client works too: the server is stateless and needs no `initialize` or session. POST a JSON-RPC
`tools/call` to `/mcp` with `Content-Type: application/json` (any other type gets `415`) and read
`result.structuredContent`, or `result.content[0].text` of a tool that returns text. `content` repeats the object as
JSON only for a request without `MCP-Protocol-Version` (read as `2025-03-26`) or of `2025-03-26`, or with Trap
run under `TRAP_MCP_CONTENT_JSON=1`. `initialize` tells the contract version in
`_meta: {"buggregator.dev/contract": "1"}`. A failed call is a result with `isError: true` whose text says what to do
next; its `_meta` `buggregator.dev/error` holds the kind for code (`invalid_argument`, `not_found`,
`limit_exceeded`, `unavailable`, `internal`).

## Tools

The argument schema of each tool is in its `inputSchema` (`mcp.php tools <name>`).

| Tool              | Does                                                                                                  |
| ----------------- | ----------------------------------------------------------------------------------------------------- |
| `events_list`     | The events changed after `since`, oldest first; with `order: newest` the latest ones                  |
| `events_wait`     | Waits until `count` events (1 by default) match, up to `timeout` seconds (30, at most 50)             |
| `events_facets`   | Counts the values of `type`, `project` and each field over the events matching a filter, most first   |
| `event_get`       | One event as plain text; `format: payload` the web UI payload and [assets](#assets) as an object      |
| `event_delete`    | Deletes events by `uuid` or `uuids`                                                                   |
| `events_clear`    | Deletes the events matching a filter, or all; pinned ones stay unless `include_pinned: true`          |
| `event_pin`       | Pins an event the user is to keep, or unpins it; the UI shows it on its next list load                |
| `traces_list`     | Sentry and OpenTelemetry traces changed after `since`, a row each, see [Traces](#traces)              |
| `traces_wait`     | Waits until `count` traces (1) match the `traces_list` filter, up to `timeout` seconds (30, max 50)   |
| `trace_get`       | One trace: text with its span tree under its findings, or `format: spans` as an object                |
| `logs_list`       | Monolog records, Sentry logs and OTel logs added after `since`, one stream, see [Logs](#logs)         |
| `logs_wait`       | Waits until `count` lines (1, at most 200) match the `logs_list` filter, up to `timeout` seconds      |
| `service_map_get` | Which services call which, with request and error counts, durations and example traces                |
| `smtp_extract`    | The links and the one-time codes of one mail by `uuid`; `code_pattern` (PCRE) for other codes         |
| `list_queue_jobs` | Queue jobs from `queue.process` attempts: retries, failures, errors, time in the queue                |
| `list_feedback`   | Sentry user feedback, newest first; by `project` or `event_id` of the error it is about               |
| `list_crons`      | Cron jobs of Sentry Crons check-ins and ping URLs with their newest runs, see [Cron jobs](#cron-jobs) |
| `profile_*`       | Analyze a `profiler` event, see [profiling.md](profiling.md#read-the-profile)                         |
| `xdebug_*`        | Step debugging with Xdebug, see [xdebug.md](xdebug.md)                                                |
| `xdebug_trace_*`  | Walk the call tree of an `xdebug-trace` event, see [profiling.md](profiling.md#trace-the-calls)       |

The old names `list_events`, `wait_for_events`, `get_event`, `delete_event`, `clear_events`, `pin_event`,
`list_traces` and `get_trace` still answer with their old arguments and output (`id` for the UUID or trace ID, ISO
8601 times as `time` or `updated`) and a `_meta` that names the new tool, for a while; a release may change or
remove them. Write the new names and fields.

## Reading

- Take the cursor of now with `events_list` and `{"limit": 0}`: no events, only `cursor`. `limit: 0` takes no
  other argument; one sent as `null` or at its schema default counts as not sent.
- Read after the trigger with `events_wait` rather than `events_list`: an event reaches the buffer a moment
  after the code that sent it has finished. The wait returns at once when the events are already there. A wait
  for `count: 1` returns with the first event; once the code has finished, `events_list` with the same `since`
  gives all of them.
- A listed event has `uuid` (for `event_get` and the other tools that take an event), `type`, `project`, `timestamp` (Unix seconds, the microseconds as the fraction), `is_pinned`, `summary`,
  and `fields`, `replace_key` and `is_sticky: true` when it has them.
- A summary is one line, cut at about 160 characters, with the `{placeholders}` of a log message filled in; the
  full text is in `event_get` or `include: "text"`.
- `timed_out: true`: nothing matching arrived within `timeout`; trigger again or widen the filter. To wait past 50
  seconds, wait again with the returned cursor.
- `include: "text"` adds the texts to a list, cut to `max_length` characters (2 000 by default).
- Pass the returned `cursor` as `since` for the next run. A cursor of an earlier Trap process lists all the events;
  one of another stream fails the call: an events cursor starts with `e.`, a traces one with `t.`, a logs one with
  `l.`.
- `events_clear` takes as `since` only an events cursor of this Trap process, not ahead of it; any other `since`,
  empty or of `traces_list` too, and any argument sent as `null`, fails the call and deletes nothing. Take a fresh
  cursor from `events_list` or `events_wait`, or leave `since` out to clear all the events.
- A Sentry event comes from `event_get` as a compact text: the exception chain with code around the innermost and the
  application frames, vendor frames collapsed, then the request, contexts and breadcrumbs.
- `event_get` with `format: payload` is for code reading the fields: the listed event fields, `payload` (the whole
  payload the web UI gets) and `assets`. A payload past 1 MiB of JSON comes as
  `payload_omitted: {"reason": "too_large", "size", "limit"}`; read that event as text. `max_length` is of
  `format: text` only, and fails the call with `format: payload`.

## Assets

Bytes never come in a result: a mail attachment, a file uploaded with a request, raw binary data are assets.
`event_get` with `format: payload` lists each in `assets` as `uri` (`buggregator://events/{uuid}/assets/{asset}`),
`name`, `mime_type` (null when none was sent) and `size`, with a `resource_link` in `content`. Links of the web UI
to them in `payload`, as an image in the HTML of a mail, are these URIs. Read the bytes with the JSON-RPC
`resources/read` and `{"uri": "<uri>"}`: one base64 `blob` with its `mimeType`. A URI of no asset, or of an event
deleted since, gets the JSON-RPC error `-32002`; one past 32 MiB gets `-32603` with `data: {"size", "limit"}`, and
the web UI at `http://127.0.0.1:8000` downloads it instead. `scripts/mcp.php read <uri> <file>` writes the bytes to a
file. A client of protocol `2025-03-26` gets no `resource_link`: the URIs are in the JSON copy.

## Filters

`events_list`, `events_wait`, `events_clear` and `events_facets` take the same filter; an event matches all the
arguments given.

| Argument  | Matches                                                                                                                 |
| --------- | ----------------------------------------------------------------------------------------------------------------------- |
| `type`    | One or a list of `var-dump`, `monolog`, `sentry`, `smtp`, `http-dump`, `ray`, `profiler`, `xdebug-trace`, `csp`, `html` |
| `project` | One or a list; events sent without a project belong to `default`                                                        |
| `from`    | Caught at this time or later: ISO 8601 in UTC, or back from now in lower case: `30s`, `5m`, `2h`, `1d`, `1w`            |
| `to`      | Caught at this time or earlier, in the same forms                                                                       |
| `search`  | Words that must all occur in the summary or text, in any order, as parts of words too; `"quoted text"` is one phrase    |
| `where`   | Fields of the event, below                                                                                              |

`from` and `to` of every tool also take a `timestamp`, Unix seconds as a JSON number, an exact moment: an event's
own `timestamp` passed back takes that event in. A string of digits is no timestamp.

`search` ignores the case of Latin letters only, and `pay decl` finds `Payment declined`; `regex: true` makes the
whole `search` one PCRE pattern instead. An empty string in `type`, `project`, `search` or a `where` value fails the
call: leave the argument out to take any.

| Type        | Fields                                                                                                                      |
| ----------- | --------------------------------------------------------------------------------------------------------------------------- |
| `var-dump`  | `label` (the name of a named argument), `value_type`, `language`, `file`                                                    |
| `monolog`   | `level`, `channel`, `trace_id`                                                                                              |
| `sentry`    | `level`, `exception` (the types of the chain), `environment`, `release`, `transaction`, `server_name`, `status`, `trace_id` |
| `smtp`      | `subject`, `from`, `to`, `cc`, `bcc`, `trace_id`                                                                            |
| `http-dump` | `method`, `path` (decoded: `a b`, not `a%20b`), `host`, `trace_id`                                                          |
| `ray`       | `payload_type`, `exception`, `label`, `color`                                                                               |
| `profiler`  | `name`, `format`, `trace_id`                                                                                                |
| `csp`       | `report_type`, `directive`, `blocked`, `disposition`, `page`, `source_file`, see [csp.md](csp.md)                           |
| `html`      | `title`, `kind` (`page` or `binary`), `format` (of binary data), see [html.md](html.md)                                     |

A `where` string matches the whole value in any case, with `*` for any characters; a list matches any of its
values. A field no type has fails the call. `trace_id` ties an event to a trace for `trace_get` and `logs_list`.
An `xdebug-trace` has no fields: `search` finds it by its URL or name.
A mail with an invite or another version of its body has no field for it: `{"type": "smtp", "search": "invite"}`
finds it by its summary, see [integrations.md](integrations.md#mail).

- Errors of the last 5 minutes, logs and Sentry: `{"from": "5m", "where": {"level": "error"}}`
- POST requests to the orders API: `{"type": "http-dump", "where": {"method": "POST", "path": "/api/orders*"}}`
- The latest mail to a customer: `{"type": "smtp", "where": {"to": "*@example.com"}, "order": "newest", "limit": 1}`;
  its confirmation link or code: `smtp_extract` with its `uuid`

## Traces

Traces are not events: a Sentry transaction and OpenTelemetry spans are both traces, and `traces_list` lists them
together, one row per trace, a stream read as `events_list` reads events: its cursor starts with `t.`, `limit: 0`
gives the cursor of now (20 traces by default, 100 at most), `order: newest` the latest first. A trace changes, and is
listed again, when a span of it arrives and when its counts change: a Sentry error or an `error`/`fatal` log line of
it arriving (any source), a Monolog record of it replaced into or out of those levels, an error event of it deleted
on its own (`event_delete` or the web UI). A log line or error pushed out by a limit or removed by a clear (`events_clear`, the log limit)
changes the counts, not the trace.

A row: `trace_id`, in lower case; the root (`transaction_id`, null while no transaction has arrived, the root
then the earliest span whose parent is missing, its description as `transaction_name`; `transaction_name`, `op`,
`root_status`, its start as `timestamp`); `status` (`error` when `error_count` > 0); `updated_timestamp` of the
latest change; `duration_ms` of the whole trace; `services` in start order; `sources` (`sentry`, `otel`);
`projects`; `span_count`; `error_count` = `failed_spans` + `exceptions` (Sentry errors) + `error_logs`;
`n_plus_one_count`. Times are Unix seconds; a time or duration not known is null.

Filters, all must match; an empty string or list fails the call:

| Argument          | Matches                                                                                                                  |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `trace_id`        | One ID or a list, any case                                                                                               |
| `project`         | One or a list: only that part of each trace, which the row sums up                                                       |
| `source`          | `sentry` or `otel`                                                                                                       |
| `has_errors`      | `true`: `error_count` > 0                                                                                                |
| `n_plus_one`      | `true`: a group of repeated queries                                                                                      |
| `service`, `name` | Any service; the `transaction_name`: whole value, any case, `*` wildcard; `service: "*"` takes a trace without services  |
| `min_duration_ms` | The whole trace lasts this long; unknown duration does not match                                                         |
| `spans`           | Span conditions, below                                                                                                   |
| `min_spans`       | At least this `span_count`                                                                                               |
| `has_root`        | `true`: the root transaction has arrived, the service is done with the request                                           |
| `from`, `to`      | The last change, in the forms of the event filter                                                                        |
| `search`, `regex` | Words of the spans: names (a Sentry span is `op: description`), status messages, attributes, events, resource attributes |

`spans` is one condition or a list; each must be met by some span, every transaction included, the root too
(`{"op": "http.server"}` matches it). A condition holds
fields a span must all match: `op`, `description` (an OTel span's name), `service_name`, `source`, `peer_type`
(`db`, `http`, `cache`, `queue`, `unknown`), `is_error`, `attributes` (an object). Strings match the whole value in
any case with `*`, numbers equal, a list any of its values. A query to MySQL from a `POST /checkout`:
`{"spans": [{"op": "http.server", "description": "POST /checkout"}, {"op": "db*", "attributes": {"db.system": "mysql"}}]}`.

Wait for a trace with `traces_wait` (`since`, the filter of `traces_list`, `count`, `timeout`) rather than polling:
a trace counts once a change makes it match the filter, so put the condition in the filter. A batch of spans short
of it does not end the wait. Take the cursor before the code runs, then wait for the root of the service, its sign
that the request is done, and check the spans:

```text
traces_list {"limit": 0}                                         → cursor
traces_wait {"since": cursor, "trace_id": id, "has_root": true}  → the trace once its root arrived
trace_get   {"trace_id": id, "format": "spans"}                  → the spans to check
```

A check the filter can't express (three MySQL queries): wait again with the returned cursor and check each time.

`trace_get` takes `trace_id` (any case) and `project` to narrow it. As text, the default, it gives a header with
the `status`, the findings and the span tree with durations and attributes, cut at `max_length` (50 000); a
Sentry span is named `op: description`. With `format: spans` it gives an object in `structuredContent`, to check
spans in code: `transaction` (the root, null while none arrived; `profile_uuid` of its Sentry profile;
`parent_span_id`, set when it continues a remote call, `is_error` and `attributes` as a span has them),
`summary` (the counts of `traces_list`), `spans` (flat, earliest first; `parent_span_id`, `op`, `description`,
`status`, `start_offset_ms` from the root, `duration_ms`, `is_error`, `source`, `service_name`, `peer_type`,
`peer_address`, `attributes`; another service's transaction with `is_transaction: true`; a span of the root's ID
is the root node and the one `summary` counts, while `transaction` keeps the transaction's own fields,
any of which, as `status`, `is_error` or `attributes`, may differ from it), `n_plus_one`,
`related_errors` (`uuid` for `event_get`, `exception_type`, `exception_value`, `frame`), `related_log_count` and
`duration_ms`. `max_spans` (300, at most 2 000) keeps the earliest spans and adds `spans_omitted` with the `count`.
`max_length` with `spans`, or `max_spans` with text, fails the call. The trace
ID of a Sentry error, in its `trace` context, opens the trace of the failed request. Slow traces of the last hour:
`{"from": "1h", "min_duration_ms": 500}`. The least recently updated traces are dropped once the kept spans and
transactions pass 10 000 (`TRAP_TELEMETRY_MAX_SPANS`), and clearing the Sentry pages of the web UI drops them too.
OpenTelemetry metrics have no MCP tool.

`n_plus_one_count` counts the groups `trace_get` lists as findings above the tree, heaviest first. `n_plus_one` is
one SQL query (Redis and other NoSQL stores don't count), values shown as `?`, run 5 times or more in one
transaction: the line gives the span count, the summed ms, the transaction, `from file:line` when the spans carry
`code.filepath` (sentry-laravel sends it for slow queries only) and the first span `id:` to find in the tree. Fix
it in that code: load the rows in one query (eager loading, `WHERE id IN (…)`), then rerun and check that the
finding is gone. The query is `db.query.text`, `db.statement` or the span description; spans without a transaction
count under the one up their parents, else under the parent span that has not arrived. With `project`, only the
spans of those projects count.

## Logs

`logs_list` reads every log line in one stream: Monolog records, and Sentry and OpenTelemetry logs, which are not
events, so `events_list` and `events_wait` never see them. It reads like `events_list`: the lines added after
`since`, the first added first, a `cursor` (`l.`) covering both kinds, `has_more`, `limit` (50, at most 200; `0`
for the cursor of now). `order: newest` gives the latest lines by `timestamp`, those without one last; its cursor
still skips to now, so page back with `order: oldest` or `to`. A late OTel batch with older times still comes after
the cursor. A Monolog record replaced by its replace key is listed again with the same `id`; a deleted one is gone.
`total` counts every matching line, whatever `since` and `limit`.

Wait for lines with `logs_wait` (`since`, the filter of `logs_list`, `count` up to 200, `timeout` 30, at most 50)
rather than polling; it returns what `logs_list` would, with `timed_out`. Take the cursor before the code runs:
`logs_list {"limit": 0}`, then `logs_wait {"since": cursor, "trace_id": id, "level": ["error", "fatal"]}` gives the
errors of one request as they come. A replaced Monolog record counts once, at its latest change; a line deleted or
pushed out before the wait returns does not count.

A line holds `source` (`monolog`, `sentry`, `otel`), `level` of one vocabulary (`trace`, `debug`, `info`, `warn`,
`error`, `fatal`: Monolog's `WARNING` is `warn`, `NOTICE` `info`, `CRITICAL` and above `fatal`), `level_name` as
sent, `body`, `channel` (Monolog) or `service_name`, `trace_id`, `span_id`, `timestamp` (Unix seconds; a Monolog
line's is when Trap received it; null when sent without one), `project` and `attributes` (`context` and `extra` of
a Monolog record). The `id` of a Monolog line is its event UUID for `event_get`.

Filters: `source` and `level` (one, a list or a comma list, any case; an unknown value fails the call), `channel`,
`service`, `trace_id` (any case), `span_id` (leaves Monolog out: it has no span), `project` (one or a list), `from`
and `to` (the time made; a line without one is left out), `search` (every word in the message or a string or number
value of the attributes, not a key; `"quoted text"` is one phrase) and `regex`. An empty string or list fails the
call: leave the argument out. The logs of one request from every source: `{"trace_id": "<id>"}`; its errors: add
`"level": ["error", "fatal"]`. Buggregator Server's `window` is `from` here: `{"from": "15m"}`. Trap keeps 5 000
Sentry and OTel logs (`TRAP_TELEMETRY_MAX_LOGS`), dropping the oldest tenth above it; clearing the Sentry pages of
the web UI drops them too.

## Queue jobs

`list_queue_jobs` answers why a job failed or was retried: it groups the attempts (transactions and spans with op
`queue.process`: sentry-laravel, sentry-python Celery, OpenTelemetry spans that process a message) by
`messaging.message.id` into jobs of one project and consumer (`messaging.consumer.group.name`, else the OTLP
service), the latest finished first. A job fails when its last attempt fails with any status but `ok`, `cancelled`
and `unknown`; whether the worker retries it is not sent. `attempts` counts the runs, also those Trap missed when an
attempt reports earlier retries; `failed_attempts` the stored ones that failed. `latency_ms` is the time in the queue
before the last attempt, always milliseconds (sentry-laravel's seconds are converted). Each job holds
`dispatched_by`, the transaction that queued it, and its latest 10 attempts with their `trace_id` for `trace_get` and
errors with `uuid` for `event_get`; an error shows on one attempt only. Filters: `project`, `id` (a job's `id`:
`project/consumer/message-id`, without `consumer/` when it has none), `queue`, `job` (the class), `status` (`ok`,
`failed`, `retried`), `from`, `to` (the end of the last attempt). The jobs live in the stored traces: the same
limits and clearing.

## User feedback

Sentry user feedback (`feedback` and `user_report` items) is not an event either: `events_wait` never sees it,
an envelope of only feedback included, so read it with `list_feedback`. `event_id` takes the Sentry event ID of an
error, with or without dashes; `error_uuid` in the result is that error's `uuid` for `event_get`. The last 1 000
entries are kept, pinned errors or not. Clearing the Sentry pages of the web UI drops them too, but the feedback on
a pinned error when the clear keeps the pinned events.

## Cron jobs

Cron check-ins are not events either: `events_wait` never sees them, so read the jobs with `list_crons`
(`project`, `slug` as the job sent it or as Trap keeps it, `attention: true` for the jobs whose last run failed,
timed out or was missed, `check_ins`: the newest runs of each, 5 by default, 0 to 100). A job reports
`in_progress`, `ok` and `error`; Trap writes `missed` (no check-in within `checkin_margin` minutes of a slot),
`timeout` (started, no end within `max_runtime` minutes) and `unknown` (the slot fell while Trap was not running).
A downtime makes one `unknown` row, and the next slot is the first after Trap woke up. A run that starts less than a
minute before a crontab slot, and less than the margin or a quarter of the time since the previous slot, is the run
of that slot: the clock of its host runs ahead. A run late for the previous slot, or while it still waits for its
run, stays the run of the previous slot. A heartbeat (another `in_progress` of a started run) gives the run its
own max runtime again; a new `max_runtime` applies to the runs that start later. `schedule` reads
`crontab 0 3 * * *` or `every 10 minutes`; a job without one is never missed. A run's `output` is the last 1 024
bytes of a ping body; the web UI shows up to 10 KB. Trap keeps 200 jobs with their newest 100 runs and 8 MB of
output in all, the oldest runs losing theirs first; clearing the Sentry pages of the web UI drops the runs and keeps
the jobs.
