# Tests that read Trap

The client, `trap()::client()`, reads what the code under test sent to Trap, from PHP: a test of the project asserts
on the mail, dump, log record, Sentry event, trace or log line. It ships with Trap and reads its HTTP API, which every
port of Trap answers, `--ui` or not; `trap()::serve()` starts a Trap for the suite. It reads Trap only: a Buggregator
Server is an `UnsupportedServer`. Full docs: <https://github.com/buggregator/trap/blob/master/docs/client.md>.

The client is `Buggregator\Trap\Client\Api`; `trap()::serve()` returns `Api\Process`. What the client returns lives
under `Buggregator\Trap\Client\Api\`: `Mark`, `Page`, `WaitResult`, `ServerInfo` there, events in `Event\`, traces in
`Trace\`, log lines in `Log\`, exceptions in `Exception\`. The client has no method for the profiler and Xdebug tools:
a test doesn't call them.

A test in another language, or a CI script, reads the same data over the HTTP API, which every HTTP port of Trap answers (or the one of `--api=<port>`): take
`GET /api/events/cursor` before the code runs, then pass its `cursor` as `since` to `/api/events`, `/api/traces` or
`/api/logs`, Trap's own parameter there. The lists are pages, the newest first: read every page with the same
`since` until one is short, then use the `meta.cursor` of the first page as the next `since`. To read events as they
come, Trap's own `order=oldest` on `/api/events`, `/api/events/wait`, `/api/logs` and `/api/logs/wait` takes the
changes after `since` oldest first, with no `offset` or `page` (`400`); pass `meta.cursor` on while `meta.has_more`
is true, which `/api/events` and `/api/logs` also answer for their newest-first pages. Treat the cursor as opaque;
`since` also takes RFC 3339, Unix seconds or milliseconds. An error answers `{message, code}` with Trap's own `kind`, as a failed MCP tool call names it: `invalid_argument` (`400`), `limit_exceeded` (a regular expression that hit a PCRE limit, the `409` of the assert), `not_found` (`404`), `timeout` (`408` of a wait), `internal`; branch on the kind, never on the message. A failed assert with `fail_status` is no error: it holds `ok`, not `kind`. `GET /api/settings` gives Trap's own `api.version`, now `"1"`: check it first: a path under `/api/` that no route takes answers an empty `404`, and on a port the HTTP dumps share it is stored as one. `/api/events` also takes Server's `from`, `to` (Unix seconds or a date) and `page` with `limit`. A
cursor of the same Trap process compares the place in the stores, exactly; another one, as after a restart, or a
plain time compares the time Trap stored an item at, an item changed later included. An empty or unreadable `since`,
or a time later than Trap's clock, is `400`.

Each event of `/api/events`, `/api/event/{uuid}` and `/api/events/wait` has Trap's own `summary` and `fields`, as
`events_list` gives them. `/api/events` and `/api/events/wait` take Trap's own conditions: `where[field]=value`
(whole value, any case, `*` for any characters; repeated for any of the values), `search` (words in the summary or
the text of the event) or `match` (a regular expression there), and a repeated `type` or `project` for any of its
values. An `where` without a field in brackets, an unknown field, an empty value, a search of no word, a pattern
that does not compile or hits a PCRE limit, both `search` and `match`, or either given twice is `400`.

Each line of `/api/logs` and `/api/logs/wait` has Trap's own `time`, Unix seconds as a float (null without a time in
the years 1970–9999), beside `timestamp`. Both take Trap's own `match` (a regular expression over the message and the
values of context, extra and attributes; `400` as for events) and a repeated `project` for any of its values.

Changes answer Trap's own fields after `{code, status}`: `POST`/`DELETE /api/event/{uuid}/pin` gives `uuid` and
`is_pinned` (`404` for no event), `DELETE /api/event/{uuid}` gives `deleted` (`1` or `0`), `DELETE /api/events` gives
`removed` and `kept_pinned`. That delete takes the filters of `GET /api/events` in its query, `since` and `where`
included, and buggregator/server's body `{type, project, uuids, keep_pinned, until}`, where `until` (Unix seconds or a
cursor) keeps what Trap stored after it; a page, an unknown parameter or body
field, an empty or unreadable value, `q`, `window`, `from`, `to` or `since` given twice, or `uuids` with query filters
is `400` and deletes nothing.

Trap's own reads of one event, as `event_get` gives them: `GET /api/event/{uuid}/text` (`text/plain`, `max_length`
from 100, 50 000 by default), `GET /api/event/{uuid}/payload` (the fields, `summary`, `fields` and `assets` when there
are some, `payload` or `payload_omitted` past 1 MiB; an asset is `{uri, name, mime_type, size}`) and
`GET /api/event/{uuid}/assets/{asset}` (the bytes, the `uri` of `assets`, for every event type). A missing event or
asset is `404`, a `max_length` that is no whole number from 100 of at most 18 digits `400`.

`GET /api/events/wait?type=smtp&since=<cursor>` holds the request until the event comes: `type=*` for any; Trap's own
`from` and `to` (Unix seconds or RFC 3339, once) bound the time the events were caught at; `count`
1–100 answers `{data}`, the newest matching events, the first stored first; `timeout` is `15s` by default, `60s`
at most, and answers `408` on it. With Trap's own `order=oldest` it waits for the first `count` events after `since`
instead and always answers `{data, meta: {cursor, has_more}}`, its `408` too, with the events that came. Trap's own
`GET /api/traces/wait` and `GET /api/logs/wait` wait the same way with the filters of `/api/traces` and `/api/logs`
(no page or sort): a trace that got a span, a transaction or a change of its errors after `since` (an error that
came, one deleted on its own by `DELETE /api/event/{uuid}` or `uuids` of `DELETE /api/events`, or a record replaced
into or out of the error levels; not one a clear or a limit drops), the log lines after it; the answer is a row of
the list, or `{data}` with `count`, or with `order=oldest` on `/api/logs/wait` `{data, meta: {cursor, has_more}}` as
for events; a parameter given twice but a `project` of log lines, an unreadable `window`, `from` or `to`, `window`
with `from` or `to`, or a filter of no value (`level=,`) is `400` there. `GET /api/assert/no-errors?since=<cursor>`
answers `{ok, error_count, violations}` for `include=sentry` (the default) and `monolog_error`; `proxy_5xx` is
`400`, Trap has no proxy; `fail_status` sets the status of an answer with failures. Failures of events the
`maxEvents` limit pushed out still count, the last 1000, until a clear of all the events or of all those not pinned;
past that, `409` when dropped ones may be in the period: raise `maxEvents` or check a shorter period. The waits and
the assert refuse an unknown or empty parameter with `400`.

Trap's own `GET /api/traces/find` and `GET /api/traces/find/wait` take the arguments of `traces_list` and
`traces_wait` by their names and meaning, unlike `/api/traces` (`name=GET%20/orders*`, `has_errors=true`,
`project=a&project=b`, `spans` as JSON), and answer their rows, traces without a root too, as
`{data, meta: {cursor, has_more}}`; `limit` 1–100, 20 by default, `order=newest`; the wait without `since` takes
only the traces that change from now on. Trap's own `GET /api/traces/{id}/text` (`text/plain`, `max_length` from
100, 50 000 by default) and `GET /api/traces/{id}/spans` (`max_spans` 1–2000, 300 by default, `spans_omitted` past
it) read one trace as `trace_get` gives it, a rootless one too, `project` for a part of it; a missing trace is `404`,
another parameter or one given twice `400`.
Full docs: <https://github.com/buggregator/trap/blob/master/docs/http-api.md>.

## The pattern

Mark, run, wait:

```php
use Buggregator\Trap\Client\Api\Event\Event;

$api = trap()::client();                     // TRAP_URL (http://127.0.0.1:8000) from $_SERVER, $_ENV or getenv(); no I/O yet
$mark = $api->mark();                        // before the code runs: one cursor of events, traces and logs

$checkout->placeOrder($order);               // the code under test

[$mail] = $api->events()->since($mark)->type('smtp')->where(['to' => 'ann@example.com'])->waitFor();
self::assertStringContainsString('Order confirmed', $mail->summary);
self::assertStringContainsString('#42', $mail->read());
```

- `trap()::client()` without arguments is one client per process, built from `TRAP_URL` at the first call; with any
  argument (`url`, the root of any port of Trap, `timeout`) it builds a new client on each call. It sends no token.
- Take the mark before the code runs: a wait without `since()` counts only what comes after the wait starts.
- `waitFor()` blocks on the server until the items come, so the test needs no sleep or retry loop. It returns a list
  and throws `WaitTimeout` whose message names the filter and each item that came; let it fail the test as it is.
  `$e->describe()` adds one page of the stream since the mark, matching or not: at most 50, "more than 50" when the
  page is cut.
- `waitFor(count: 2, timeout: 20, until: fn(Event $e): bool => ...)`: `count` distinct items; the client's timeout
  (5 s) by default; `until` for what no filter expresses. Each version of an item updated in place goes through
  `until`: passing, it replaces the older one; failing, the item leaves the matched ones for the rejected ones.
  The timeout is soft: past it, items already stored are read on; the overrun is at most the request in flight and
  the client's timeout, plus the reads of the trees of a trace wait.
- To assert that nothing came, wait a moment and check the wait is empty:
  `$api->events()->since($mark)->type('smtp')->wait(timeout: 1)->items === []`. Trap stores what it receives on its
  own loop, so an item sent just before the check may not be listed yet: a read with `all()` races with delivery.

## The queries

Every query: `since()`, `project(...)`, `search('words')`, `match('pcre')`, `from()`/`to()` (timestamp,
`DateTimeInterface`, ISO 8601 as `2026-12-07` or `2026-12-07T10:00:00`, a date alone as `to()` takes the whole day, or
`5m`; sent as timestamps), `newest()`, `limit()`. Terminals: `page()`, `all()`, `first()`, `mark()`,
`wait()`, `waitFor()`.

- `$api->events()`: `type(...)` (no `*`: leave it out for any), `where([field => value])` (`*` for any characters; the fields per type are in
  [mcp.md](mcp.md)), `withText(2_000)` (one more request per event), `limit(50)`, and `clear()`.
- `$api->traces()`: `traceId(...)`, `source('sentry'|'otel')`, `hasErrors()`, `nPlusOne()`, `service(...)`,
  `name('GET /api/*')`, `minDurationMs()`, `spans(...)`, `minSpans()`, `hasRoot()`, `limit(20)`.
- `$api->logs()`: `source('monolog', 'sentry', 'otel')`, `level('error', 'fatal')` (`trace` to `fatal`; Monolog
  `WARNING` is `warn`, `CRITICAL` and above `fatal`), `channel()`, `service()`, `traceId()`, `spanId()`,
  `limit()` (1–200, 100 by default; a wait takes up to 100 lines).

Conditions only narrow: another `where()` or `spans()` adds to the held ones, and a condition given again throws
`LogicException` (a second `type()`, `level()`, `search()`/`match()`, `from()`...). Build a new query for another
one.

A filter Trap would refuse throws `InvalidArgumentException` at the line that built it, and a terminal throws
`LogicException` on state it can't send: no `newest()` or `limit()` in a wait, no `newest()` in `all()` (its
`limit()` is the page size), no `limit()` in `first()`, no `newest()` in `logs()->first()`, and no `newest()`,
`limit()` or `withText()` in `clear()`.

## Events

`Event`: `uuid`, `type`, `project`, `timestamp`, `isPinned`, `isSticky`, `replaceKey`, `summary`, `fields`,
`text` (with `withText()`; `null` for an event gone before it was read). `read()` gives the full text; `pin()` and `unpin()` return a new `Event`; `delete()`.
`$api->event($uuid)` throws `NotFound`, `$api->findEvent($uuid)` returns `null`; a UUID that is no hex with dashes is
`NotFound` without a request.

`payload()` gives the event as the web UI gets it, read once: `data` (the payload of the type, `null` with `omitted`
when its JSON passes 1 MiB) and `assets`, the files of a mail, an upload or raw bytes. An `Asset` has `uri`, `name`,
`mimeType`, `size`; `uri` is the path of its bytes, `/api/event/{uuid}/assets/{asset}`, and `read()` gives them. A
test asserts on an attachment so:

```php
[$asset] = $mail->payload()->assets;
self::assertSame('invoice.pdf', $asset->name);
self::assertStringStartsWith('%PDF', $asset->read());
```

## Traces

A trace comes in parts, so wait for the filter that says it is whole, and check the spans in `until`:

```php
use Buggregator\Trap\Client\Api\Trace\SpanCondition;
use Buggregator\Trap\Client\Api\Trace\TraceTree;

[$tree] = $api->traces()->since($mark)->name('POST /checkout')->hasRoot()
    ->spans(new SpanCondition(op: 'db*', attributes: ['db.system' => 'mysql']))
    ->waitFor(until: fn(TraceTree $t): bool => count($t->findAll(op: 'db*')) >= 3);
```

- `traces()->waitFor()` returns `TraceTree`s: it reads each trace that came with `GET /api/traces/{id}/spans`, at most 2 000 spans,
  and hands the tree to `until`; a trace that grows comes again. `page()`, `all()`, `first()`, `wait()` return
  `Trace` rows (`traceId`, `transactionName`, `status`, `spanCount`, `errorCount`, `nPlusOneCount`...) with
  `tree()` and `read()`.
- `TraceTree`: `transaction` (the root, or `null`), `summary`, `spans`, `nPlusOne`, `relatedErrors`,
  `relatedLogCount`, `spansOmitted`; `find(op:, description:, serviceName:)` and `findAll()` match in any case with
  `*`. They, `rootSpan()`, `byId()`, `children()` and `errors()` take and return `Span`s, the root first as a `Span`,
  built from `transaction` when no span has its ID, with its `parentSpanId`, `isError` and `attributes`; `spans`
  stays as Trap sent it.
- A `SpanCondition` takes `op`, `description`, `serviceName`, `source`, `peerType`, `isError`, `attributes`; or pass
  its array by the keys of the trace filter, `['op' => 'db*', 'service_name' => 'shop']`. A trace matches when each condition
  is met by a span.
- `$api->trace($traceId)` throws `NotFound`, `$api->findTrace($traceId)` returns `null`.

## Log lines

`LogLine`: `source`, `id`, `level`, `levelName`, `body`, `channel`, `serviceName`, `traceId`, `spanId`,
`timestamp` (a float or `null`), `project`, `attributes` (`context` and `extra` of a Monolog record). `event()` gives
the `Event` of a Monolog record. `logs()->page()` adds `total`, the matching lines after `since`. The errors of one
request: `$api->logs()->since($mark)->traceId($traceId)->level('error', 'fatal')->waitFor()`.

## Setup and cleanup

- Start Trap once for the suite with `trap()::serve()`, which returns an `Api\Process`:

  ```php
  $trap = trap()::serve(logger: $logger);      // a free port; returns once the HTTP API answers
  $api = $trap->client();                       // send everything to $trap->host:$trap->port
  $trap->stop();                                // after the suite; the destructor stops it too
  ```

  One port takes all traffic and the HTTP API, `$trap->url`; no senders, no UI and no MCP server by default.
  Arguments: `port`, `host` (`0.0.0.0` for containers), `senders: ['console']` to see what came in its output (not
  `ui` or `xdebug`), `ui: true`, `mcp: true` (the MCP server at `$trap->mcpUrl`, for an agent) with `token` (refused
  without it),
  `options`, `env`, `command`, `outputFile`, `logger` (gets the output at debug level on `stop()`), `startTimeout`
  (10 s), `timeout` (of the client), `stopWithParent` (true). The ports, hosts, token and senders go as arguments:
  `env` refuses their `TRAP_*` variables, `TRAP_API_PORT`, `TRAP_API_HOST`, `TRAP_LIFELINE` and `SHELL_VERBOSITY`, and
  inherited ones are dropped;
  `options` refuses `-p`, `--port`, `--mcp`, `--ui`, `--api`, `--lifeline`, `-s`, `--sender`, `-q`, `--quiet` and `--silent`,
  and `-p`, `-s` grouped (`-vp1025`) and a group starting with `-q` (`-qv`) too: Trap's start line tells it took the
  port. Trap gets `XDEBUG_MODE=off` unless `env` names it; Xdebug profiles and traces then need `TRAP_XDEBUG_PATH` and
  `TRAP_XDEBUG_TRACE_PATH` in `env`. It gets `XDEBUG_PROXY_ENABLED=false` unless `env` names it: the debugger opens a
  port of its own only with `--xdebug=<port>` in `options` or `XDEBUG_PROXY_ENABLED=true` in `env`. A taken port, a
  Trap that exits or stays silent past `startTimeout` (per port tried), or another server on the port throws
  `StartFailed` with Trap's `output`. A port another process listens on or holds bound fails at once as
  `Port <port> is taken: <reason>.` with an empty `output` (for `0.0.0.0` and `::`, also one held on `127.0.0.1` or
  `::1`); it passes on Windows and macOS for a process on the wildcard address, as Docker Desktop or a Trap on
  `0.0.0.0`, and Trap then takes its local traffic; outside Windows for a bound socket that sets `SO_REUSEADDR`. A
  host no port binds on (no such interface, an unknown name) or a port the OS refuses outside Windows (below 1024
  without root) fails as `Unable to bind <host>:<port>: <reason>.`. A port taken after that check, as Trap prints
  `Can't listen on port`, fails at once for a fixed `port`; a picked free port lost so or before is replaced, three
  ports in all. The client reaches `localhost` and `0.0.0.0` at `127.0.0.1`; `$trap->host` is that address without
  brackets, for an application on this machine; one in a container needs the host as the container sees it, as
  `host.docker.internal`. Under phpdbg Trap runs with `php` of `PATH`. `stop()` and the destructor do nothing in a
  child the suite forked, and `isRunning()` there checks that the process lives and its API answers; a `Process` can't
  be cloned. Inside the phar of another tool it needs `command`.
- A plugin that also takes a Trap already running starts its own only when none answers. `isReady()` is `false`
  when nothing listens and throws when something else answers: take an `ApiException` (an older Trap, another
  server) as none running. Then `$trap = $running ? null : trap()::serve(logger: $logger);` and
  `$api = $trap?->client() ?? $api;`.
- A suite killed outright (`SIGKILL`, an IDE's stop, a cancelled CI job) takes its Trap with it: as soon as Trap
  listens, `serve()` opens a connection to it, the lifeline, presenting the random token Trap runs with as
  `--lifeline=<token>` (an option, so a wrapper passes it on), and Trap exits with code 0 once it closes
  (`The process that started Trap is gone: stopping.`); the senders get about a second for what it got just before (a
  remote server that does not answer can delay the exit; one unreachable misses the last frames). With no lifeline
  within 60 s of its start Trap stops too (`No lifeline came within 60 s: stopping.`), so a suite killed before it
  opened one leaves no Trap. A forked child holds a copy, so Trap runs until the last one ends; so does a process
  started after `serve()` (an application server) on Windows, macOS and Linux before PHP 8.4, where `SOCK_CLOEXEC`
  can't keep the lifeline from it, or when that socket can't be opened and a plain one is used. An older Trap refuses
  `--lifeline` and exits, and a Trap that does not take it within `timeout` (a `command` that drops `--lifeline`)
  throws `StartFailed` too; with `stopWithParent: false` a killed suite leaves Trap on its port: find it
  (`lsof -i :<port>`, `netstat -ano | findstr :<port>`) and end it. Trap inherits the suite's open sockets, so a port
  the suite listened on at `serve()` stays held while Trap runs.
- Or start it by hand: `vendor/bin/trap -p<port>` on a free port, with `TRAP_URL=http://127.0.0.1:<port>` for the
  tests, then poll `$api->isReady()`: `false` while Trap starts or the network comes up (refused, unreachable, a name
  lookup that fails for now, told from English system messages only, so not on Windows), an exception for an unknown
  host, a TLS failure, a port without the API (`UnsupportedServer`: a Trap before 1.31 without `--ui`, or `--api`
  elsewhere) or another `api.version`.
- Point the application at the same Trap: its dump, Monolog, mailer, Sentry or OpenTelemetry settings, see
  [integrations.md](integrations.md).
- Clean the events of a test with `$api->events()->since($mark)->clear()`; `clear()` without `since()` or a filter
  needs `all: true`.
- A slow CI: `trap()::client(timeout: 20.0)`, or `$api->withTimeout(30.0)` for some calls.

Exceptions implement `Api\Exception\ApiException`: `ConnectionFailed`, `ProtocolError`, `UnsupportedServer`,
`RequestFailed` (`kind`, `status`, `method`, `path`) with `NotFound`, `InvalidArgument`, `ScanIncomplete`;
`WaitTimeout`; and `StartFailed`.
