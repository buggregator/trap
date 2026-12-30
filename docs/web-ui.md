# Web UI

The `--ui` option of [`run`](cli.md#run) starts the web interface of the Buggregator Server inside Trap:
the build of [buggregator/frontend](https://github.com/buggregator/frontend) 1.51.0. The CLI marks it experimental.

```bash
vendor/bin/trap --ui
```

Then open <http://127.0.0.1:8000> in the browser.

![Web UI](img/web-ui.png)

## Port

The UI port is `8000` by default. Change it with `--ui=<port>`, `TRAP_UI_PORT` or [`trap.xml`](configuration.md#trapxml);
the environment variable wins.

- When the UI port is one of the TCP ports (`8000` is), the UI shares it with the rest of the traffic.
  The port listens on `TRAP_TCP_HOST`.
- Otherwise the UI gets a port of its own, which serves only the UI and listens on `TRAP_UI_HOST`
  (default `127.0.0.1`). The setup guide of the UI still puts that port in the HTTP addresses, as DSNs: send HTTP
  to a TCP port instead, `8000` by default.

On a shared port the UI takes only its own requests, and the others stay [HTTP dumps](http-dump.md):

- `/` and the files of the UI build;
- a page of the UI opened in a browser: a `GET` that accepts `text/html` of `/settings`, `/favorites`, `/logs`,
  `/traces`, `/sentry/...`, `/{type}` or `/{type}/{id}` with an event type of the UI, as `/smtp/{uuid}`;
- any `/api/...` call made from a page of the UI (`Sec-Fetch-Site: same-origin`), answered 404 when Trap has no
  such endpoint.

Open the UI from Trap itself: it sends no CORS headers, so a frontend served from another origin, such as a dev
server of buggregator/frontend, can't call its API. An `OPTIONS` request is an HTTP dump like any other, but one to
`/csp` or `/csp/...`: it gets the CORS preflight answer [CSP reports](csp.md) need.

The `/api/...` routes of the UI, the files of its events and its WebSocket answer only the UI's own pages and
clients that send no `Origin` header, so another site open in your browser can't read or delete the events:

- a page of another origin, another port of the same host included, gets `403` with `{"code":"origin_foreign"}`.
  The browser's `Sec-Fetch-Site: same-origin` marks the UI's own page. It sends none to an origin that is neither
  secure nor loopback, as plain HTTP on a LAN or Docker IP: there the `Origin` has to match the `Host` header, so a
  reverse proxy in front of such a UI keeps the `Host` the browser sent, port included (nginx:
  `proxy_set_header Host $http_host;`). Otherwise its WebSocket and changes, as clearing the events, get `403`.
- a page without an origin (`Origin: null`), such as the sandboxed frame of an [HTML page](html.md) that runs the
  sender's scripts or a page opened from `file://`, gets `403` with `{"code":"origin_null"}`.

The [HTTP API](http-api.md#port), the `/api/...` routes, answers on every port, with the UI or without it.

Such pages still send events: a request no UI route takes, Sentry's `/api/{project}/envelope/` included, goes on as
before. Trap checks no `Host` header against DNS rebinding.

The UI asks for no password or token, the [MCP token](mcp.md#security) included: anyone who reaches its port sees
the caught events. A test or a script reads them over the same [HTTP API](http-api.md). Trap warns at startup when
the port listens on a host other than a loopback one.

```bash
# UI on its own port 8080, no console output
vendor/bin/trap --ui=8080 -s
```

## What it shows

Dumps, Monolog logs, Sentry events, emails with their
[other versions and invites](smtp.md#other-versions-and-invites), Ray payloads, HTTP dumps, profiles,
[Xdebug traces](xdebug-traces.md) with their call tree, [CSP reports](csp.md) on the CSP reports page, and
[HTML pages](html.md) with their own CSS and scripts in a sandboxed frame. Ray `html()` payloads show as pages
too, without their scripts. [Binary data](binary.md), the traffic no protocol takes, shows as an HTML page: a
hexdump on the feed card and a viewer of the bytes on the page of the event.

The UI keeps the last 200 events; `/trap/events/@maxEvents` in [`trap.xml`](configuration.md#trapxml) changes it.
An event in favorites, which the UI marks with a star and the API and the [MCP server](mcp.md) call pinned, is pushed
out last: only when all the kept events are pinned. A clear keeps the pinned events when
the UI asks so; [`events_clear`](mcp.md#tools) of the MCP server keeps them unless told otherwise. Another browser
tab shows an event added to favorites in this one when it loads the event list again, e.g. on a reload.
The «Keep on top of the list» button of a card, or the `t` key, keeps the event in a block above the feed while new
events arrive, and pins it; how many events stay there is set in Settings › Appearance. Which events the button
keeps on top is kept in the browser, not in Trap. An event that Trap updates, such as a Ray dump sent in parts, keeps its place in
the feed, and its page, when open, shows the update by itself. The application can update an event in place and
keep it on top as well: see [Events updated in place](#events-updated-in-place).
The events live in the memory of Trap and are gone when it stops. The [MCP server](mcp.md) works with the same
events: an event deleted in the UI is gone for it too.

The UI also controls `ray()->pause()`, and every tab shows whether a pause was continued or stopped: see
[Ray](ray.md#notes). With `--xdebug` its Xdebug page lists the debug
sessions and steps through the ones Trap drives, and its setup guide shows the debugger port: see
[Xdebug debugger](xdebug.md).

The UI has pages for features of the Buggregator Server that Trap has not: metrics, the mock server, updates.
They show no data, and the menu of the mock server stays while HTTP dumps are on: hide it in Settings › Menu.
The Rules tab of the SMTP section, also opened by the «Make rule from this mail» button of an email, says the
server has no SMTP rules.
Other features of the server stay hidden, as Trap answers 404 to their endpoints: the Broadcast page, the «Send to
inbox» button of an email (Settings › Email relay says the server can't send email), sign-in, the audit log, and
the proxy rules, replay and export of HTTP dumps; the Proxy rules tab of HTTP dumps opened by its address says the
server has no proxy rules. The menu has no LLM calls page, as Trap has no such event type. Opened by its address,
the page says the server answered 404, and a chat of it says its calls were deleted. The setup guides leave out OTLP
over gRPC: Trap takes OTLP over HTTP only. The page of an event has no «Same request» section, the setup guide no
«Connect an agent» step, and the menu no Plugins page; mock services and «Make a card» stay hidden too. The numbers
in the menu count the events the page has loaded, not all the stored ones, and the «Recent» order of grouped errors
lists them by count.

Clear and Delete take effect when their «Undo» ends, some seconds later: the UI then deletes only what Trap stored
until the click, so an event that came meanwhile stays (see [Changing events](http-api.md#changing-events)).

## Events updated in place

An event with a replace key updates the stored event of the same project, type and key instead of adding a new
one, as in Buggregator Server 2.17: a state reported every few seconds stays one card with its latest value.

- The key: the `X-Buggregator-Replace-Key` header of any HTTP request Trap takes (Ray, Sentry, profiles, HTTP
  dumps, Xdebug traces, HTML pages, CSP reports), or of an email; `replace_key` at the top of a Ray request or of
  the JSON body of an [HTML page](html.md) (the header wins); `replace_key` in `context`, `extra` or at the top of
  a Monolog record; the `replace_key` tag of a Sentry event (it wins over the header). A key is trimmed and cut to
  200 bytes. `dump()` and `trap()` dumps have no place for one.
- The updated event keeps its ID, its pin and its stickiness; an open UI keeps its card in place with the new
  content, a Monolog record's text too, and marks it «live», and a reload lists it by its new time. The payload, the time and the files of the event (attachments,
  Xdebug trace files) are the new ones. The ID the new event came with leads to the same event, so the links in
  its payload work and the next requests of a Ray client add to it; they don't change its key.
- `"is_sticky": true` at the top of a Monolog record, a Ray request, a Sentry event or the JSON body of an HTML page
  keeps the event on top of the UI list; other values do nothing. A Ray event takes it from its first request only.
- A key of the HTTP header goes no further than this Trap: a [remote sender](senders.md) sends the event on
  without it.

## Logs and feed filters

The Logs page lists the Monolog records, the Sentry logs and the OpenTelemetry logs in one stream, with filters by
source, level, channel and service, the counts of each, a search and a chart of the lines over time: by minute, in
wider bars over a long period. An unfolded line shows the context and extra of a Monolog record or the attributes of
a Sentry or OpenTelemetry log, and a line with a trace ID lists the other lines of its request. New lines come in
live.

The page reads `GET /api/logs` of the [HTTP API](http-api.md): the lines of all three sources, the newest first, as Buggregator
Server 2.21 lists them. Each line has its `source`
(`monolog`, `sentry`, `otel`) and a `level` of one vocabulary: `trace`, `debug`, `info`, `warn`, `error`, `fatal`.
Monolog's `WARNING` is `warn`, `NOTICE` is `info`, and `CRITICAL`, `ALERT` and `EMERGENCY` are `fatal`.
`level_name` is the level as the Monolog record or the Sentry log gave it; an OpenTelemetry log has the level of
its severity there too. It takes these filters:

- `source` and `level`, comma lists; an unknown value is `400`;
- `channel` (Monolog), `service` (Sentry and OpenTelemetry), `trace_id`, `span_id` (it leaves out Monolog records,
  which have no span), `project`, and the period: `window` (`1h`, `7d`, `all`) or `from` and `to`;
- `search`: every word occurs in the message or in a string or number value of
  context, extra or the attributes, not in a key or the channel, in any order. Case is ignored for Latin letters
  only. `"quoted text"` is one phrase;
- `page` and `limit`: 100 lines by default, 500 at most;
- `since`, Trap's own: the lines after a cursor, see [HTTP API](http-api.md#cursors). `meta.cursor` of the answer is
  the next one;
- Trap's own: a repeated `project` for any of its values, `match` for a regular expression and `order=oldest` to read
  the lines by cursor in the order Trap added them, see [HTTP API](http-api.md#lists). Each line has Trap's own
  `time`, Unix seconds as a float.

`GET /api/logs/facets` counts the lines under the same filters, but for Trap's own repeated `project` and `match`,
by `source`, `level`, `channel` and `service`. The counts of a facet leave out its own filter, and `source` and
`level` list every value, zero included.
`GET /api/logs/histogram?bucket=60` counts them per bucket as `{bucket, data: [{t, total, error}]}`, where `error`
counts the `error` and `fatal` lines; empty buckets are left out, and more than 1440 buckets get wider ones.
AI agents read the same stream, with the same filters and search but the period only as `from` and `to`, with the
MCP tool [`logs_list`](mcp.md#logs).

The filter bar above a feed narrows it by the values Trap takes from the events; other events have none:

- Monolog: the channel, the level and the host in `extra.hostname`, which a `HostnameProcessor` adds;
- Sentry: the host (`server_name`), environment, release, level, the logger as the channel, the user (its email,
  username, ID or IP address) and the tags;
- Ray: the host of each payload's `origin`;
- profiles: the host (`hostname`) and the tags; a [Sentry profile](profiles.md#sentry-profiles) the trace ID too;
- dumps: the host of the request the dump was made in; a CLI dump has none;
- HTTP dumps: the host of the `Host` header.

The request view of a trace on the Sentry pages adds the events of the request: Monolog records with its trace ID
in `extra.trace_id` or `context.trace_id`, and HTTP dumps and emails with a `sentry-trace`, `traceparent` or
`X-Trace-Id` header of it.

## Sentry pages

Settings › Menu › Navigation lays the menu out in one of three ways: A puts Errors, Traces and Logs on top, above
the sections of the SDKs (the default); B lists the kinds of data, each with its sources as a filter; C gives Errors,
Traces and Logs one Observability screen with a tab each. Traces and Logs are pages of their own, `/traces` and
`/logs`, whatever the layout; the Traces and Logs tabs of the Sentry section open them.

The Sentry section has a page for each kind of data:

- Exceptions: the [Sentry](sentry.md) error events, one by one or grouped by the type and message of the thrown
  exception, not of its root cause; an event of `captureMessage()` by its text.
- Traces: the transactions and spans of [Sentry SDKs](sentry.md#what-an-envelope-gives) and
  [OpenTelemetry](opentelemetry.md#how-the-ui-shows-otlp-data) exporters, one trace even when it crosses both.
  The list filters by source (Sentry or OpenTelemetry), route, service, a duration of the root transaction above a
  limit and traces with errors, and sorts by time or by that duration, the longest first. It gives each trace the duration from its earliest start to its latest end, so work that outlives the
  request, such as a queued job, counts. Its errors are the failed spans and transactions, the exceptions with its
  trace ID and the error and fatal log lines with it, Monolog records included; a trace with any is failed,
  whatever the status of its root transaction. The span count takes every service of the trace, the root and the
  transactions included. With a project selected, the list counts only the part of the trace sent to it. A trace
  opens with the waterfall, the call sequence between services, the related errors and logs, and a «Profile» link
  when the [Sentry SDK sent a profile](profiles.md#sentry-profiles) of its transaction. The request view of a trace marks [repeated queries](#repeated-queries-n1) with an N+1 hint and groups their spans.
- Service map: the services and what they call (other services, databases, caches, queues) over the period,
  with requests, errors and durations per service and per call, and the traces through each call. A call is a span
  with a peer: a database or cache address, an HTTP host, a queue; it leads to the service that served it when
  that service sends its data to Trap too.
- Logs and Metrics: Sentry `log` and `trace_metric` items, OTLP logs and metrics.
- Feedback: the [user feedback](sentry.md#user-feedback) of the project, each with a link to its error; the page of
  an error shows the feedback on it. The tab shows once the period has feedback.
- Queues: the [queue jobs](sentry.md#queue-jobs) whose last attempt ended in the period, the latest first, with
  their status, queue, attempts and failures, and the jobs, failures, retried jobs and average duration of the
  period above. The page of a job shows its attempts on a time scale with the pauses between them, the time each
  waited in the queue, their errors and traces, and the request that queued the job. The tab shows once the
  period has a job.
- Crons: the [cron jobs](sentry.md#crons) of the project, whatever the period, with the last run, the next expected
  one and the recent runs, failed, timed out and missed ones first; the page of a job shows its runs with their
  durations, output and traces, and the ping URLs of a job that pings. The tab is always there; with no job it shows
  how to send the first check-in. A job page opened on a [port of the UI's own](#port) shows ping URLs of that
  port, which takes no check-ins.

Traces, logs, metrics, feedback and cron runs make no events in the feed: a Sentry transaction is a trace, and the
feed holds the errors. Trap keeps them in memory while the UI or the [MCP server](mcp.md) runs, and the UI asks for
them by project and period. The MCP tools [`traces_list` and `trace_get`](mcp.md#traces) read the same traces,
[`service_map_get`](mcp.md#service-map) the same service map,
[`list_queue_jobs`](mcp.md#queue-jobs) the same jobs, [`list_feedback`](mcp.md#user-feedback) the same feedback
and [`list_crons`](mcp.md#cron-jobs) the same cron jobs. "Clear all" in the Sentry section deletes them with the
Sentry events; with the pinned events kept, the feedback on a pinned error stays too. The cron jobs stay, without
their runs. The project list has the projects of cron jobs too, as a ping URL may name a project no event has.

Memory is bounded by these limits; values below 1 fall back to the defaults:

| Environment variable         | `trap.xml`                   | Default | Above it                                                       |
|------------------------------|------------------------------|---------|----------------------------------------------------------------|
| `TRAP_TELEMETRY_MAX_SPANS`   | `/trap/telemetry/@maxSpans`  | `10000` | the least recently updated traces are dropped                  |
| `TRAP_TELEMETRY_MAX_LOGS`    | `/trap/telemetry/@maxLogs`   | `5000`  | the oldest log records are dropped                             |
| `TRAP_TELEMETRY_MAX_METRICS` | `/trap/telemetry/@maxMetrics`| `5000`  | the oldest metric values are dropped                           |

`maxSpans` counts transactions and spans together; a single trace above it keeps its most recent 90%.
Feedback has a fixed limit of 1 000 entries, cron jobs one of 200 jobs with 100 runs each and 8 MB of ping output
in all, the oldest runs losing theirs first.
These limits are apart from the [OpenTelemetry limits](opentelemetry.md#memory-limits) of the console.

### Repeated queries (N+1)

A trace reports an SQL query that one transaction runs 5 times or more, up to its values: the N+1 pattern of a loop
that loads a relation row by row. The trace page and the MCP tool [`trace_get`](mcp.md#traces) show the same
findings:

- Only SQL spans count: a Sentry span of op `db` or `db.*`, an OpenTelemetry span with `db.system` or
  `db.system.name`, but not a Sentry `db.redis` span nor a span whose `db.system` is a store that takes no SQL:
  Redis, Memcached, MongoDB, Elasticsearch, OpenSearch, Cassandra, Couchbase, CouchDB, DynamoDB, Cosmos DB, Neo4j,
  HBase, Geode, Coherence. The query is the `db.query.text` attribute, else `db.statement`, else the span
  description, where Sentry SDKs put it (an OpenTelemetry span name is a short summary such as
  `SELECT shop.products`).
- A span belongs to the transaction it came in, else to the one up its parents: OpenTelemetry and Sentry span
  streams send no transaction ID. Spans whose transaction has not arrived count together under the parent missing
  from the trace, as the server span an OpenTelemetry batch exports after its children, else under their topmost
  span.
- Two queries are the same when they differ only in values: string literals, numbers, `TRUE`, `FALSE` and the
  placeholders `?`, `$1`, `:name` become `?`; an `IN (…)` list, the rows of `VALUES (…), (…)` or an `ARRAY[…]` of
  any length become one `(?)` or `[?]`; comments go; keywords are upper-cased and spacing is made uniform. Names
  stay as written, with their digits (`table2`), and so do `"quoted"` names and `::type` casts. A `?` or a quote
  inside a string literal stays in the literal.
- The database is the `db.system` or `db.system.name` of the span, in any case. A backslash escapes a quote in a
  literal of `mysql`, `mariadb`, `clickhouse`, `hive`, `spanner`, `gcp.spanner`, `bigquery` and `snowflake`, and
  in an `E'…'` literal. Only a doubled quote does in `postgresql`, `sqlite`, `mssql`, `microsoft.sql_server`,
  `oracle`, `oracle.db`, `db2`, `ibm.db2`, `h2`, `h2database`, `derby`, `hsqldb`, `cockroachdb`, `trino`,
  `firebird`, `firebirdsql` and `teradata`. For any other database, and when the span names none, a backslash
  escapes unless a literal of the query would then never end: then no backslash escapes in that query, so
  `'C:\' AND b = 'y'` holds two literals. A literal cut off by the 32 KB limit below does not count as never
  ending, so in a longer query of such a database a literal that really ends in a backslash takes the rest of the
  part that is read.
- Trap reads the first 32 KB of a query: a longer one is shaped by that part and ends with `…`, and a bulk
  `VALUES` list cut there still collapses. Queries that differ only after their first 32 KB count as one.
- Each finding has the query with its values as `?`, the span count, their summed duration, and the place in the
  code, `code.filepath:code.lineno` (or `code.file.path:code.line.number`) of the first span that has it.
  sentry-laravel sends it only for queries slower than `SENTRY_TRACE_SQL_ORIGIN_THRESHOLD_MS`, 100 ms by default.
- With a project chosen, only the spans of that project count, as if the others had not come.
- Trap finds them when a trace is read and keeps them until the trace changes, so a trace that grows as its spans
  arrive is checked again.
