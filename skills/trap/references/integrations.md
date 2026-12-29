# Integrations

Point what the application already sends at Trap, then read it as events. Trap detects the protocol of each
connection, plain or TLS, so every channel works on any of its ports; the ones below are the conventional ones. A
client set up for `https://`, `smtps://` or `tls://` keeps its scheme, see [server.md](server.md#tls). Make each change
in a local `.env` or the environment of the run: it is a setting of the user's application. Check a channel by
triggering it and waiting for its event type.

## Sentry

```bash
SENTRY_DSN=http://sentry@127.0.0.1:8000/1          # Laravel: SENTRY_LARAVEL_DSN
```

The key and the project ID can be anything. Events: `sentry`; `event_get` gives the exception chain with the code
around the frames, the request and the breadcrumbs, the fastest way to an exception the application swallowed into
its error reporting. The `sentry` events are the errors: a transaction is a trace, read it with `traces_list` and
`trace_get` (in an envelope with an error, the error is still the event; a transaction without a trace ID stays a
`sentry` event). The console prints the message of a `captureMessage()` event (a string, or a
`message` or `logentry` object); the web UI search finds the event by its `formatted` text and its template. Sentry logs make no event:
`logs_list` reads them, see [mcp.md](mcp.md#logs). Trace metrics make none either and show only on the Sentry pages
of the web UI. User feedback (`feedback`, `user_report`) makes no event either: the
web UI shows it on its error and the Feedback tab, and `list_feedback` reads it, see
[mcp.md](mcp.md#user-feedback). Queue job transactions (`queue.process`; sentry-laravel sends them with
tracing on, `SENTRY_TRACES_SAMPLE_RATE=1`) are traces and the jobs of the Queues tab; `list_queue_jobs` reads them, see
[mcp.md](mcp.md#queue-jobs). A `profile` item (sentry-php with Excimer and `profiles_sample_rate`) is a `profiler`
event of the transaction, see [profiling.md](profiling.md#profile-from-outside). A body over 2 MB gets `413`, and an event Trap can't parse is dropped
with a warning in its console. The `X-Buggregator-Project` header sets the `project` of the event. sentry-python
with the `brotli` package sends `Content-Encoding: br`, which Trap's PHP decodes only with ext-brotli: without it
the envelope gets `415` and the SDK logs the failure; install ext-brotli in Trap's PHP or set
`_experiments={"transport_compression_algo": "gzip"}` in `sentry_sdk.init()`.

Cron check-ins (Sentry Crons: `captureCheckIn()`, `withMonitor()`, Laravel's `->sentryMonitor()`) go to the same
DSN and make no event: read the jobs with `list_crons`, see [mcp.md](mcp.md#cron-jobs). A script without an SDK
pings any HTTP port of Trap, `GET` or `POST`; a body, the job's output, plain or chunked (curl from a pipe), keeps
its last 10 KB, up to `TRAP_HTTP_MAX_BODY_SIZE`, 128M, above which it gets `413`:

```bash
curl -fsS "http://127.0.0.1:8000/ping/backup/start?schedule=0%203%20*%20*%20*&margin=5&max_runtime=30"
./backup.sh 2>&1 | curl -fsS --data-binary @- "http://127.0.0.1:8000/ping/backup"   # or /ping/backup/fail
```

`schedule` (a URL-encoded crontab), `tz`, `margin` and `max_runtime` (minutes) set the job's monitor, `project` its
project. An interval schedule is at most 10 years. A monitor config Trap can't read, as `@every 5m` or an unknown
zone, gets `400` from a ping and from the cron HTTP API (`/api/{project_id}/cron/{slug}/{public_key}/`, a JSON body
up to 1 MB), and so does a `monitor_config` of that API that is no object; from an SDK such a config is ignored with
a warning in the console and the run still counts. Trap keeps the first 64 characters of an environment and a trace
ID of 32 hex digits only.

## Monolog

```php
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\SocketHandler;

$handler = new SocketHandler('127.0.0.1:9913');
$handler->setFormatter(new JsonFormatter());
$logger->pushHandler($handler);
```

Laravel, in `config/logging.php`, then `LOG_CHANNEL=socket` or add it to the `stack` channel:

```php
'socket' => [
    'driver' => 'monolog',
    'handler' => \Monolog\Handler\SocketHandler::class,
    'formatter' => \Monolog\Formatter\JsonFormatter::class,
    'handler_with' => ['connectionString' => env('LOG_SOCKET_URL', '127.0.0.1:9913')],
],
```

Events: `monolog`, fields `level` and `channel`. A project without Monolog: `trap()::logger()`, see
[dumps-and-logs.md](dumps-and-logs.md#log-records).

## Ray

`spatie/ray`: `'port' => 8000` in `ray.php`; Laravel: `RAY_PORT=8000`. Or start Trap on the port the client already
uses: `-p` replaces the default ports, so list them all,
`vendor/bin/trap --mcp -p1025 -p4318 -p8000 -p9912 -p9913 -p23517`. Events: `ray`, fields `payload_type`, `label`, `color`,
`exception`. An updated Ray message, as `ray()->...` chains send, is one event listed again at its latest change.
`ray()->pause()` waits for Continue or Stop in the web UI; without `--ui` it goes on at once. The summary of its
event shows `create_lock: {"name":...}`, with `"state":"continued"` or `"state":"stopped"` once released: the event
is listed again then. A pause released before its event arrives is listed once, already with the state.

## Mail

```bash
MAILER_DSN=smtp://127.0.0.1:1025                    # Symfony Mailer
MAIL_MAILER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=1025 # Laravel
```

A username and password are optional: Trap takes any over `AUTH PLAIN` or `LOGIN`; a mailer that knows only
`CRAM-MD5` gets `504`. Implicit TLS works (`smtps://127.0.0.1:1025?verify_peer=0`); `STARTTLS` is offered only with a
certificate in `TRAP_TLS_CERT`, and drops the credentials until the client authenticates again. Events: `smtp`, fields
`subject`, `from`, `to`, `cc`, `bcc`; `event_get` gives the protocol (with `AUTH`, `USERNAME`, `PASSWORD` when the
mailer authenticated, plus `AUTHZID` when a `PLAIN` client acts for another user), the headers, the text and HTML parts
and the attachments, all decoded from quoted-printable and base64. The text and HTML are UTF-8, converted from the
declared charset by mbstring or iconv; a part in a charset neither knows keeps its raw bytes, and one with no charset is
taken as UTF-8. No mail leaves the machine.

The other versions of a body, such as Apple Watch (`text/watch-html`), AMP (`text/x-amp-html`), a calendar
(`text/calendar`) or a delivery report, are the parts shown inline (an `inline` disposition or none) and unnamed;
a part named in `Content-Disposition` or `Content-Type`, or attached, is a file. The first plain text and the first
HTML part are the message text even when named in `Content-Type`; a named one after them is a file. The summary ends
with the versions and the invite, as `...; versions: Apple Watch, AMP, Calendar; invite` (or `cancelled invite`, `invite reply`).
`event_get` prints each version as a body named by its kind, and the invite (the first event of a calendar version,
else of a calendar attachment) in an `Invite` section in place of its calendar text: summary, times in the zone of
the event (`DTEND`, or `DTSTART` plus `DURATION`; an all-day event without them, or with a duration that is not
a positive number of whole days, lasts one day), place, organizer, guests with their `PARTSTAT`. An invite with
`METHOD:CANCEL` or `STATUS:CANCELLED` is cancelled. In the web UI each version is a tab, the invite a card above the
body. A `TZID` resolves to the same IANA zone on every platform: an obsolete tzdata name to the current zone of
its own country (`Iceland` to `Atlantic/Reykjavik`), with ext-intl a Windows name (`W. Europe Standard Time`) to
its zone; a current zone such as `Europe/Oslo` stays itself, and an unknown one gives local time with the `TZID` as
written.

`subject` and the contact names come decoded from RFC 2047 words: `where` on `subject` and a `search` match the
plain text, such as `Привет, мир`. `from`, `to`, `cc` and `bcc` hold the addresses, so match a name with `search`.
`from` holds each address once: the envelope sender and the `From` header merged. An attachment's file name comes from
`filename` of `Content-Disposition`, else from `name` of `Content-Type`, decoded from RFC 2047 words and RFC 2231
`*=` parameters alike.

## OpenTelemetry

```bash
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/json
```

Read traces with `traces_list` and `trace_get`, not the event tools; they list Sentry traces too. Trap takes logs and metrics too
(`/v1/logs`, `/v1/metrics`): `logs_list` reads the logs along with Monolog records and Sentry logs, see
[mcp.md](mcp.md#logs); the metrics show only in the console and the web UI. `http/protobuf`
needs `open-telemetry/gen-otlp-protobuf` and `google/protobuf` in the project that runs Trap. The web UI files the
data under the project of the path `/api/{project}/integration/otlp/v1/traces` (also `/logs`, `/metrics`), else of the
`X-Buggregator-Project` header (`OTEL_EXPORTER_OTLP_HEADERS=X-Buggregator-Project=shop`), else `default`. A numeric
`{project}` is the project ID of a Sentry DSN and names no project.

A request over the limits gets `413` with the reason: 10 MB of body after decompression; 10 000 spans, log records or data points;
over protobuf 240 000 elements (attributes, events, links, repeated values), 2 000 000 fields and 40 MB of text;
over JSON 520 000 objects and arrays. Without `ext-protobuf` the protobuf limits are 20 000 elements, 200 000 fields
and 16 MB of text, an SDK batch of 512 spans: on `413`, install it, switch to `http/json` or export smaller batches.
Protobuf with groups, invalid tags or nesting deeper than 64 messages gets `400`. An exporter running in a browser
can't send: Trap answers no CORS preflight.

## VarDumper

`dump()` and `dd()` of Symfony reach Trap with `VAR_DUMPER_FORMAT=server` (and `VAR_DUMPER_SERVER`, default
`127.0.0.1:9912`) in the environment or a `.env` loaded into `$_SERVER`. Symfony's DebugBundle:
`debug.dump_destination: "tcp://%env(VAR_DUMPER_SERVER)%"`. Events: `var-dump`.

## HTTP requests

Any HTTP request no other channel takes is caught whole: method, URI, headers, cookies, query, body and uploaded
files. Point a webhook, an HTTP client or a form at `http://127.0.0.1:8000/<any path>` to see what it really sends.
Trap answers `404`. Events: `http-dump`, fields `method`, `path`, `host`. The routes of the HTTP API, as `GET /api/events`,
are no dumps, nor `GET /` with `--ui` on that port, see [server.md](server.md#ports): send to another path. `/ping/...` is a
[cron ping](#sentry), not a dump, unless the request has `X-Buggregator-Event: http-dump`. A body over
`TRAP_HTTP_MAX_BODY_SIZE` (128M, counted after decoding too) gets `413`, a `Content-Length` that is not one number
`400` on any request. A body with `Content-Encoding` is stored decoded, headers as sent: gzip, deflate and zlib
(ext-zlib), br (ext-brotli), zstd (ext-zstd). Any other coding, one without its extension, or a value that names no
coding (`utf-8` on a plain body) is stored as sent, raw bytes; a module that takes such a request (Sentry, Ray,
profilers, OTLP, MCP...) answers `415` with `Accept-Encoding` naming what Trap decodes. A corrupted or cut body gets
`400`, except a cut `br` one, kept as far as it decodes; a zstd frame declaring more content or a window over the
limit gets `413`.
`Transfer-Encoding` may list `gzip`, `x-gzip`, `deflate` (ext-zlib) before `chunked`; another transfer coding gets
`501`, and one that doesn't end with `chunked` gets `400`. An event keeps the first 128 KiB of a body, the web UI's
feed the first 32 KiB: a cut body has `request.body_truncated` and the whole size in `request.body_size`, and the
UI marks the card «cut» with the whole size; its cURL copy and raw request hold only that start, opened by a comment
line that says so. A url-encoded or multipart form leaves `request.body` empty and puts its fields in
`request.post` under the same limits for names and values together and 1000 fields at most: the field at the limit is cut, the later ones dropped, with
`request.post_truncated`; a url-encoded body over 4 MB stays an unparsed `request.body`, cut as any body, with an
empty `request.post`. Uploaded files are kept whole; `request.files` lists the first 20, each name and media type cut
to 1 KiB, with `request.files_truncated` when any of it is cut. A cut doesn't split a UTF-8 character.

## Web UI: logs, filters, the request of a trace

With `--ui` the user reads Monolog records, Sentry logs and OTel logs on one Logs page (`/logs`), and traces of
both sources on the Traces page (`/traces`). The Logs page reads `GET /api/logs` of the HTTP API: one stream, newest first, with one level vocabulary (`trace` … `fatal`;
Monolog's `WARNING` is `warn`, `CRITICAL` and above `fatal`) and the filters `source`, `level` (comma lists; an
unknown value is `400`), `channel`, `service`, `trace_id`, `span_id`, `search` (all words in the message or a string
or number value of context, extra or attributes, not keys; `"quoted phrase"`), `project`, `window`, and Trap's own
`since` (a cursor of `GET /api/events/cursor`, see [tests.md](tests.md)), repeated `project`, `match` and
`order=oldest`; each line has Trap's own float `time`;
`/api/logs/facets` and `/api/logs/histogram` count them. Read the same stream yourself with `logs_list`, see
[mcp.md](mcp.md#logs).
A filter bar narrows every feed by the values Trap takes from the events; the MCP tools filter by event fields
instead:

- `monolog`: channel, level, host from `extra.hostname` (Monolog's `HostnameProcessor`);
- `sentry`: host (`server_name`), environment, release, level, the logger as the channel, the user (email, username,
  ID or IP address), tags;
- `ray`: host of each payload's `origin`; `profiler`: host (`hostname`) and tags;
- `var-dump`: host of the request the dump was made in, none from the CLI; `http-dump`: host of the `Host` header.

An event joins the request view of a Sentry or OpenTelemetry trace by the trace ID: `trace_id` in `extra` or `context`
of a Monolog record, or a `sentry-trace`, `traceparent` or `X-Trace-Id` header on an HTTP dump or a mail. To show the
logs, mails and webhooks of one request beside its spans, put the trace ID there.

## Events updated in place

A replace key turns a stream of reports into one event that holds the latest: the event of the same project, type
and key is updated, keeps its UUID and pin, and `events_list` with `since` lists it again at each update. The key
comes from the `X-Buggregator-Replace-Key` header of any HTTP request or email; `replace_key` at the top of a
Ray request or of an HTML page's JSON body (the header wins), in `context`, `extra` or at the top of a Monolog
record, or as a Sentry tag (wins over the header). Dumps take none. `"is_sticky": true` at the top of a Monolog
record, Ray request, Sentry event or HTML page's JSON body keeps it on top of the UI list. `events_list` shows
them as `replace_key`, `is_sticky: true`, and a pin as `is_pinned: true`; the header line of `event_get` names the
key and says `sticky`, `pinned`. The
UUID the update came with leads to the same event in `event_get`.

## Verify side effects

To check what a scenario sends out, rather than to debug it: point the channels at Trap, take a cursor, run the
scenario, then list everything since the cursor and compare with what should happen:

- One mail to the customer: `{"since": "<cursor>", "type": "smtp"}` returns exactly one event, its `to` field is the
  customer, and `event_get` shows the expected subject and links.
- No error reported: `{"since": "<cursor>", "type": ["sentry", "monolog"], "where": {"level": ["error", "critical"]}}`
  returns no events.
- The webhook went out once, with the right payload:
  `{"since": "<cursor>", "type": "http-dump", "where": {"path": "/hooks/*"}}`.

Nothing leaves the machine meanwhile: the mails, the reports and the requests stop at Trap.

## Check the wiring

`vendor/bin/trap test` sends a sample of every kind of data Trap takes to port 9912 (`-p` for another) and exits
with an error when Trap refuses a part. When its events arrive and the application's don't,
look at the settings of the application, not at Trap.
