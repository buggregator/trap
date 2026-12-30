# MCP server

The `--mcp` option of [`run`](cli.md#run) starts a [Model Context Protocol](https://modelcontextprotocol.io) server
inside Trap, so AI agents such as Claude Code can connect to it. The CLI marks it experimental.

```bash
vendor/bin/trap --mcp
```

The server answers at <http://127.0.0.1:8000/mcp> over the Streamable HTTP transport. Add it to Claude Code:

```bash
claude mcp add --transport http trap http://127.0.0.1:8000/mcp
```

Other clients take the same URL with the `http` (Streamable HTTP) transport type. PHP code, as a test that waits
for the mail it sent, reads the same data with the [client](client.md) of Trap, over the HTTP API.

## Tools

The tools read the events Trap has caught, [CSP reports](#csp-reports), [HTML pages](#html-pages) and
[binary data](#binary-data) among them,
the Sentry and OpenTelemetry
[traces](#traces) it has received, the [service map](#service-map) and the [queue jobs](#queue-jobs) in them, the Monolog, Sentry and OpenTelemetry [logs](#logs)
in one stream, the [links and codes](#links-and-codes-of-a-mail) of a mail, Sentry [user feedback](#user-feedback),
[cron jobs](#cron-jobs), and the call trees of
[Xdebug traces](#xdebug-traces). The events are the ones the [web UI](web-ui.md) shows, kept with
`--mcp` alone too. An event deleted in the UI is gone for the agent. An event
the agent deletes is gone from the UI on its next load; a page already open keeps showing it.

| Tool            | Arguments                                                                          | Result                                                                                                                                                                                            |
| --------------- | ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `events_list`   | `since` (cursor), [filters](#filters), `order`, `include`, `max_length`, `limit`   | `events`: `uuid`, `type`, `project`, `timestamp`, `is_pinned`, `summary`, `fields`, `text` each; `cursor` to pass next; `has_more`                                                                |
| `events_wait`   | `since` (cursor), [filters](#filters), `count`, `timeout`, `include`, `max_length` | As `events_list`, and `timed_out`; see [Waiting for events](#waiting-for-events)                                                                                                                  |
| `events_facets` | [filters](#filters), `fields`, `limit`                                             | `total` of the matching events; `facets`: by `type`, `project` and each field, the most frequent `values` with their `count`, and `distinct`; `complete`; see [Counting values](#counting-values) |
| `event_get`     | `uuid`, `format`, `max_length`                                                     | The event as plain text; with `format: payload` as an object with the web UI payload and its [assets](#assets)                                                                                    |
| `event_delete`  | `uuid`, or `uuids` (200 at most)                                                   | `deleted`: the number of deleted events; `not_found`: the UUIDs of no stored event, when some are                                                                                                 |
| `events_clear`  | `since` (cursor), [filters](#filters), `include_pinned`                            | `removed`: the number of deleted events; `kept_pinned`; `incomplete`, `cursor` when [out of time](#time-limit)                                                                                    |
| `event_pin`     | `uuid`, `pinned` (`true` by default)                                               | `uuid`: the UUID the event is stored under; `is_pinned`: whether it is pinned now                                                                                                                 |

These names follow the [MCP contract](../spec/mcp/README.md) Trap shares with Buggregator Server; the old ones still
work for now, see [Renamed tools](#renamed-tools).

- `events_list` returns the events added or updated after `since`, oldest first, at most `limit` of them
  (50 by default, 200 at most). `since` is the opaque `cursor` of an earlier call; without it, or with a cursor
  of an earlier run of Trap, the tool lists all the events. A cursor starts with the mark of its stream, `e.` for
  the events, `t.` for the traces and `l.` for the log lines: a cursor of `traces_list` fails the call rather than
  listing all the events.
- `limit: 0` returns no events, only the `cursor` of the latest change, with `has_more: false`: the way to take a
  cursor before triggering the code. It takes no other argument: `limit: 0` with any other fails the call.
- An argument sent as `null`, or as the default its schema declares, counts as not sent: `limit: 0` with
  `order: "oldest"` returns the cursor too. `events_clear` is the exception, below.
- `order: newest` returns the latest `limit` matching events, newest first. Then `has_more` tells that older
  matching events were left out, and `cursor` still points at the latest change: the next call with it gets only
  the events changed after this one.
- `timestamp` is when the event was caught: Unix seconds as a number, the microseconds as the fraction, as
  `1794823842.033412`.
- `fields` of an event are the ones [`where`](#filters) filters by; an event without fields has no `fields`.
- `is_pinned` tells whether the event is pinned, in every event. `replace_key` is the key an event is
  [updated in place](web-ui.md#events-updated-in-place) by; `is_sticky: true` marks one that came to stay on top of
  the web UI list. Each of these two is absent otherwise.
  The header line of `event_get` tells the same, with the line breaks, other control characters and backticks of
  the key as spaces. A pin or unpin does not list the event again with `since`.
- `include: text` adds `text` to each event: its text as `event_get` gives it, without the header line, cut to
  `max_length` characters, 2 000 by default and 50 000 at most. The texts of one response take 500 000 characters
  at most: the call stops before the event that would exceed that, with `has_more: true`. With `order: oldest`
  the returned `cursor` goes on from that event; with `order: newest` it still points at the latest change, and
  the events left out are the older ones, as past `limit`.
- `event_get` gives the event as plain text by default, `format: text`: a header line, then the text of its module,
  as for a Sentry event, or the one the console prints. It cuts a text longer than `max_length` characters,
  50 000 by default, and says so. A Sentry event has [a text of its own](#sentry-events).
- `event_get` with `format: payload` gives the event as an object in `structuredContent`, for code: the fields of a
  listed event (`uuid`, `type`, `project`, `timestamp`, `is_pinned`, `summary`, `fields`, `replace_key`,
  `is_sticky`), `payload`, the whole payload the web UI gets for the event, not the preview of its list, and
  `assets`, the [assets](#assets) of the event when it has any. A payload whose JSON passes 1 MiB is left out:
  `payload_omitted: {"reason": "too_large", "size": <bytes>, "limit": 1048576}` stands in its place, and
  `format: text` still reads the event. `max_length` with `format: payload` fails the call: it would cut nothing.
- `event_delete` deletes the events of the given UUIDs. The store keeps no trace of a deleted event, so a UUID deleted
  before, pushed out by newer events or mistyped is the same: it is listed in `not_found`, and a call that finds none
  of its UUIDs fails. A repeated call deletes nothing more, so the tool is marked idempotent.
- `events_clear` without arguments deletes all the events but the pinned ones, pinned in the [web UI](web-ui.md) or
  with `event_pin`. With a filter too, it keeps the matching pinned events and returns their number as
  `kept_pinned`, present when it kept some. `include_pinned: true` deletes them too: the tool tells the agent to pass it only when the user asks to
  delete the pinned events. Its `since` must be a cursor of `events_list`, `events_wait` or `events_clear`
  of this run of Trap, so a stale cursor doesn't turn "the newer ones" into all of them: an empty or malformed
  cursor, a cursor of `traces_list`, of an earlier run or ahead of the events fails the call, and nothing is
  deleted. Take a fresh cursor, or leave `since` out to clear all the events. An argument sent as `null` fails
  the call too, rather than read as left out.
- `event_pin` pins an event, or unpins it with `pinned: false`. A pinned event is kept by a clear and pushed out
  last. The web UI shows it in favorites, with a star, when it loads the event list again, as one added in another
  tab.
- An argument a tool doesn't declare, such as a misspelt `sinse`, fails the call with the list of the arguments
  the tool takes, and nothing runs. Ignored, it would widen the call: `events_clear` would delete every event.
- A tool that returns JSON declares its `outputSchema` and sends the object as `structuredContent`, with no JSON
  copy of it in `content`: the copy would double every result for an agent whose host passes both. A client of
  protocol `2025-03-26`, which has no `structuredContent`, gets the copy as the only text item of `content`; Trap
  tells the version by the `MCP-Protocol-Version` header, and takes a request without it for `2025-03-26`.
  `TRAP_MCP_CONTENT_JSON=1` (`/trap/mcp/@contentJson` in `trap.xml`) sends the copy to every client, for clients
  that read only `content`. `event_get` declares no `outputSchema`, as `format: text` returns text; its object of
  `format: payload` follows the same rules.
- A failed call is a result with `isError: true`: its text says what went wrong and what to do next, for the agent,
  and `_meta: {"buggregator.dev/error": "<kind>"}` tells the kind, for code:
  - `invalid_argument`: a missing, malformed or unknown argument, a condition that takes nothing, a wait in a
    JSON-RPC batch, an expression of `xdebug_eval` that fails, by a syntax error or a PHP warning, a `frame` of
    `xdebug_variables` past the stack or a `context` Xdebug doesn't have;
  - `not_found`: no event, trace, profile, Xdebug trace, Xdebug session or breakpoint of the given ID, or no Xdebug
    session at all for a call without `session_id`; no variable of the `name` of `xdebug_variables`;
  - `limit_exceeded`: a filter hit a limit while it ran, as a pattern a PCRE limit stops; an offset in an Xdebug
    trace beyond its size limit;
  - `unavailable`: the feature is off: the `xdebug_*` tools without `--xdebug`, `xdebug_eval` and a breakpoint
    `condition` without `TRAP_XDEBUG_ALLOW_EVAL`, stepping and breakpoint changes with
    `TRAP_XDEBUG_ALLOW_CONTROL=0`;
  - `internal`: anything else, as, for now, the refusals of an Xdebug session in a state that doesn't allow the
    call: not paused, driven by an IDE, or Xdebug not answering.

  A renamed tool called by its old name keeps its `buggregator.dev/deprecated` note next to the kind. An unknown
  tool is the JSON-RPC error `-32602`.
- The result of `initialize` carries the version of the contract the tools follow:
  `_meta: {"buggregator.dev/contract": "1"}`.

### Assets

The bytes of an event never come in a tool result: a mail attachment or embedded image, a file uploaded with a
dumped request, the raw [binary data](#binary-data). `event_get` with `format: payload` lists each in `assets`:

| Field       | Meaning                                                              |
| ----------- | -------------------------------------------------------------------- |
| `uri`       | `buggregator://events/{uuid}/assets/{asset}`, to read the bytes with |
| `name`      | The file name, as sent                                               |
| `mime_type` | The media type, as sent; null when none was                          |
| `size`      | The size in bytes                                                    |

- `content` holds a `resource_link` item for each asset too, for the MCP clients that follow such links; not for
  a client of protocol `2025-03-26`, which has no such items and reads the URIs in its JSON copy.
- A link of the web UI to an asset in the payload, as the `/api/smtp/attachments/...` of an image in the HTML of a
  mail or the `uri` of an uploaded file, is the asset URI.
- The MCP server declares the `resources` capability. `resources/read` with the URI returns the bytes as one
  base64 `blob` item with its `mimeType` (`application/octet-stream` for an asset sent without one).
  `resources/templates/list` gives the URI template; `resources/list` is empty, as events come and go too often
  for a list of them.
- A URI of no asset, or of an event deleted or pushed out since, gets the JSON-RPC error `-32002`, resource not
  found. The token and the `Origin` check of the endpoint hold for `resources/read` as for any request.
- `resources/read` gives 32 MiB at most: a larger asset gets the JSON-RPC error `-32603` with
  `data: {"size": <bytes>, "limit": 33554432}`, and nothing is read. Of an asset that tells no size, Trap reads one
  byte past the cap at most, and `size` is that count, the message says "at least". The [web UI](web-ui.md)
  downloads it whole.

### Filters

`events_list`, `events_wait`, `events_clear` and `events_facets` take the same filter. An event must match all the
arguments given.

| Argument  | Matches                                                                                                                                       |
| --------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `type`    | One event type or a list: `var-dump`, `smtp`, `monolog`, `ray`, `sentry`, `profiler`, `http-dump`, `xdebug-trace`, `csp`, `html`              |
| `project` | One project or a list; events sent without a project belong to `default`                                                                      |
| `from`    | Events caught at this time or later: a timestamp, ISO 8601 (UTC without an offset) or a duration back from now: `30s`, `5m`, `2h`, `1d`, `1w` |
| `to`      | Events caught at this time or earlier, in the same forms                                                                                      |
| `search`  | Events whose summary or text, as `event_get` gives it without the header line, holds all these words                                          |
| `regex`   | `true` makes `search` a PCRE pattern without delimiters, matched in any case                                                                  |
| `where`   | Events whose fields match all the given ones                                                                                                  |

- A timestamp is Unix seconds as a JSON number, from 0 to 253402300799, and stands for that exact moment: the
  `timestamp` of a listed event passed back as `from` or `to` takes that event in. A string of digits is not a
  timestamp.

- An ISO 8601 time stands for the whole span of its last written unit: `to: "2026-11-16"` takes the events of that
  whole day, `to: "2026-11-16T10:00"` those of 10:00 too. A duration is exact.
- `search` takes words: every word must occur, in any order and as a part of a word too, so `pay decl` finds
  `Payment declined`. `"quoted text"` is one phrase; a quote left unclosed runs to the end. Case is ignored for
  Latin letters only: other letters match as written. With `regex: true` the whole `search` is one pattern instead.
  The old `list_events`, `wait_for_events` and `clear_events` take words too.
- `search` looks through the summary and only the first 64 KB of the text of each event: the texts are kept for
  the next searches, and a longer one would make every search render it again. The cache holds that much for
  every event the buffer keeps ([`maxEvents`](configuration.md#trapxml)), but at least 16 MB and at most 256 MB.
  While an agent uses the tools, and for 5 minutes after its last call, the texts of new events are rendered in
  the background, so a search usually finds them ready. Events larger than 256 KB are left out of that: rendering
  one stalls the server for a noticeable time, so a search renders it when it gets to it.
- In `where`, a string matches the whole value in any case, and `*` stands for any characters. A number matches
  an equal number. A list of values matches when any of them does. A field with a list of values, such as `to`,
  matches when any of its values does. An event without the field does not match, so a field of another type
  matches nothing; a field no type has fails the call, and so does a boolean value. The `from` field of a mail is
  its sender, unrelated to the `from` time.
- A duration takes its unit in lower case: `5M` fails the call rather than meaning 5 minutes. A duration longer
  than 100 years fails the call too.
- A condition that takes nothing fails the call rather than being left out: an empty list of `type` or `project`,
  an empty string in `type`, `project`, `search` or a `where` value, a `search` of no words, `where` without
  fields, `regex` without `search`. Otherwise `events_clear` would delete every event.
- A pattern that hits a PCRE limit, as nested quantifiers on a long text do, fails the call, and `events_clear`
  deletes nothing then.

#### Time limit

Rendering the text of a large dump for `search` takes milliseconds, so a search over many large events can take
seconds. Trap catches events and answers other requests meanwhile, and a call stops checking events after 5 seconds:

- `events_list` returns the matching events found so far with `has_more: true`, even when they are fewer than
  `limit`. With `order: oldest` the returned `cursor` goes on from the first event left unchecked: call again with
  it as `since`. With `order: newest` the cursor still points at the latest change, so call again without it:
  the texts rendered so far are kept, and the next search gets further.
- `events_clear` deletes the matching events found so far and returns `incomplete: true` with a `cursor`: call
  again with the same filter and that cursor as `since` to delete the rest.
- An event deleted or changed while the call runs is left out: the changed one comes with the next call that
  passes the cursor, and `events_clear` deletes only the events that have not changed since they matched.
  `events_facets` has no cursor: it counts a changed event as it is now.
- A call goes on until it is done or out of time even when the client disconnects or cancels it;
  only [a wait](#waiting-for-events) stops then, in the middle of a check too.
- Rendering the summaries counts too: a plain `events_list` over many very large events not rendered
  yet may return fewer than `limit` events with `has_more: true`.

| Type        | Fields                                                                                                                                        |
| ----------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `var-dump`  | `label`, `value_type`, `language`, `file`                                                                                                     |
| `monolog`   | `level`, `channel`, `trace_id`                                                                                                                |
| `sentry`    | `level`, `exception` (the types of the chain), `environment`, `release`, `transaction`, `server_name`, `status` (of the response), `trace_id` |
| `smtp`      | `subject`, `from`, `to`, `cc`, `bcc` (the addresses, or the names without one), `trace_id`                                                    |
| `http-dump` | `method`, `path` (decoded: `a b`, not `a%20b`), `host`, `trace_id`                                                                            |
| `ray`       | `payload_type`, `exception`, `label`, `color`                                                                                                 |
| `profiler`  | `name` (the application or the file), `format`, `trace_id`                                                                                    |
| `csp`       | `report_type`, `directive`, `blocked`, `disposition`, `page`, `source_file` (of each report of the request)                                   |
| `html`      | `title`, `kind` (`page`, or `binary` for [binary data](#binary-data)), `format` (of binary data, as `tls`, `gzip`, `text`)                    |

`trace_id` ties an event to a trace, for `trace_get` and the `trace_id` filter of `logs_list`. It is read as the
web UI reads it: of a Monolog record from `extra.trace_id` or `context.trace_id`; of a Sentry event from its `trace`
context; of a mail or an HTTP dump from the first `sentry-trace`, `traceparent` or `X-Trace-Id` header that holds a
valid trace ID, in lower case; of a profile from the `trace_id` of its metadata.

An `xdebug-trace` event has no fields: its summary starts with the URL or the name of the trace, so `search` finds it.
The summary of an `smtp` event ends with the [other versions](smtp.md#other-versions-and-invites) of the email and
its invite, as `Sprint review from ann@example.com to bob@example.com; versions: Apple Watch, Calendar; invite`,
or `cancelled invite`, `invite reply`; `event_get` shows each version and the invite.
The `events_list` description lists the fields too. Examples:

- Errors in the last 5 minutes: `{"from": "5m", "where": {"level": "error"}}`: the log records and the Sentry
  events of the `error` level.
- A dump containing `order_id`, with its text: `{"type": "var-dump", "search": "order_id", "include": "text"}`.
- POST requests to `/api/orders*`: `{"type": "http-dump", "where": {"method": "POST", "path": "/api/orders*"}}`.
- The latest mail to a customer: `{"where": {"to": "*@example.com"}, "order": "newest", "limit": 1}`.

### Waiting for events

`events_wait` saves the agent a loop of `events_list` calls while the code it has triggered runs. The result
is what `events_list` with the same arguments, `order: oldest` and `limit: count` returns once it holds `count`
events (1 by default, 50 at most), plus `timed_out: false`. After `timeout` seconds (30 by default, 50 at most)
the result is what that call returns then, possibly no events, with `timed_out: true`: it is not an error.

- Without `since` the wait counts only the events changed after it starts. The agent calls it after the command
  that triggers the code, so the events sent before that are missed. Take a `cursor` with `events_list` and
  `limit: 0` before triggering the code, and pass it as `since`: the events that came in between count, and a wait
  for the ones already there returns at once.
- `cursor` and `has_more` are those of `events_list`: pass the returned `cursor` to `events_list` or to the next
  wait, and no event is missed.
- An event updated while the call waits, as a Ray message updated by the application, is listed once, at its
  latest change. An event deleted, or updated so that it no longer matches, is not listed and doesn't count.
- When the texts of `include: text` fill the result before `count` events, the call returns at once with
  `has_more: true`, as more events would not fit.
- With a short `timeout`, or `0`, the events already there after an older `since` still get the full
  [time limit](#time-limit) to be checked, as with `events_list`. A check that runs out of time goes on at once,
  getting further each time, as the events already checked are not checked again.
- The durations of `from` and `to`, such as `5m`, count back from the start of the wait.
- A wait inside a JSON-RPC batch fails: the batch is answered once all its calls are done, so a wait would hold
  up the rest. Send each wait as a request of its own.
- The MCP TypeScript SDK and Codex give up on a call after 60 seconds by default, so the timeout stays below that.
  To wait longer, wait again with the returned cursor.
- A waiting call costs nothing until an event arrives: Trap catches events and answers other calls meanwhile,
  other waits too. Only a change gets the events checked again, and then only the new and changed ones go
  through the filter; a `search` over large events checks them a slice at a time, as under the
  [time limit](#time-limit).
- The wait stops when the client closes the connection, as clients do on cancelling a call, even in the middle
  of a check, and returns nothing to it. A client that sends only `notifications/cancelled` and keeps the
  connection open gets the wait running until it is done or out of time: the stateless server does not match the
  notification to the call.

The agent runs the tests and waits for the error they log:

1. `events_list` with `{"limit": 0}` → `{"events": [], "cursor": "e.5f3a9c1e:12", "has_more": false}`.
2. The agent starts the tests.
3. `events_wait` with `{"since": "e.5f3a9c1e:12", "type": "monolog", "where": {"level": "error"}}`
   → as soon as the record arrives, or at once if it already has:

   ```json
   {
       "events": [
           {
               "uuid": "7c1d2e3f-...",
               "type": "monolog",
               "project": "default",
               "timestamp": 1794823842.033412,
               "is_pinned": false,
               "summary": "ERROR app: Payment declined",
               "fields": {"level": "ERROR", "channel": "app"}
           }
       ],
       "cursor": "e.5f3a9c1e:14",
       "has_more": false,
       "timed_out": false
   }
   ```

4. To catch what the tests send next, the agent waits again with `{"since": "e.5f3a9c1e:14", ...}`.

### Counting values

`events_facets` counts the values of the events that match a [filter](#filters): of `type`, `project` and each
field, the most frequent first. It shows what there is before listing: which levels, channels, exception types or
mail recipients occur, and how often. `fields` names the facets to count, all of them without it; `limit` is the
most values of each, 20 by default and 100 at most, and `distinct` tells how many there are.

```json
{
    "total": 3,
    "facets": {
        "type": {"values": [{"value": "monolog", "count": 3}], "distinct": 1},
        "level": {"values": [{"value": "ERROR", "count": 2}, {"value": "INFO", "count": 1}], "distinct": 2}
    },
    "complete": true
}
```

A value of a field is counted as `where` matches it, in any case, so `events_list` with
`{"where": {"level": "ERROR"}}` lists the 2 events counted; a value with `*` is a pattern in `where` and may match
more. `type` and `project` are counted as written and go to the arguments of those names. A call stops counting at
the [time limit](#time-limit) of `events_list`, with `complete: false` and the counts of the events checked so far.

### Sentry events

`event_get` gives a [Sentry](sentry.md) event as a compact text to fix the error from, rather than as the console
prints it:

- The metadata, one `Name: value` line each: event ID, type when not `event`, level, message, transaction and its
  duration, environment, release, server, platform, logger, SDK, fingerprint, tags and user. The message is
  `logentry.formatted`, else `message`, else `logentry.message`.
- The exception chain: the thrown exception first, then the ones that caused it down to the root cause, each with
  its type, value and mechanism (`handled` or `unhandled`). An exception without frames of its own, as native SDKs
  send it, gets those of its thread, or of the crashed one. An event without exceptions gets the stack trace of the
  event, or of its crashed or current thread.
- The stack frames, innermost first and numbered from `#0`: file and line, the function. The innermost frame and the
  application frames come with the lines around their line, the absolute path and the local variables when the SDK
  sends them. Frames of libraries are those with `in_app: false` and those under a `vendor`, `node_modules` or
  `site-packages` directory, as some SDKs mark every frame in-app; a run of two or more of them is one line,
  `… 23 vendor frames #2-#24 …`. When all the frames are of libraries, none are collapsed.
- The outermost frames a cause shares with the exception above it are one line, `… 20 frames in common with the
  exception above …`, and a frame already shown with its code is not shown with it again.
- The request: method, URL, query, headers without cookies and the headers of the browser (`sec-*`, `accept-encoding`,
  `accept-language`, `connection` and the like), body. The values of the headers and query parameters (of the URL
  and its fragment too, at any depth of a query map) whose names contain `authorization` (`authorisation`),
  `authentication`, `token`, `secret`, `password` (`passwd`), `api-key` (`api_key`, `api key`, `apikey`) or `cookie`
  in any case, and the password of a URL, are `[Filtered]`. A password with a raw `/`, `?` or `#` in it, not
  percent-encoded, may still show in part. The headers `Referer`, `Location`, `Origin` and `Content-Location` are
  filtered as URLs, and so are URLs in query values, encoded or not, as of a redirect, and in the strings of a query
  map or of a URL sent as a list at any depth; a value nested in more than 5 such URLs, or 32 levels of a query map,
  is `[Filtered]` whole. Of such a map or list, and of a header sent as a list, the items past 20 of a level or past
  the first 2400 bytes are counted. The first 4 KB of a URL or a query string are filtered, more than its line shows.
  The body and the other sections are shown as sent. The query is one line of up to 300 characters; the request is
  at most 16 KB with its body, and the headers past that are left out and counted.
- The contexts, such as `runtime`, `os` and `trace` with its IDs, one line each; the latest breadcrumbs, oldest first;
  the extra data.
- An envelope of several items shows each of them under `--- Item 2 of 3: attachment ---`: an attachment by its
  name, type and size; a transaction, sent with the error, by its name, duration, number of spans (itself included)
  and trace ID, to read with [`trace_get`](#traces), or as an event when it has no trace ID; an item that is not an
  event, such as `session`, `client_report` or `check_in`, by its fields in one line. The web UI shows the first
  item only. A search looks through the first 64 KB of the whole envelope, so the details of later items may not be
  found.

The sections come in this order: the metadata, the exception chain, the request, the contexts, the breadcrumbs, the
extra data. A [search](#filters) looks through the first 64 KB of the text, so the causes that would
take the chain past 32 KB are left out and counted; past less than 32 KB when the metadata and the request are
large, so that the contexts and the breadcrumbs start within the 64 KB. A thrown exception larger than that is shown
without the code and variables of its frames, and then with fewer frame lines; so is the stack trace of an event
without exceptions.

Bounds; what is left out is counted, as `… 5 more …`:

| What                                            | At most                                  |
| ----------------------------------------------- | ---------------------------------------- |
| Exceptions of a chain                           | 10 in 32 KB or less, see above           |
| Frame lines of a stack trace                    | 30                                       |
| Frames shown with their code                    | 3 per stack trace                        |
| Lines of code around the line of a frame        | 3 before, 3 after                        |
| Variables of a frame                            | 10                                       |
| Request headers                                 | 15 in 16 KB of the request with its body |
| Breadcrumbs                                     | the last 10                              |
| Tags, user fields, contexts, extra entries      | 20                                       |
| Items of an envelope                            | 20                                       |
| Characters of an exception value, message, body | 2 000                                    |
| Characters of another value                     | 300; of a code line, 200                 |

The modules (installed packages) are left out. The fields of a Sentry event for `where` are in [Filters](#filters).
A Sentry event of a shape the text fails on is shown as its summary and the error, not as its payload, which would
show the secrets; a search looks through that text only.

```text
sentry event 0b9e4a1c-... at 2026-11-16T10:10:42.033+00:00, project default
RuntimeException: Error when getting value.

Event ID: 8beb0492c70349d28242468e7028cfa6
Level: error
Environment: production
Platform: php
SDK: sentry.php 4.10.0

Exception chain of 2, the thrown one first, then what caused it; stack frames innermost first:
RuntimeException: Error when getting value.
  Mechanism: generic, unhandled
  #0 src/Console/DoNothing.php:57 in App\Console\DoNothing::getValue
     path: /app/src/Console/DoNothing.php
     54 |     try {
     55 |         $_SERVER['VAR_DUMPER_FORMAT'];
     56 |     } catch (\Throwable $e) {
   > 57 |         throw new \RuntimeException('Error when getting value.', 69, previous: $e);
     58 |     }
  #1 src/Console/DoNothing.php:41 in App\Console\DoNothing::__invoke
     ...
  … 23 vendor frames #2-#24 …
  #25 app.php:33
Caused by ErrorException: Warning: Undefined array key "VAR_DUMPER_FORMAT"
  ...

Contexts:
  runtime: name=php, version=8.4.1
  trace: trace_id=f6214e4aba254e41b6688c9b3a9d88b7, span_id=5da59e19760b4293
```

### Traces

Traces are not events: [Sentry transactions and spans](sentry.md#what-an-envelope-gives) and
[OpenTelemetry spans](opentelemetry.md) go to the trace store the [Sentry pages](web-ui.md#sentry-pages) of the web
UI show, and the tools read it, with `--mcp` alone too. Its limit,
[`TRAP_TELEMETRY_MAX_SPANS`](web-ui.md#sentry-pages), applies: above it the least recently updated traces are
dropped. Clearing the Sentry pages of the web UI drops their traces for the tools too.

| Tool          | Arguments                                                           | Result                                                                                                                                           |
| ------------- | ------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| `traces_list` | `since` (cursor), [trace filter](#trace-filter), `order`, `limit`   | `traces`: one row per trace, see below; `cursor` to pass next; `has_more`                                                                        |
| `traces_wait` | `since` (cursor), [trace filter](#trace-filter), `count`, `timeout` | As `traces_list`, and `timed_out`; see [Waiting for a trace](#waiting-for-a-trace)                                                               |
| `trace_get`   | `trace_id`, `project`, `format`, `max_length`, `max_spans`          | The trace as plain text, or with `format: spans` as an object of its spans, errors and repeated queries; see [Reading a trace](#reading-a-trace) |

- `traces_list` returns the traces changed after `since`, oldest change first, at most `limit` of them (20 by
  default, 100 at most). It reads a stream as `events_list` does: its cursors start with `t.`, `limit: 0` returns
  only the cursor of the latest change, `order: newest` the latest `limit` traces, newest first, and a call stops
  checking traces after 5 seconds, as a long `search` may take longer, with `has_more: true` and a cursor that goes
  on from the first unchecked trace.
- A trace comes in parts, so it changes when a span or a transaction of it arrives, and whenever one of its counts
  changes: a Sentry error of it, or a log line of it of the level `error` or `fatal`, of any source, arriving; a
  Monolog record of it replaced into or out of those levels; an error event of it deleted with `event_delete`. Other
  log lines change nothing, and a log line or an error pushed out by a limit or removed by a clear, as a Monolog
  record or a Sentry error removed by `events_clear` or a Sentry log by the log limit, changes the counts, not the
  trace. A changed trace is listed again, once, and `updated_timestamp` is the time of its latest change: so
  `has_errors: true` with `since` sees a trace whose error came after its spans.
- A row has the fields of the trace list of the web UI:

  | Field               | Meaning                                                                                                   |
  | ------------------- | --------------------------------------------------------------------------------------------------------- |
  | `trace_id`          | The ID for `trace_get`                                                                                    |
  | `transaction_id`    | The root transaction; null while none has arrived                                                         |
  | `transaction_name`  | The name of the root                                                                                      |
  | `op`                | The operation of the root, as `http.server`                                                               |
  | `status`            | Of the whole trace: `error` when `error_count` is above 0, else `root_status`, `ok` when it is empty      |
  | `root_status`       | The status of the root as sent; empty when it sent none                                                   |
  | `timestamp`         | When the root started, null when unknown                                                                  |
  | `updated_timestamp` | The time of the latest change of the trace                                                                |
  | `duration_ms`       | From the earliest start to the latest end of any span, work after the root ends included; null if unknown |
  | `services`          | The services of the trace, in the order they started                                                      |
  | `sources`           | `sentry`, `otel`: Sentry first                                                                            |
  | `projects`          | The projects the parts of the trace were sent to                                                          |
  | `span_count`        | The spans and transactions                                                                                |
  | `error_count`       | `failed_spans` + `exceptions` + `error_logs`                                                              |
  | `failed_spans`      | The spans and transactions of a failure status                                                            |
  | `exceptions`        | The Sentry errors of the trace                                                                            |
  | `error_logs`        | The log lines of the trace of the level `error` or `fatal`, Monolog, Sentry and OpenTelemetry ones alike  |
  | `n_plus_one_count`  | The groups of [repeated queries (N+1)](web-ui.md#repeated-queries-n1)                                     |

  Times are Unix seconds, the microseconds as the fraction; `updated_timestamp` passed back as `from` or `to` takes
  its trace in.
- The root is a transaction: a Sentry transaction, or the entry span of an OpenTelemetry service. Of several, one
  without a parent goes first, then the earlier start, then the lower ID. While no transaction has arrived, the
  root is the earliest span without a parent, else the earliest span whose parent has not arrived; then
  `transaction_id` is null and the other root fields are of that span, its description as the name: an
  OpenTelemetry span's name, a Sentry span's description without its op.
- A span or a transaction fails with an OpenTelemetry status of `ERROR`, or a Sentry status of `internal_error`,
  `unknown_error` or `error`. A transaction and a span of the same ID count once.
- Slow traces of the last hour: `{"from": "1h", "min_duration_ms": 500}`; failed checkouts:
  `{"has_errors": true, "name": "POST /checkout*"}`.

#### Trace filter

A trace must match all the arguments given. A condition that takes nothing, as an empty string or an empty list,
fails the call, and so does `regex: true` without `search`.

| Argument          | Matches                                                                                               |
| ----------------- | ----------------------------------------------------------------------------------------------------- |
| `trace_id`        | One trace ID or a list, in any case                                                                   |
| `project`         | One project or a list: only the part of each trace sent to these projects, which the row sums up      |
| `source`          | `sentry` or `otel`: the traces with a part from it                                                    |
| `has_errors`      | `true`: the traces whose `error_count` is above 0                                                     |
| `n_plus_one`      | `true`: the traces with a group of repeated queries                                                   |
| `service`         | One service or a list: the traces with a part of any of them; `*` takes a trace without services too  |
| `name`            | The traces whose `transaction_name` matches                                                           |
| `min_duration_ms` | The traces that last this long or longer, the whole trace; a trace of unknown duration does not match |
| `spans`           | The traces with spans that match, see [span conditions](#span-conditions)                             |
| `min_spans`       | The traces of at least this many spans and transactions (`span_count`)                                |
| `has_root`        | `true`: the traces whose root transaction has arrived; `false`: those still without it                |
| `from`, `to`      | The traces last changed in this span of time, in the forms of [the event filter](#filters)            |
| `search`          | Words, as in [the event filter](#filters), of the spans of a trace                                    |
| `regex`           | `true` makes `search` a PCRE pattern without delimiters, matched in any case                          |

- `service` and `name` match the whole value in any case, with `*` for any characters: `GET /api/*`.
- `search` looks through the names of the spans (a Sentry span is named `op: description`), their status messages,
  attributes, and events, such as an exception with its message, and the attributes of OpenTelemetry resources, one
  `key=value` line per attribute.
- `has_root: true` keeps the traces whose root transaction has arrived. An SDK exports the entry span of a service
  when it ends, after its children, so the root tells that the service is done with the request; a distributed
  trace may still get the parts of other services.

##### Span conditions

`spans` is one condition, an object, or a list of them. A trace matches when each condition is met by a span of
it, every transaction included, the root too: `{"op": "http.server"}` matches the root, unlike in `spans` of
`trace_get`, which leaves the root out. Two conditions may be met by the same span. "A `POST /checkout` entry and a query to
MySQL":

```json
{"spans": [{"op": "http.server", "description": "POST /checkout"}, {"op": "db*", "attributes": {"db.system": "mysql"}}]}
```

A condition holds fields of a span, all of which the span must match, at least one: `op`, `description` (an
OpenTelemetry span's name, a transaction's name), `service_name`, `source` (`sentry`, `otel`), `peer_type` (`db`,
`http`, `cache`, `queue`, `unknown`; a transaction has none), `is_error` and `attributes`, an object of attribute
values. A string matches the whole value in any case, with `*` for any characters; a number an equal number; a list
of values any of them, in every field but `is_error`, which takes one boolean. A span without the field does not
match. An unknown field, a condition without fields, an empty string or an empty list fails the call. With
`project`, the conditions look at the part of the trace sent to those projects.

#### Waiting for a trace

`traces_wait` waits until the traces changed after `since` that match the [trace filter](#trace-filter) number
`count` (1 by default, 50 at most), or until `timeout` seconds pass (30 by default, 50 at most), and returns what
`traces_list` with the same `since` and filter, `order: oldest` and `limit: count` returns then, with `timed_out`.
The start, the changes while waiting and the limits are those of [`events_wait`](#waiting-for-events): without
`since` only the traces changed after the call start count, and it fails in a JSON-RPC batch.

A trace comes in parts: an SDK sends its spans in batches, each service of a distributed trace its own. A trace
counts when a change makes it match the filter; a change that leaves it short of the filter does not end the wait.
So the filter is the condition to wait for: `has_root: true` for the root of the service, a sign that the service is
done with the request; `spans` for the spans the agent needs; `min_spans`; `has_errors: true`. A check the filter
cannot express, as "three queries to MySQL", is the agent's: it waits on with the returned cursor and reads the trace
with `trace_get` and `format: spans` at each return.

```text
traces_list  {"limit": 0}                                          → cursor, before the code runs
traces_wait  {"since": cursor, "trace_id": id, "has_root": true}   → the trace once its root has arrived
trace_get    {"trace_id": id, "format": "spans"}                   → the spans to check
```

#### Reading a trace

`trace_get` reads one trace by its `trace_id`, in any case: of `traces_list`, or the `trace_id` of an event or a log
line. `project` narrows it to the part sent to that project; an empty one fails the call. No trace of the ID, or
none of the project, fails the call with a pointer to `traces_list`. `format` picks what it returns:

- `format: text`, the default, gives plain text. The header line holds the number of spans, the services, sources
  and projects, the `status` of the trace and the time of its last change. A Sentry span shows its op and
  description as its name, a kind read from its op (`http.server` is `SERVER`, `http.client` `CLIENT`,
  `queue.publish` `PRODUCER`, `queue.process` `CONSUMER`, others `INTERNAL`), its `data` as attributes and a failure
  status as `ERROR`. A text longer than `max_length` characters, 50 000 by default, is cut, and the text says so.
- The text lists the findings between the header line and the tree, the heaviest (the longest summed duration)
  first, and leaves the section out when there are none. A finding is a line with its rule, the span count, the
  summed duration, the transaction, the place in the code when the spans tell it and the ID of the first span,
  then the query with its values as `?`. The rule `n_plus_one` is a [repeated query](web-ui.md#repeated-queries-n1):

  ```text
  findings, the heaviest first:
  - n_plus_one: 6 spans, 12.00 ms in total, in transaction "POST /checkout", from /app/src/Checkout/PriceCalculator.php:31, first id:3a9d5f1b7c2e4801
    SELECT * FROM products WHERE id = ?
  ```

- `format: spans` gives the trace page of the web UI as an object in `structuredContent`, for code. The tool
  declares no `outputSchema`, as its text has none.

  | Field               | Meaning                                                                                                                                                                                                                                                                                                                                                                                                                                                |
  | ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
  | `trace_id`          | The ID of the trace                                                                                                                                                                                                                                                                                                                                                                                                                                    |
  | `duration_ms`       | Of the whole trace, as in its `traces_list` row                                                                                                                                                                                                                                                                                                                                                                                                        |
  | `transaction`       | The root transaction, null while none has arrived: `id`, `transaction_name`, `op`, `status`, `is_error`, `timestamp`, `end_timestamp`, `duration_ms` (of the root alone), `sources` (of the whole trace), `span_id`, `parent_span_id` (not null when it continues a remote call), `source`, `service_name`, `profile_uuid` (the `profiler` event of its Sentry profile, for `event_get`), `attributes`; `is_error` and `attributes` as a span has them |
  | `summary`           | `status`, `span_count`, `error_count`, `failed_spans`, `exceptions`, `error_logs`, as in `traces_list`                                                                                                                                                                                                                                                                                                                                                 |
  | `spans`             | The spans, flat, the earliest start first, those of an unknown start last; see below                                                                                                                                                                                                                                                                                                                                                                   |
  | `spans_omitted`     | Present past `max_spans`: `{"reason": "too_many", "count": <spans there were>, "limit": <max_spans>}`                                                                                                                                                                                                                                                                                                                                                  |
  | `n_plus_one`        | The groups of repeated queries: `transaction_id`, `query` (values as `?`), `count`, `total_ms`, `origin`, `span_ids`                                                                                                                                                                                                                                                                                                                                   |
  | `related_errors`    | The Sentry errors of the trace, the newest first: `uuid`, `span_id`, `exception_type`, `exception_value`, `frame`, `timestamp`                                                                                                                                                                                                                                                                                                                         |
  | `related_log_count` | The log lines of the trace of every source, Monolog records too: `logs_list` with the `trace_id` lists them                                                                                                                                                                                                                                                                                                                                            |

  A span has `span_id`, `parent_span_id` (build the tree by it), `op`, `description`, `status` as sent,
  `start_offset_ms` (from `transaction.timestamp`, else from the earliest known start; negative for a span that
  started before the root), `duration_ms`, `is_error`, `source`, `service_name`, `peer_type` and `peer_address`
  (what it called, as `db` and `mysql:3306`; null for a transaction) and `attributes` (null when none). Every
  transaction but the root is a span too, where a request entered another service, with `is_transaction: true` and
  its `transaction_id`; a span of the same ID wins. A span of the root's ID stays in `spans` as the root node and
  is the one `summary` counts, while `transaction` keeps the root transaction's own fields, so any of them,
  as `status`, `is_error` or `attributes`, may differ from that span's. An unknown start or end makes `start_offset_ms` or `duration_ms`
  null. `max_spans`, 300 by default and 2 000 at most, keeps the earliest spans; the summary, the repeated queries,
  the errors and the log count cover the whole trace all the same. `frame` of an error is its innermost frame of
  the application, else the innermost one: `file`, `line`, `function`, or null without a stack trace.
- `max_length` with `format: spans`, or `max_spans` with `format: text`, fails the call.

### Logs

`logs_list` reads the one log stream of the [Logs page](web-ui.md#logs-and-feed-filters), as the tool of the same
name in Buggregator Server 2.21 does: the Monolog records among the events, and the Sentry logs and OpenTelemetry
logs, which are not events, so `events_list` doesn't list them. The Sentry and OpenTelemetry logs are kept with the
traces, up to [`TRAP_TELEMETRY_MAX_LOGS`](web-ui.md#sentry-pages) of them, and clearing the Sentry pages of the web
UI drops them for the tool too.

| Tool        | Arguments                                                       | Result                                                                                                                                                                                         |
| ----------- | --------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `logs_list` | `since` (cursor), [log filter](#log-filter), `order`, `limit`   | `logs`: `source`, `id`, `level`, `level_name`, `body`, `channel`, `service_name`, `trace_id`, `span_id`, `timestamp`, `project`, `attributes` each; `total`; `cursor` to pass next; `has_more` |
| `logs_wait` | `since` (cursor), [log filter](#log-filter), `count`, `timeout` | As `logs_list`, and `timed_out`; see [Waiting for log lines](#waiting-for-log-lines)                                                                                                           |

- `logs_list` reads a stream as `events_list` does: it returns the lines added after `since`, the first added
  first, at most `limit` of them (50 by default, 200 at most), and a `cursor` starting with `l.`. One cursor covers
  both stores: the Monolog records and the Sentry and OpenTelemetry logs come in the order Trap got them. A cursor
  of `events_list` or `traces_list` fails the call; one of an earlier run of Trap lists all the lines.
- `limit: 0` returns no lines, only the `cursor` of the latest line, and takes no other argument.
- A Monolog record [updated in place](web-ui.md#events-updated-in-place) by its replace key is listed again after
  `since`, once, with the same `id` and its latest `body` and `level`. A record deleted as an event is gone from the
  stream, and so is a log pushed out by the limit.
- `order: newest` returns the latest `limit` matching lines by `timestamp`, newest first, the lines without one
  last; `has_more` tells that others were left out, and `cursor` still points at the latest line added, so the next
  call with it gets only the lines added after this one. To read further back, page with `order: oldest`, or narrow
  the call with `to`. A line that arrives late with an older `timestamp`, as from a batching OpenTelemetry exporter,
  still comes after the cursor: `since` follows the order the lines were added, not their time.
- `total` counts all the lines of the stream that match the filter, whatever `since`, `order` and `limit`; with
  `limit: 0`, all the lines of the stream.
- A call stops checking lines after 5 seconds, as a long `search` may take longer, as under the
  [time limit](#time-limit) of `events_list`: it returns `has_more: true`, a `cursor` that goes on from the first
  unchecked line with `order: oldest`, and `total` counts the matching lines checked so far.
- A line: `source` is `monolog`, `sentry` or `otel`. `level` is of one vocabulary for all three: `trace`, `debug`,
  `info`, `warn`, `error`, `fatal`; Monolog's `WARNING` is `warn`, `NOTICE` is `info`, and `CRITICAL`, `ALERT` and
  `EMERGENCY` are `fatal`. `level_name` keeps the level as it was sent. `id` of a Monolog line is the UUID of its
  event for `event_get`. `attributes` holds `context` and `extra` of a Monolog record, and the attributes of a
  Sentry or OpenTelemetry log as sent, Sentry's as `{"type", "value"}`.
- `timestamp` is the time the line was made, as of an event: Unix seconds, the microseconds as the fraction; a
  Monolog record has the time Trap received it. Passed back as `from` or `to`, it takes that line in. A line sent
  without a time, or with one before 1970 or after the year 9999, has a `timestamp` of null.
- Errors of one request: `{"trace_id": "5b8efff798038103d269b633813fc60c", "level": ["error", "fatal"]}`.
- Buggregator Server takes the period as `window` (`15m`, `1h`): here it is `from`, as `{"from": "15m"}`.

#### Log filter

A line must match all the arguments given. A condition that takes nothing, as an empty string, an empty list or a
list with an empty string, as `["sentry", ""]`, fails the call, and so does `regex: true` without `search`.

| Argument     | Matches                                                                                                              |
| ------------ | -------------------------------------------------------------------------------------------------------------------- |
| `source`     | `monolog`, `sentry`, `otel`: one, a list or a comma list, in any case; an unknown value fails the call               |
| `level`      | Levels of the vocabulary: one, a list or a comma list, in any case; an unknown value fails the call                  |
| `channel`    | The Monolog records of this channel                                                                                  |
| `service`    | The Sentry and OpenTelemetry logs of this service                                                                    |
| `trace_id`   | The lines of one request from every source, the ID in any case; `trace_get` reads its spans                          |
| `span_id`    | The lines of this span; Monolog records have none, so it leaves them out                                             |
| `project`    | One project or a list                                                                                                |
| `from`, `to` | The lines made in this span of time, in the forms of [the event filter](#filters); a line without a time is left out |
| `search`     | Words that must all occur, in the message or in a string or number value of `attributes`, not in a key               |
| `regex`      | `true` makes `search` a PCRE pattern without delimiters, matched in any case                                         |

- `channel` and `service` match the whole value as sent; the spaces at either end of the argument are dropped, so
  one of spaces only fails the call as empty. `trace_id` and `span_id` are matched as sent, spaces and all.
- A Monolog record has the trace ID of `extra.trace_id` or `context.trace_id`.
- `search` takes words in any order; case is ignored for Latin letters only; `"quoted text"` is one phrase.

#### Waiting for log lines

`logs_wait` waits until the lines added after `since` that match the [log filter](#log-filter) number `count` (1 by
default, 200 at most), or until `timeout` seconds pass (30 by default, 50 at most), and returns what `logs_list`
with the same `since` and filter, `order: oldest` and `limit: count` returns then, with `timed_out`. The start, the
changes while waiting and the limits are those of [`events_wait`](#waiting-for-events): without `since` only the
lines added after the call starts count, and it fails in a JSON-RPC batch.

- A line of any source counts: a Monolog record, a Sentry or an OpenTelemetry log.
- A Monolog record updated in place by its replace key counts once, at its latest change.
- A line gone before the wait returns, a record whose event is deleted or a log pushed out by the limit, is not
  listed and does not count.

```text
logs_list  {"limit": 0}                                                         → cursor, before the code runs
logs_wait  {"since": cursor, "trace_id": id, "level": ["error", "fatal"]}      → the errors of one request as they come
```

### Service map

`service_map_get` draws the [service map](web-ui.md#sentry-pages) of the stored traces: which services call which, and what they
call, as on the service map of the web UI, without its time buckets.

| Tool              | Arguments               | Result                                                                                                                                                              |
| ----------------- | ----------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `service_map_get` | `project`, `from`, `to` | `nodes`: `id`, `label`, `kind`, the counts each; `edges`: `source`, `target`, `op_type`, the counts, `trace_count`, `traces` each; `from_timestamp`, `to_timestamp` |

- A call is a span with a peer address. Its `target` is the service that served it, else the address called, always
  the address for a database, cache or queue. `kind` is `service` for a service, `external` for anything else
  called; `label` is the `id`, for a database, cache or queue with its kind before it, as `DB: pg`.
- The counts are `request_count`, `error_count`, `error_rate`, `rpm` (requests per minute of the period),
  `avg_duration_ms` and `p95_duration_ms`, milliseconds with a fraction. A service counts the requests it served,
  an edge or an external node the calls.
- `traces` of an edge holds three traces at most, the failed ones first, then the newest: `trace_id` for
  `trace_get`, `timestamp` of the earliest call, `duration_ms` of the longest, `is_error`.
- Without `from` and `to` the map covers the last hour. `from` and `to` take the times of [the event filter](#filters)
  and match the start of a call or of a request a service served; one of an unknown start is in no period.
  `from: 0` has no start: without `to`, every stored call, of an unknown start too, with `rpm` over the time the
  calls cover.
  `project` takes a string or a list.

### Links and codes of a mail

A confirmation link or a one-time code in a caught mail: `smtp_extract` gives every link and every code of one
`smtp` event.

| Tool           | Arguments              | Result                                                                                                              |
| -------------- | ---------------------- | ------------------------------------------------------------------------------------------------------------------- |
| `smtp_extract` | `uuid`, `code_pattern` | `uuid`, `subject`; `links`: `url`, `text` (of an HTML link that has one), `source` (`html` or `text`) each; `codes` |

- The links are the `href` of the HTML links, entities decoded, then the URLs written in the plain text, each URL
  once. A link in a comment, a style or a script is left out, and so is the punctuation that ends a sentence
  after a URL of the text.
- The codes are the matches of `code_pattern`, a PCRE pattern without delimiters, in the plain text, then in the
  text the HTML shows, each once; URLs, the title, styles, scripts and comments are left out. The default, also for an empty
  `code_pattern`, is `\b\d{4,8}\b`, 4 to 8 digits: it finds a year or a 4-digit price too, so narrow the pattern
  for such a mail.
- An unknown UUID, or an event that is not a mail, fails as `not_found`.

### User feedback

[Sentry user feedback](sentry.md#user-feedback) is not an event either: `events_list` doesn't list it, and
`events_wait` doesn't return for an envelope of only feedback. Read it with `list_feedback`.

| Tool            | Arguments                      | Result                                                                                                                               |
| --------------- | ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------ |
| `list_feedback` | `project`, `event_id`, `limit` | `feedback`: `project`, `event_id`, `error_uuid`, `name`, `email`, `message`, `url`, `source`, `received` each, newest first; `total` |

- `event_id` is the Sentry event ID of an error, with or without dashes: only the feedback on it. `error_uuid` is the
  UUID of that error for `event_get`, null when Trap no longer has it or the feedback is about no error.
- `limit` is 20 by default, 100 at most; `total` counts all the matching entries.

### Queue jobs

`list_queue_jobs` groups the `queue.process` attempts of the stored traces into the [queue jobs](sentry.md#queue-jobs)
of the Queues tab of the web UI: `traces_list` lists each attempt as a trace of its own, or one trace for them all
when the worker continues the trace of the request that queued the job.

| Tool              | Arguments                                                        | Result                                                                                                                                                                                                                              |
| ----------------- | ---------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `list_queue_jobs` | `project`, `id`, `queue`, `job`, `status`, `from`, `to`, `limit` | `jobs`: `id`, `message_id`, `job`, `queue`, `connection`, `system`, `project`, `status`, `failed`, `attempts`, `failed_attempts`, `duration_ms`, `latency_ms`, `started`, `finished`, `dispatched_by`, `attempt_list` each; `total` |

- Jobs come the latest finished first; `limit` is 20 by default, 100 at most; `total` counts all the matching jobs.
- `id` is the [job ID](sentry.md#queue-jobs) of a previous call: its project, consumer and message ID joined by `/`,
  as `default/6c54ce88-826c-45bc-94cd-52297cf7c63e`. `status` is `ok` or `failed` by the last
  attempt, or `retried` for a job run more than once. `from` and `to` take the times of [the event filter](#filters)
  and match the end of the last attempt.
- `latency_ms` is the time the message waited in the queue before the last attempt, in milliseconds whatever unit
  the SDK sent; `dispatched_by` is the `trace_id` and `name` of the transaction that queued the job, or null.
- `attempt_list` holds the latest 10 stored attempts, oldest first: `attempt` (its number), `status`, `failed`,
  `duration_ms`, `latency_ms`, `started`, `trace_id` for `trace_get`, and `errors`: the `uuid` for `event_get`,
  `type` and `value` of each [error of the attempt](sentry.md#queue-jobs).

### Cron jobs

The runs of [cron jobs](sentry.md#crons), Sentry Crons check-ins and ping URLs, are no events either:
`events_list` doesn't list them, and `events_wait` doesn't return for them. Read them with `list_crons`.

| Tool         | Arguments                                   | Result                                                                                                                                                                                                         |
| ------------ | ------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `list_crons` | `project`, `slug`, `attention`, `check_ins` | `monitors` by project and slug: `project`, `slug`, `source`, `schedule`, `timezone`, `checkin_margin`, `max_runtime`, `last_status`, `last_check_in`, `next_expected`, `total_check_ins`, `check_ins`; `total` |

- `schedule` reads `crontab 0 3 * * *` or `every 10 minutes`, null for a job without one; margin and max runtime
  are in minutes.
- `check_ins` are the newest runs of a job, 5 by default, 0 to 100: `id`, `status`, `started`, `finished`,
  `duration_ms`, `environment`, `trace_id`, `output` (the last 1 024 bytes of a ping body; the web UI shows up to
  10 KB) and `expected`, the slot of a row Trap wrote. A job sends `in_progress`, `ok` and `error`; Trap writes
  `timeout`, `missed` and `unknown`.
- `slug` takes the slug as the job sent it or as Trap keeps it: `Reports Send` finds `reports-send`.
- `attention: true` keeps the jobs whose last run failed, timed out or was missed.

### CSP reports

The browser [security reports](csp.md) are `csp` events, one per request of the browser, which may carry several
reports. The summary is the first report and its page, as `script-src-elem blocked https://cdn.example.com/x.js on
https://localhost:8080/checkout (+1 more)`. `event_get` gives a block per report: the title, then the report type,
the page, the directive, what was blocked, the disposition (`enforce`, blocked; `report`, Report-Only, not blocked),
the source file with its line and column, the code sample, the message and ID of a report of another type, the
failure, phase, status, elapsed time and server IP of a `network-error` report, the reason of a `crash`, the
policy and the user agent. A field of the report the browser left empty is left out.

- The CSP violations of the last 5 minutes: `{"type": "csp", "from": "5m", "where": {"report_type": "csp-violation"},
  "include": "text"}`.
- What a page has blocked: `{"type": "csp", "where": {"page": "*/checkout*", "disposition": "enforce"}}`.

### HTML pages

The [pages](html.md) a sender posts are `html` events. The summary is the title, else the start of the visible
text, and the size, as `Nightly report (1.20 KiB)`. `event_get` gives the title, the size in bytes and the markup,
cut to `max_length` as any text: `{"uuid": "<uuid>", "max_length": 200000}` reads a larger page whole. `search` looks
through the markup, so it finds a page by its text and by its tags and attributes too.

- The pages of a report: `{"type": "html", "where": {"title": "Nightly*"}, "include": "text"}`.

### Binary data

The [traffic no protocol takes](binary.md) is an `html` event too, as the web UI shows it: `kind` is `binary` for
it and `page` for a page. The summary is the title with the guessed format and the size, as
`Binary data: TLS ClientHello for api.example.com (517.00 B)`. `event_get` gives the size, the guessed format with
a hint, the entropy and a hexdump of the first 1024 bytes, not the markup of the viewer. The `format` field is the ID
of the guessed format, none when Trap has no guess. `event_get` with `format: payload` gives in `payload` the `title`, the `size`, the
guessed `format` with its `id`, `name` and `hint` (null without a guess), the `entropy` in bits per byte and the
number of first bytes it is of, `entropy_bytes`; all the bytes are its one [asset](#assets).

- What reached a port by mistake: `{"type": "html", "where": {"kind": "binary"}, "include": "text"}`.
- TLS clients on a plain port: `{"type": "html", "where": {"format": "tls"}}`.

`GET /api/binary/{id}` of the [HTTP API](http-api.md) gives all the bytes.

### Profiles

The [profiles](profiles.md) are `profiler` events. `event_get` gives one as the console prints it; these tools let
an agent dig into it without reading the whole call graph.

| Tool                 | Arguments                                              | Result                                                                                                        |
| -------------------- | ------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------- |
| `profile_summary`    | `id`                                                   | `format`, `metrics`, `not_measured`, `peaks`, `functions`, `edges`, the `top` 10 functions and the `hot_path` |
| `profile_top`        | `id`, `metric`, `sort`, `filter`, `limit`              | `functions`: `function`, `calls`, `inclusive`, `exclusive` and their percentages each; `matched`, `has_more`  |
| `profile_calls`      | `id`, `function`, `metric`, `depth`, `limit`           | The function's row, its `callers` and `callees` with the calls and costs between them                         |
| `profile_call_graph` | `id`, `metric`, `threshold`, `max_depth`, `max_length` | The call tree as plain text, only the calls of at least `threshold` percent                                   |

The metrics are the ones the console shows; a profiler that doesn't measure one leaves it out, and a tool asked
for it fails with the metrics the profile has:

| Metric | Measures                           | Formats                                                                                                                                                 |
| ------ | ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `wt`   | Wall time, µs                      | XHProf, Xdebug, SPX, the Blackfire probe, pprof and Speedscope of a CPU or time profile; phpspy with `period` or `-d t`, collapsed stacks with `period` |
| `cpu`  | CPU time, µs                       | XHProf and SPX when enabled, the Blackfire probe, pprof of a CPU profile, Speedscope with the CPU clock, collapsed stacks with `clock=cpu` and `period` |
| `mu`   | Memory, bytes                      | XHProf and SPX when enabled, Xdebug, the Blackfire probe, pprof and Speedscope of a memory profile                                                      |
| `pmu`  | Peak memory, bytes                 | XHProf when enabled, the Blackfire probe                                                                                                                |
| `ct`   | Calls, or samples of a sampled one | All; `count_type` of `profile_summary` tells what it counts                                                                                             |

- Without `metric` the tools take the first the profile has of `wt`, `cpu`, `mu`, `ct`, as the console ranks by.
- A function's values are summed over all its calls. `inclusive` takes the callees in, `exclusive` is the function
  itself. The percentages are of the `peaks`, the largest values of one caller and callee pair as the console shows
  them: the root's wall time, CPU time and memory. A profile without `main()` gets a root that sums the times of
  its calls and takes the most memory of them, and its `peaks` are the root's values. With several roots, of the call
  graph or of a recorded call tree, the peak is the sum of the roots when larger. A percentage is at most 100, even
  when the sum over the callers passes the peak. `ct` has no percentages: its peak is the most calls or samples of
  one pair, while a function sums the calls from all its callers. XHProf's `mu` is the memory a call allocated less
  what it freed: a negative value is shown as zero, and an `exclusive` one as at most the `inclusive` one.
- `profile_top` ranks by the `exclusive` value (`sort: inclusive` for the other), 20 functions by default and 200
  at most. `filter` keeps the functions whose names contain the text in any case; with `*`, it matches the whole
  name: `App\*` keeps the application code.
- `profile_calls` takes the exact name, as `profile_top` gives it; an unknown name fails with the close ones.
  A caller row tells how much the function cost in the calls from that caller, a callee row how much the callee
  cost in the calls from the function. The `exclusive` value of a function called from several places is split
  by their shares of its `inclusive` one. `depth` (1 to 3) adds the callers of the callers and the callees of the
  callees, each with `via`: past the first level the values are of all the calls between the two functions.
- The hot path follows the heaviest call from the root down to a leaf; a path longer than 30 calls keeps its first
  5 and last 25, and `depth` tells where each one is.
- `profile_call_graph` shows calls of at least 1 percent by default, 30 levels deep, and cuts a text longer than
  `max_length` characters, 20 000 by default and 200 000 at most. The smaller calls of a caller are summed in one
  line; the roots are shown whatever their share. XHProf sums the calls by caller and callee, so its tree is
  unfolded from the call graph: a function called from several places has its callees split by their shares, and
  the text says so; a tree that would unfold into too many calls is cut, and the text says so: it keeps the calls
  in the order they were made up to a limit and may leave out later ones, heavy ones too. The hot path of
  `profile_summary` and the callers and callees of `profile_calls` work on the call graph, so they show the
  heaviest calls of such a profile too.
- The functions of the 4 profiles asked about last are kept: summing those of a large profile takes a moment, and
  Trap catches events and answers other calls meanwhile.

The agent profiles a slow request and finds what makes it slow:

1. `events_list` with `{"limit": 0}` → the `cursor`; the agent sends the request with XHProf on.
2. `events_wait` with `{"since": "e.5f3a9c1e:12", "type": "profiler"}` → the profile event, `"uuid": "9d0e..."`.
3. `profile_summary` with `{"id": "9d0e..."}` → wall time `"peaks": {"wt": 45310, ...}`, the top functions and the
   hot path, ending in `App\Repository\OrderRepository::findAll`.
4. `profile_top` with `{"id": "9d0e...", "metric": "wt", "filter": "App\\*"}` → the application functions by their
   own wall time:

   ```json
   {
       "metric": "wt",
       "unit": "microseconds",
       "peak": 45310,
       "sort": "exclusive",
       "matched": 41,
       "functions": [
           {
               "function": "App\\Repository\\OrderRepository::hydrate",
               "calls": 1200,
               "inclusive": 18200,
               "inclusive_percent": 40.168,
               "exclusive": 15400,
               "exclusive_percent": 33.988
           }
       ],
       "has_more": true
   }
   ```

5. `profile_calls` with `{"id": "9d0e...", "function": "App\\Repository\\OrderRepository::hydrate"}` → it is
   called 1 200 times from `OrderRepository::findAll`, once per row: the agent batches the hydration.

### Xdebug traces

The [Xdebug traces](xdebug-traces.md) are `xdebug-trace` events: list them with `events_list` and `type:
xdebug-trace`. These tools read the call tree from the trace file. Times are seconds, memory bytes.

| Tool                   | Arguments                                  | Result                                                                                                       |
| ---------------------- | ------------------------------------------ | ------------------------------------------------------------------------------------------------------------ |
| `xdebug_trace_summary` | `uuid`                                     | `name`, `url`, `size` and the `summary`: totals, the `top` 20 functions by self time, the 20 `slowest` calls |
| `xdebug_trace_calls`   | `uuid`, `parent`, `from`, `query`, `limit` | `nodes`: one level of the call tree, or the calls matching `query` with their `path`; `next`; `truncated`    |
| `xdebug_trace_call`    | `uuid`, `offset`                           | `call`: one call with its arguments and return value; its first 50 `callees`; `from` for the rest            |

- A call is known by its `offset` in the trace. Without `parent`, `xdebug_trace_calls` lists the top-level calls;
  with it, the direct callees of that call. A non-null `next` means more: call again with `from` set to it.
- `query` matches the function name or the file, case-insensitively; each match has `path`, its callers from the top.
- `limit` is 50 by default and 200 at most. Arguments and return values are cut to 512 bytes.
- A trace pushed out by newer ones (`TRAP_XDEBUG_TRACE_KEEP`) has no file any more: the tools say so.

### Xdebug debugger

With [`--xdebug`](xdebug.md), these tools read and drive the step-debugging sessions; without it they fail and say
how to turn it on. Each call on a session goes to its agent log, which the Xdebug page of the UI shows with the
name the MCP client gave in `initialize`.

| Tool                 | Arguments                                                | Result                                                                                                 |
| -------------------- | -------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ |
| `xdebug_sessions`    | `live_only`                                              | `sessions`: `id`, `state`, `driver`, the request or command, where it is paused, `exception`; settings |
| `xdebug_wait`        | `timeout`                                                | The first paused session, with its `exception`, or `timed_out`                                         |
| `xdebug_location`    | `session_id`, `context_lines`                            | `file`, `line`, the function, the source around the line, `exception`                                  |
| `xdebug_stack`       | `session_id`, `limit`                                    | `frames`: `level`, `where`, `file`, `line`; `total`; `hint` when frames are left out                   |
| `xdebug_variables`   | `session_id`, `name`, `frame`, `context`, `page`         | The variables of a frame, or the value of `name` with its children                                     |
| `xdebug_eval`        | `session_id`, `expression`                               | The value; only with `TRAP_XDEBUG_ALLOW_EVAL`                                                          |
| `xdebug_continue`    | `session_id`, `command`, `wait`                          | `step_into`, `step_over`, `step_out`, `run`, `stop` or `detach`, then the next pause                   |
| `xdebug_breakpoints` | `action`, `file`, `line`, `condition`, `exception`, `id` | The saved breakpoints with their `sessions`; `action: set` or `remove` changes them                    |

- Without `session_id`, the tools take the only paused session.
- `exception` is there when the session is paused at an exception breakpoint: its `class` and `message`, and the
  `code` when Xdebug sends one.
- `xdebug_continue` returns `state` and `paused`, and of the pause `file`, `line`, the function as `where`, the code
  of the line as `source_line`, `exception`, and after `step_out` the `return_value` of the function left, named
  in `returned_from`. Xdebug keeps that function on top of the stack, at its own line, until the next step:
  `where` is the function of the paused line, the caller, and `xdebug_location` says the same. A session that ended
  while it waited has `state: stopped` and its `closed_reason`, `finished` when the script ran to its end. `stop` and
  `detach` return at once, before the session closes; `xdebug_sessions` then gives the `closed_reason`, `stopped`
  for a script that `stop` ended before its end.
- `xdebug_location` returns the file, line and function without `source`, and a `source_unavailable` note, when
  neither Xdebug nor Trap can read the source.
- `xdebug_stack` returns the first `limit` frames, 20 by default; `limit: 0` returns all.
- `xdebug_eval` evaluates in the current frame (level 0): Xdebug's eval takes no stack depth, so the variables of
  other frames are read with `xdebug_variables` and `frame`. Xdebug runs the code as `return <code>;`, so a
  trailing `;` or `//` comment is fine and `1; 2` gives `1`. During the eval an error handler of Trap sits on top
  of the script's one: an error of the eval code, as the warning of an undefined variable, fails the call with
  its level (`PHP Warning`, `PHP Notice`, `PHP Error`), and neither the output of the script, its error handler
  nor its `error_get_last()` sees it. Deprecations of the eval code are dropped. `@` has no effect in an eval:
  write `$x ?? null` or `isset($x)` for a value that may be missing. An error raised in a file of the script, as
  by a function the expression calls, goes on to the script's handler with all its arguments, whatever error
  types that handler was set for: PHP doesn't tell them. When the eval times out, Trap still takes its handler
  off: Xdebug runs that command after the expression.
- `xdebug_breakpoints` lists each saved breakpoint with `sessions`: for each live session Trap drives and the last
  closed one, `session_state`, the `state` of the breakpoint there, the `resolved_line` Xdebug stops at and the
  `hit_count`. A `condition` that fails, as on an undefined constant, counts as false: the breakpoint never fires.
- `xdebug_continue` and changing breakpoints work on the sessions Trap drives (`driver: here`); an IDE steps its own.
  `TRAP_XDEBUG_ALLOW_CONTROL=0` turns them off for agents.
- A usual run: `xdebug_breakpoints` with `{"action": "set", "file": "/app/src/Checkout.php", "line": 42}`, start
  the request, `xdebug_wait`, then `xdebug_location`, `xdebug_variables` and `xdebug_continue`.

### Example

The agent remembers where the buffer is, runs the code, and reads what the code sent:

1. `events_list` with `{"limit": 0}` → `{"events": [], "cursor": "e.5f3a9c1e:12", "has_more": false}`
2. The agent runs the tests or sends a request to the application.
3. `events_list` with `{"since": "e.5f3a9c1e:12"}` → only the new events:

   ```json
   {
       "events": [
           {
               "uuid": "0b9e4a1c-...",
               "type": "var-dump",
               "project": "default",
               "timestamp": 1794823842.033412,
               "is_pinned": false,
               "summary": "array:2 [ \"hello\" => \"world\" \"n\" => 42 ]",
               "fields": {"value_type": "array", "file": "src/Checkout.php"}
           }
       ],
       "cursor": "e.5f3a9c1e:13",
       "has_more": false
   }
   ```

4. `event_get` with `{"uuid": "0b9e4a1c-..."}` → the full dump:

   ```text
   var-dump event 0b9e4a1c-... at 2026-11-16T10:10:42.033+00:00, project default
   array:2 [ "hello" => "world" "n" => 42 ]

   DUMP

      Time: 2026-11-16 10:10:42
      File: src/Checkout.php:42

   array:2 [
     "hello" => "world"
     "n" => 42
   ]
   ```

### Renamed tools

The event and trace tools took the names of the [MCP contract](../spec/mcp/README.md) Trap shares with Buggregator
Server. The old names still answer for a while, unlisted, and a release may change or remove them:

| Old name          | New name       | Arguments of the new one                                        |
| ----------------- | -------------- | --------------------------------------------------------------- |
| `list_events`     | `events_list`  | the same                                                        |
| `wait_for_events` | `events_wait`  | the same                                                        |
| `get_event`       | `event_get`    | `uuid` for `id`; no `format`, the text only                     |
| `delete_event`    | `event_delete` | `uuid` for `id`, `uuids` for `ids`                              |
| `clear_events`    | `events_clear` | the same                                                        |
| `pin_event`       | `event_pin`    | `uuid` for `id`                                                 |
| `list_traces`     | `traces_list`  | `has_errors` for `errors_only`, and more: see [Traces](#traces) |
| `get_trace`       | `trace_get`    | `trace_id` for `id`                                             |

- `tools/list` lists the new names only, so an agent sees only them.
- A call of an old name takes the old arguments and returns the old output: events with `id`, the ISO 8601 `time`,
  and `sticky: true` and `pinned: true` only when true; `{id, pinned}` of a pin.
- `list_traces` takes only its arguments of before: `since`, `limit`, `project`, `source`, `errors_only`, `from`,
  `to`, `service`, `name`, `min_duration_ms`, `search` and `regex`, in the forms of `traces_list`. `errors_only`
  keeps the traces with a failed span or transaction, not those with only a Sentry error or an error log line. Its
  rows are those of before: `id`, `name`, `service` (of the root), `services`, `sources`, `projects`, `spans`,
  `duration_ms`, `error` (a failed span or transaction), `findings` and `updated` as ISO 8601. It shares the cursor
  of `traces_list`, so it lists a trace again when only its counts change.
- `get_trace` takes `id` and `max_length` only, and returns the text.
- Its result carries `_meta: {"buggregator.dev/deprecated": "renamed to <new name>"}`.
- Trap logs a warning on the first call of each old name in a run, with the new name.

## Port

The MCP port is `8000` by default. Change it with `--mcp=<port>`, `TRAP_MCP_PORT` or
[`trap.xml`](configuration.md#trapxml); the environment variable wins.

| Setting | Variable        | `trap.xml`        | Default     |
| ------- | --------------- | ----------------- | ----------- |
| Port    | `TRAP_MCP_PORT` | `/trap/mcp/@port` | `8000`      |
| Host    | `TRAP_MCP_HOST` | `/trap/mcp/@host` | `127.0.0.1` |

- When the MCP port is one of the TCP ports (`8000` is), the server shares it with the rest of the traffic,
  and the port listens on `TRAP_TCP_HOST`.
- Otherwise the server gets a port of its own, which listens on `TRAP_MCP_HOST`.

The [web UI](web-ui.md) and the MCP server can share a port: `vendor/bin/trap --ui --mcp` serves both on `8000`.
On a port of their own, the one without a host set takes the host of the other; two different hosts fail the startup.

## Security

The tools read everything Trap has caught, mails and request bodies with their secrets too, and delete events.

- By default the server listens on `127.0.0.1`, so only the local machine reaches it.
- A request with an `Origin` header of any host but `localhost`, `127.0.0.1` or `[::1]` gets `403`, so a web page
  can't reach the server through DNS rebinding.
- A `POST` without `Content-Type: application/json` (any case, with parameters such as `charset`) gets `415`. A web
  page on another local port, such as a dev server on `localhost:5173`, can send `text/plain` or a form without
  asking the browser first, and so could call the tools; `application/json` makes the browser ask (a CORS
  preflight), which Trap never allows. MCP clients send `application/json` anyway.
- To reach Trap from a Docker container, WSL or another machine, the port has to listen on another host:
  `TRAP_MCP_HOST=0.0.0.0`, or `TRAP_TCP_HOST=0.0.0.0` when the MCP port is a TCP one (see [Port](#port)).
  Then set a token too: anyone who reaches the port can call the tools otherwise. At startup Trap warns when the
  server listens on a host other than a loopback one (`127.0.0.0/8`, `::1` and `::ffff:127.0.0.0/104`,
  `localhost`) without a token.
- The token guards `/mcp` only. The [HTTP API](http-api.md#port), on every port unless kept to one, and the
  [web UI](web-ui.md) with its WebSocket ask for none and show the same events: on a host beyond the loopback,
  anyone who reaches such a port reads them there. Trap warns of both at startup too, token or not. Keep the API on
  a loopback port of its own (`--api=8001`), and the UI there too (`TRAP_UI_PORT`, `TRAP_UI_HOST`) or off.

| Setting | Variable         | `trap.xml`         | Default |
| ------- | ---------------- | ------------------ | ------- |
| Token   | `TRAP_MCP_TOKEN` | `/trap/mcp/@token` | none    |

There is no CLI option for it, as the command line shows in the process list. With a token set, every request
to `/mcp` must carry it:

```http
Authorization: Bearer <token>
```

```bash
export TRAP_MCP_TOKEN="$(openssl rand -hex 32)"
TRAP_MCP_HOST=0.0.0.0 vendor/bin/trap --mcp=8001 --api=8000

claude mcp add --transport http trap http://192.168.1.10:8001/mcp --header "Authorization: Bearer $TRAP_MCP_TOKEN"
```

Other clients take the header in their server settings, as `"headers": {"Authorization": "Bearer ..."}`.

- A request without the token or with another scheme gets `401` with `WWW-Authenticate: Bearer` and no JSON-RPC
  body; one with a wrong token gets `WWW-Authenticate: Bearer error="invalid_token"`. The `Bearer` scheme is matched
  in any case. This check goes first: a request without the token gets `401` for a foreign `Origin`, `GET`, another
  `Content-Type` or a broken body too, so it learns nothing of the server. With the token, the `Origin` check and the
  others follow.
- There is no OAuth: the server publishes no authorization metadata for a client to discover, and the token is set
  by hand on both sides.
- The path is matched loosely: `//mcp`, `/MCP` and `/mcp/` are `/mcp` too.
- Any other HTTP/1.x request of a standard method (`GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `HEAD`, `OPTIONS`,
  `TRACE`, `CONNECT`) to a Trap HTTP port, traffic ports included, that carries the token in a header name or value
  (whatever the header or scheme) or in the path or query (raw or percent-encoded) is never caught: it gets `404`
  (or `400` if its target or headers can't be parsed) before any module sees it, unless the [HTTP API](http-api.md)
  answers it, or the [web UI](web-ui.md) (its pages, its WebSocket) on a port it shares. So a mistyped URL or port never has
  the token dumped to the console, the UI, the files or the MCP tools. This holds with the MCP server off too, as
  long as a token is set. The first such request of a run is logged as a warning with its method and path, a part
  that holds the token left out, the next ones only with `-vv`.
- The token is matched as a plain substring, so pick a long random one: with a short or common token, ordinary
  requests that happen to contain it are answered `404` too. Trap warns at startup about a token shorter than
  16 characters.
- Other streams on a traffic port, such as an HTTP/2 connection, a lower-case or another method, are not read
  as HTTP: they are printed raw to the console, and written by the `file-body` sender, token included.
- The request body is not searched: a token sent in a body is caught with the request as any other data.
- An empty `TRAP_MCP_TOKEN` asks for no token, even when `trap.xml` sets one: the environment variable wins.
- Over plain HTTP the token is sent in plain text: on a network you don't trust, connect over [HTTPS](tls.md) or an
  SSH tunnel.

## Notes

- The server is stateless and answers with JSON only: it does not open SSE streams, and `GET /mcp` gets `405`.
- Protocol versions `2025-11-25`, `2025-06-18` and `2025-03-26` are supported.
