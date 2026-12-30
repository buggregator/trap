# HTTP API

The [web UI](web-ui.md) reads Trap over an HTTP API, and so can a test or a CI script: `curl` or any HTTP client.
It answers on every port Trap takes HTTP on, `8000` among them, with the guard of the UI and without a token: see
[Port](#port).

It follows the API of [Buggregator Server](https://github.com/buggregator/server): the same routes take the same
parameters. Trap adds what this page marks as its own; Buggregator Server ignores those.

## Port

The API answers on every port Trap takes HTTP on: the TCP ports (`1025`, `4318`, `8000`, `9912` and `9913` by
default), the port of the [web UI](web-ui.md) and that of the [MCP server](mcp.md), with the UI or without it.
`--api=<port>` of [`run`](cli.md#run), `TRAP_API_PORT` or `/trap/api/@port` of [`trap.xml`](configuration.md#trapxml)
keeps it to that one port; the UI port has it either way. An empty `TRAP_API_PORT` is every port, whatever
`--api` says, and so is an empty `--api=`, whatever `trap.xml` says. A port that is none of the TCP ports serves only the API
then and listens on `TRAP_API_HOST`, `127.0.0.1` by default.

- A request to a route of the API is no [HTTP dump](http-dump.md): the API answers it. Any other request stays a
  dump, an unknown path under `/api/` too. Keep the API to a port of its own when the application sends to its paths.
- Trap keeps the events for the API in memory in every run: the last 200 by default, `/trap/events/@maxEvents`.
- The API asks for no token, the [MCP token](mcp.md#security) included, and answers only clients that send no
  `Origin` header and the pages of the UI: see [who can call it](web-ui.md#port). On a host beyond the loopback, as
  with `TRAP_TCP_HOST=0.0.0.0`, anyone who reaches a port reads and deletes the caught events and drives the [Xdebug debugger](xdebug.md) when it
  runs: keep the API on a
  loopback port of its own, as `--api=8001`. Trap warns at startup when the API listens on a host other than a
  loopback one.

## Version and errors

`GET /api/settings` gives Trap's own `api.version`, the version of this contract: `"1"`. A client checks it before
it reads Trap; Buggregator Server leaves it out.

An error answers `{"message": "...", "code": 400}`, as Buggregator Server does, with Trap's own `kind` beside them:
code branches on the kind, never on the message. The kinds bear the names of the kinds of a failed MCP tool call,
those that apply here, and `timeout`, the HTTP API's own:

| Kind               | Case                                                                                                                                                                                                                     |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `invalid_argument` | `400`: a parameter it does not take, of no value, of the wrong type or given twice                                                                                                                                       |
| `limit_exceeded`   | A `400` of a regular expression that hit a PCRE limit, of `match` or of `search` with `regex=true`: try a simpler one. The `409` of [the assert](#asserting-no-errors): the failures of the period were too many to keep |
| `not_found`        | `404`: no event, trace or other item of the ID, or a route of the UI that Trap has not                                                                                                                                   |
| `timeout`          | `408`: a wait that ran out; its answer holds what came                                                                                                                                                                   |
| `internal`         | Anything else, as the `500` of a failure of Trap                                                                                                                                                                         |

A kind it does not know is `internal` to a client: the list grows within a contract version. A `500` over HTTP keeps
its old `error` field with the message too. The answer of a failed assert with `fail_status` is no
error: it holds `ok`, not `kind`. A few routes of the web UI answer errors of their own shape, with `error` and no `message`, and without a kind: the Xdebug debugger and the Xdebug trace pages, the
locks of Ray and the `403` of a page of another origin. A path under `/api/` that no route takes, or a method a route
does not take, answers a page of the UI a `404` of `not_found`, but another client an empty `404`, and on a port the
[HTTP dumps](http-dump.md) share it is stored as one: check `api.version` first.

## Cursors

A test takes a cursor before the code under test runs and passes it as `since` to read only what came after:

```bash
CURSOR=$(curl -s localhost:8000/api/events/cursor | jq -r .cursor)
./run-the-scenario.sh
curl -s "localhost:8000/api/events?type=smtp&since=$CURSOR" | jq '.data[].uuid'
```

`GET /api/events/cursor` answers `{"cursor": "...", "timestamp": 1798192800.123456}`: the cursor of now and its time
in Unix seconds, as Buggregator Server answers. Treat the cursor as an opaque string: unlike Buggregator Server's,
Trap's one is not an RFC 3339 time, so read the time from `timestamp`. It holds both the time and the place in Trap's
stores, as `2026-12-25T10:00:00.123456Z~1a2b3c4d.12.3.40`:

- from the same Trap process, the place decides: exact, whatever the clocks, nothing lost or counted twice;
- from another process, as after a restart of Trap, the time decides: whatever Trap stored at the time or later.

`since` also takes a plain time, as Buggregator Server's cursor is: RFC 3339 (`2026-12-25T10:00:00.123456789Z`),
Unix seconds or Unix milliseconds; encode the `+` of an offset as `%2B`, or send the time in UTC with `Z`. It
compares the time Trap stored an item at, by Trap's clock: not a time the sender put in it, nor the start of the
request or the connection that brought it.

`since` answers `400` when it is empty, is no cursor or time, or is a time later than Trap's clock: read as absent, it
would let the test pass on the wrong events.

An item changed after the cursor is after it, by place and by time: a Ray event that got more payloads, an event
replaced by its replace key, a trace that got a span, a transaction, or a change of its errors: an exception or an
error log line with its trace ID came, was deleted on its own, or a record replaced by its replace key went into or
out of the error levels. An event is deleted on its own by `DELETE /api/event/{uuid}` or the `uuids` of
`DELETE /api/events`; that route with filters or without a body is a clear. A clear, or a limit that pushes an error
out, changes the counts of a trace, not its place.

## Lists

The lists of events, traces and log lines take `since`, Trap's own on all three, and answer the cursor of the moment
of the answer in `meta.cursor`. The lists are pages, the newest first: read every page with the same `since` until a
page is short, then pass the `meta.cursor` of the first page as `since` of the next round, to read only what came
since. Moving on after the first page would skip the older items of a longer page; an item that comes while you read
the pages shifts them, so an older one may come twice. `meta.has_more` of `/api/events` tells that the limit left out
more events, and that of `/api/logs` that pages follow.

To read the events as they come, none read twice, use Trap's own `order=oldest` instead of pages: it lists the
events changed after `since` in the order of their changes, the oldest change first, up to `limit`. When
`meta.has_more` is true, `meta.cursor` goes on right after the last event listed: pass it as `since` until
`has_more` is false. An event updated in place, as a Ray event that got more payloads, is listed again after its
change. An event deleted, or pushed out by the [`maxEvents`](configuration.md) limit, before you read it is never
listed. `order=oldest` with `offset` or `page` is `400`, and so is an `order` other than `newest` or `oldest`, or
given twice. The traces and log lines of its `meta.cursor` are of the moment of the answer: as `since` of
`/api/traces` or `/api/logs`, it takes what came after the answer.

```bash
curl -s "localhost:8000/api/events?order=oldest&limit=50&since=$CURSOR" | jq '.meta'
```

`/api/logs` takes Trap's own `order=oldest` the same way: the log lines added after `since` in the order Trap added
them, up to `limit` (100 by default; a `limit` out of 1–500 reads as 100). A Monolog record updated in place by
its replace key is listed again after its change; a line deleted, or pushed out of its store, before you read it is
never listed. Its `meta` is `{total, limit, cursor, has_more}`: `total` counts the matching lines after `since`, and
`meta.cursor` goes on right after the last line listed when `has_more` is true; its events and traces parts are of
the moment of the answer. `order=oldest` with `offset` or `page` is `400`, and so is an `order` other than `newest`
or `oldest`, or given twice.

- `GET /api/events`: the events, the newest first. Filters: `type`, `project`, the feed filters as `level=error` or
  `not.host=web-1` (see [Logs and feed filters](web-ui.md#logs-and-feed-filters)), `q`, the period as `window`
  (`1h`, `7d`, `all`) or `from` and `to` (Unix seconds, RFC 3339 or `2026-12-25`; either one turns `window` off),
  and the page as `limit` with `offset` or `page` (`offset` wins; without `limit` every page has all the events).
  Trap's own: a repeated `type` or `project` takes any of its values, and the conditions of
  [Event summary, fields and conditions](#event-summary-fields-and-conditions).
- `GET /api/event/{uuid}`: one event; `DELETE` deletes it, `POST` and `DELETE /api/event/{uuid}/pin` pin and unpin it.
  Trap's own text, object and asset bytes of an event: see [One event](#one-event).
- `DELETE /api/events`: deletes the events of a JSON body `{type, project, uuids, keep_pinned, until}`, all without one. See
  [Changing events](#changing-events) for Trap's own filters and answers.
- `GET /api/traces`: one row per trace, see [Sentry pages](web-ui.md#sentry-pages). `since` takes the traces that
  got a span, a transaction or a change of their errors (see [Cursors](#cursors)) after the cursor, while `from` and
  `to` filter by the start of the root transaction. Trap's own trace lists and reads of one trace as the MCP tools give
  them: see [Trace lists of the MCP tools](#trace-lists-of-the-mcp-tools) and [One trace](#one-trace).
- `GET /api/logs`: the Monolog records and the Sentry and OpenTelemetry logs in one stream, see
  [Logs and feed filters](web-ui.md#logs-and-feed-filters). Trap's own:
  - each line has `time`: when it was made, Unix seconds as a float, beside Buggregator Server's `timestamp` string;
    null when the line has no time, or one before 1970 or past the year 9999;
  - a repeated `project` takes any of its values;
  - `match`: a PCRE regular expression without delimiters, matched in any case in the texts `search` reads: the
    message and the string and number values of context, extra or the attributes. A pattern given twice, empty or
    not compiling, `match` with `search`, or a pattern that hits a PCRE limit on a line is `400`;
  - `order=oldest`, see above.

## Event summary, fields and conditions

Trap's own, as the [MCP tools](mcp.md) give them: each event of `GET /api/events`, `GET /api/event/{uuid}` and
`GET /api/events/wait` has

- `summary`: one line about the event, as `events_list` shows it;
- `fields`: the fields Trap filters the events of each type by, as `{"level": "ERROR", "channel": "app"}` of a Monolog
  record or the `subject`, `from`, `to`, `cc` and `bcc` of a mail; `{}` for an event of no fields.

`/api/events/preview`, the list of the feed, goes without them.

`GET /api/events` and `GET /api/events/wait` take these conditions:

- `where[field]=value`: the value of a field matches as a whole, in any case, with `*` for any characters, as
  `where[to]=*@example.com`; a field of a list, as the recipients of a mail, matches when any of its values does.
  A repeated `where` of one field takes any of its values, also written `where[field][]=value`; of several fields all
  of them. An event without the field
  does not match.
- `search`: words that all occur in the summary or the text of the event, as `event_get` shows it, in any order, as
  parts of words too, in any case of the Latin letters; `"quoted text"` is one phrase. Unlike `q`, which looks into
  some fields of the payload as Buggregator Server does, it reads what the event shows.
- `match`: a PCRE regular expression without delimiters, matched in any case in the summary or the text.

A `where` without a field in brackets, a field no event type has, an empty value, a search of no word, a pattern
that does not compile, both `search` and `match`, or either given twice is `400`; so is a pattern that hits a PCRE
limit on an event, as with nested quantifiers.

## Changing events

The answers of buggregator/server, `{code, status}`, with Trap's own fields:

- `POST` and `DELETE /api/event/{uuid}/pin`: `uuid`, the UUID the store keeps the event under, and `is_pinned`. The path
  may name the event by the UUID of an event that replaced it by its replace key, or a Sentry error by its
  `event_id`. An event that is not there is `404`.
- `DELETE /api/event/{uuid}`: `deleted`, `1`, or `0` for an event that was not there, as buggregator/server answers
  `200` then too.
- `DELETE /api/events`: `removed`, the number of deleted events, and `kept_pinned`, the matching pinned events that
  `keep_pinned: true` kept; `keep_pinned` keeps them with `uuids` too. Over HTTP, its query takes Trap's own filters,
  the ones of `GET /api/events`: `type` and `project` (repeated for any), the feed filters (with `not.`), `q`,
  `window` (`all` or a period of more than zero) or `from` and `to`, `where`, `search`, `match` and `since`, as
  `DELETE /api/events?where[level]=error&since=<cursor>`; the body then narrows them by its `type` and `project`.
  `until` of the body keeps the events Trap stored or changed after it, listed ones too: Unix seconds by Trap's clock,
  as the `timestamp` of `/api/events/cursor` the UI sends when its «Undo» ends, or a cursor or a time `since` takes.
  `DELETE /api/sentry/all`, which the UI calls when it clears all the events, takes `until` in its query and keeps
  the Sentry errors, traces, logs, metrics, feedback and cron runs that came or changed after it.
  A delete refuses with `400` and deletes nothing, as read as absent any of these would widen it:
  - a page or an order (`limit`, `offset`, `page`, `order`), a parameter it does not know, `not.` before one that is
    no feed filter, an empty value or one that is not UTF-8, a `tag` that is no `name:value`;
  - `q`, `window`, `from`, `to` or `since` given twice, or a value of them it can't read, as a `q` of no word;
    a `window` other than `all` with `from` or `to`, which a list takes over it;
  - `uuids` with filters of the query; a field of the body other than these five, or of another type, as an `until`
    of null, zero or no time. With `uuids`,
    the `type` and `project` of the body are not read, as buggregator/server does; `keep_pinned` goes in the body.
    An empty or null `type` or `project` of the body is any, as buggregator/server reads it.

  The WebSocket of the UI takes the five fields in its data or in the query of its path, and no filter of Trap's own
  query. On any route of the WebSocket a name the route does not take is `400` and changes nothing, and so is a field
  given empty or twice in the query, or in both the query and the data; the `token` the UI adds to every call is ignored, and so is its
  `project` where the route reads no project.

## One event

Trap's own, as the MCP tool `event_get` gives them; an event replaced by its replace key is read by the UUID of the
event that replaced it too:

- `GET /api/event/{uuid}/text`: the event as text to read, `text/plain`: a header line with its type, UUID, time,
  project and state, its summary, then the dumped value, the log record with its context, the exception with its
  stack trace, the mail with its headers and body, the HTTP request or the profile. `max_length` (100 or more,
  50 000 by default) cuts a longer text with a notice.
- `GET /api/event/{uuid}/payload`: the event as an object for code, as `event_get` with `format: payload`: `uuid`,
  `type`, `project`, `timestamp`, `is_pinned`, `is_sticky` and `replace_key` when set, `summary`, `fields` when the
  event has some, the `payload` the web UI gets (a binary event gives its title, size, guessed format and entropy
  instead of its bytes), left out as `payload_omitted: {reason, size, limit}` past 1 MiB of JSON, and `assets`: the
  attachments, uploaded files and raw bytes as `{uri, name, mime_type, size}`, when it has some. The links of the
  payload to its assets are their `uri`s too.
- `GET /api/event/{uuid}/assets/{asset}`: the bytes of an asset, the `uri` of `assets`, for every event type. It comes
  as a download that runs nothing in the origin of the UI.

An event or an asset that is not there is `404`; a `max_length` that is no whole number from 100 of at most 18 digits
is `400`.

## Waiting for events

`GET /api/events/wait` holds the request until the events come, as Buggregator Server does, so a test needs no sleep
or retry loop:

```bash
CURSOR=$(curl -s localhost:8000/api/events/cursor | jq -r .cursor)
./run-the-scenario.sh
curl -sf "localhost:8000/api/events/wait?type=smtp&since=$CURSOR&timeout=20s" | jq -r .payload.subject
```

- `type`: an event type, or `*` for any; required. Trap's own: a repeated one takes any of its values.
- `since`: a cursor or a time, as above. Without it, a stored event matches at once.
- `project`, the feed filters as `level=error`, `not.channel=doctrine` or `tag=release:1.2` (a tag as `name:value`),
  `q`, and Trap's own `where`, `search` and `match`: as on `/api/events`.
- Trap's own `from` and `to`: the time the events were caught at, Unix seconds or RFC 3339, as on `/api/events`; one
  given twice or that is no time is `400` here.
- `count`: how many matching events to wait for, 1 to 100. Without it the answer is the event itself, with it
  `{"data": [...]}`: the newest `count` matching events, the first stored first.
- `order=oldest`, Trap's own: the first `count` events changed after `since` instead, in the order of their changes,
  and the answer is always `{"data": [...], "meta": {"cursor": "...", "has_more": false}}`. With `has_more` true,
  more matching events came than `count`, and `meta.cursor` goes on right after the last event of `data`; else it is
  the cursor of the answer. Pass it as `since` of the next wait or list to miss nothing. Its `408` carries the events
  that came, with `data` and `meta` beside `message`, `code` and `kind`.
- `timeout`: `15s` by default, at most `60s`, as `500ms`, `20s`, `1m` or plain seconds: one unit, not `1m30s`.
  On it the answer is `408` with how many matching events came (with `order=oldest`, also `data` and `meta`):
  `{"message": "timeout: 1 of 2 matching events after 20s", "code": 408, "kind": "timeout"}`.

A parameter it does not know, an empty one (`since=$CURSOR` with the variable unset) or one not in UTF-8 is `400`:
read as absent, either would widen the wait, and the test could pass on the wrong event.

## Waiting for traces and log lines

Trap's own `GET /api/traces/wait` and `GET /api/logs/wait` wait the same way for what `/api/traces` and `/api/logs`
list; Buggregator Server has no such endpoints.

```bash
curl -sf "localhost:8000/api/traces/wait?name=checkout&since=$CURSOR" | jq -r .trace_id
curl -sf "localhost:8000/api/logs/wait?level=error&count=2&since=$CURSOR" | jq -r '.data[].body'
```

- They take the filters of their list, without its page and sort: `project`, `window` or `from` and `to`, `source`,
  `service`, `name`, `min_duration`, `has_errors` for traces; `project`, `window` or `from` and `to`, `source`,
  `level`, `channel`, `service`, `trace_id`, `span_id`, `search` for log lines, and Trap's own `match` and repeated
  `project` of `/api/logs`.
- `since`, `count` and `timeout` as for events. The answer is a row of the list, or `{"data": [...]}` with `count`.
- A trace matches when it got a span, a transaction or a change of its errors (see [Cursors](#cursors)) after
  `since`; `count` takes the newest by that change. Log lines are taken by their time, the newest `count` of them;
  both answers list the oldest first.
- `GET /api/logs/wait?order=oldest` waits for the first `count` lines added after `since` instead, in the order Trap
  added them, and answers `{"data": [...], "meta": {"cursor": "...", "has_more": false}}` as `order=oldest` of
  `/api/events/wait` does, its `408` with the lines that came.
- On the timeout the answer is `408`, as `timeout: 0 of 2 matching traces after 15s` or `... log lines ...`.
- A parameter it does not know, an empty one, one given twice (but a `project` of log lines), a period no bound
  reads (`window=24hours`, `to=soon`), `window` with `from` or `to`, or a `source`, `level` or `search` of no value
  (`level=,`) is `400`: the lists read such a parameter as absent, a wait would widen.

## Trace lists of the MCP tools

`GET /api/traces` keeps the parameters of Buggregator Server, and some of them mean other things than the arguments of
the MCP tool [`traces_list`](mcp.md#traces): its `name` is a part of the root's name, `from` and `to` bound the
root's start, `service` is a whole name, `min_duration` the root's duration, and it lists only traces with a root
transaction. Trap's own `GET /api/traces/find` and `GET /api/traces/find/wait` take the arguments of `traces_list`
and `traces_wait` instead, by the same names and meaning, and answer their rows, traces without a root included.

```bash
curl -sf "localhost:8000/api/traces/find?has_errors=true&name=GET%20/orders*&since=$CURSOR" | jq -r '.data[].trace_id'
curl -sf "localhost:8000/api/traces/find/wait?project=shop&count=2&since=$CURSOR" | jq '.meta'
```

- The filter: `trace_id`, `project`, `source`, `has_errors`, `n_plus_one`, `service`, `name`, `min_duration_ms`,
  `spans`, `min_spans`, `has_root`, `from`, `to`, `search`, `regex`, as the [trace filter](mcp.md#trace-filter) reads
  them.
  A boolean is `true` or `false` (`1`, `0`); a list repeats the parameter (`project=shop&project=billing`); `spans` is
  JSON, as `spans={"op":"db*"}` URL-encoded; `from` and `to` are Unix seconds (any number, `2026` too), ISO
  8601 or a duration back from now such as `5m`.
- A row is a row of `traces_list`: `timestamp` and `updated_timestamp` as Unix seconds, `projects`,
  `n_plus_one_count`, the counts. The answer is `{"data": [...], "meta": {"cursor": "...", "has_more": false}}`.
- `/api/traces/find` lists the traces changed after `since`, the least recently changed first, or the most recently
  changed first with `order=newest`; `limit` is 1 to 100, 20 by default. When `has_more`, `meta.cursor` goes on
  after the last listed trace: pass it as the next `since` to read the rest. `has_more` comes with fewer rows than
  `limit`, even none, when the walk of a large store ran out of time, as with `traces_list`. With `order=newest` the
  cursor is that of the answer, and `has_more` tells that older traces were left out.
- `/api/traces/find/wait` waits for the first `count` traces (1 to 100, 1 by default) that change after `since`, as
  `traces_wait` does: without `since` only those that change from now on. `timeout` is `15s` by default, `60s` at
  most; its `408` holds the traces that came, and its `meta.cursor` goes on after the walk it made.
- A parameter it does not know, an empty one, one of a single value given twice, a value of the wrong type or a
  regular expression that fails is `400`.

## One trace

Trap's own, as the MCP tool [`trace_get`](mcp.md#reading-a-trace) gives them, of a trace with or without a root
transaction; `project` narrows it to the part sent to that project. The trace page of the web UI,
`GET /api/traces/{id}`, answers only a trace with a root transaction.

```bash
curl -sf "localhost:8000/api/traces/$TRACE_ID/text"
curl -sf "localhost:8000/api/traces/$TRACE_ID/spans?max_spans=50" | jq '.summary'
```

- `GET /api/traces/{id}/text`: the trace as text to read, `text/plain`, as `trace_get` gives it by default: a header
  line with its spans, services, sources, projects, status and the time of its last change, the findings such as
  `n_plus_one`, then the tree of its spans. `max_length` (100 or more, 50 000 by default) cuts a longer text with a
  notice.
- `GET /api/traces/{id}/spans`: the trace as an object for code, as `trace_get` with `format: spans`: `trace_id`,
  `duration_ms`, `transaction` (the root, null while none has arrived), `summary`, `spans` (a flat list, the
  earliest start first), `n_plus_one`, `related_errors` and `related_log_count`. `max_spans` (1 to 2000, 300 by
  default) keeps the earliest spans; `spans_omitted: {reason, count, limit}` tells how many there were.

The trace ID is read in any case. A trace that is not there, or has no part in `project`, is `404`. A parameter the
route does not take (`max_spans` of the text too), one given twice, an empty `project`, a `max_length` that is no
whole number from 100 of at most 18 digits, or a `max_spans` that is no whole number from 1 to 2000 is `400`.

## Asserting no errors

`GET /api/assert/no-errors` tells whether the application stayed clean, as Buggregator Server does:

```bash
curl -sf "localhost:8000/api/assert/no-errors?since=$CURSOR&include=sentry,monolog_error&fail_status=422"
```

It answers `{"ok": false, "error_count": 2, "violations": [...]}`, at most 100 violations, each with its `source`,
`uuid`, `type`, `project`, `timestamp` and a `message` cut at 500 characters with `…`, the last changed first.

- `include`: the kinds of failure, a comma list, `sentry` by default:
  - `sentry`: a Sentry error of any level but `debug`, `info`, `log` and `warning`; one without a level is an error.
    Its message is the thrown exception as `Type: message`, else the message of the event. Transactions and user
    feedback are no errors;
  - `monolog_error`: a Monolog record of the level `ERROR` or above, by `level_name` or by the number in `level`, as
    `channel.LEVEL: message`;
  - `proxy_5xx` is `400`: Trap has no HTTP proxy. A kind whose module is off is `400` too: no events, no answer.
- `since` and `until`: cursors or times; the events stored after `since` and up to `until`. `until` may be later
  than now; earlier than `since`, it is `400`.
- `project`: only the events of the project.
- `fail_status`: the HTTP status of an answer with failures, 400 to 599; 200 by default, so read `ok`.

Trap keeps the last [`maxEvents`](configuration.md#trapxml) events, 200 by default, and pushes out the oldest, but
it keeps the failures of the pushed-out events for this check, the last 1000 of all kinds: an error stays an error
after the feed has lost it, even when a later event replaces it through its replace key. When more failures were
pushed out and some dropped ones of the kinds asked may be in the period, the answer is `409`, not a wrong `ok`:
raise `maxEvents`, or check a shorter period: a later `since` or an earlier `until`. Without `since` the period is
everything since Trap started. A clear of all the events, or of all those not pinned, forgets the kept failures too;
a delete of one event or a clear of a type or a project deletes only the events the feed still has.

A parameter it does not know or an empty one is `400`, as for the wait.
