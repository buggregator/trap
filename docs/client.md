# Client

The client reads what an application sent to Trap from PHP code: a test asserts on the mail it sent, waits for the
dump of a worker, reads a log record. It talks to the [HTTP API](http-api.md) of Trap, which every port of Trap
answers, and needs no other package.

```php
$api = trap()::client();      // a client of the Trap at TRAP_URL, or http://127.0.0.1:8000
$trap = trap()::serve();      // or a Trap of the suite's own, on a free port
$api = $trap->client();
```

The client covers events (dumps, Monolog records, Sentry events, mails, HTTP dumps, profiles), traces of Sentry
and OpenTelemetry, and the log lines of every source. It reads the routes Trap adds to the API of Buggregator Server,
so it reads Trap only: a Buggregator Server answers it as an [unsupported server](#errors).

The client is `Buggregator\Trap\Client\Api`, and `trap()::serve()` returns `Buggregator\Trap\Client\Api\Process`. The
classes the client returns live under `Buggregator\Trap\Client\Api\`: `Mark`, `Page`, `WaitResult` and `ServerInfo`
there, the events in `Event\`, the traces in `Trace\`, the log lines in `Log\`, the exceptions in
`Exception\`.

- [Connecting](#connecting)
- [Starting Trap from tests](#starting-trap-from-tests)
- [Marks](#marks)
- [Waiting for events](#waiting-for-events)
- [Queries](#queries)
- [Events](#events)
- [Clearing events](#clearing-events)
- [Traces](#traces)
- [Log lines](#log-lines)
- [Timeouts](#timeouts)
- [Errors](#errors)

## Connecting

```php
$api = trap()::client();                                    // from the environment
$api = trap()::client('http://127.0.0.1:8000', timeout: 10.0);
```

| Argument   | Else       | Default                 |
| ---------- | ---------- | ----------------------- |
| `$url`     | `TRAP_URL` | `http://127.0.0.1:8000` |
| `$timeout` |            | `5.0` seconds           |

The URL is the root of the API: any port of Trap, as the HTTP API answers on every port unless
[`--api`](http-api.md#port) keeps it to one. A path in it prefixes the routes, as behind a reverse proxy
(`https://dev.test/trap`); a query or a fragment is refused. The API asks for no token.

The variable is read from `$_SERVER`, then `$_ENV`, then `getenv()`, so a `.env` loader or the `<env>` of a test
config sets it too. An empty variable counts as unset.

`trap()::client()` without arguments returns one client for the whole process, built from the variable as it is at
the first call: a variable changed later reaches only a client built with arguments. With any argument, even one
equal to its default, it builds a new client on each call.

```bash
vendor/bin/trap -p8100
TRAP_URL=http://127.0.0.1:8100 vendor/bin/testo
```

`trap()::client()` does not connect: a test builds the client in its setup, before Trap is up. The first call that needs
the server reads `GET /api/settings` and checks `api.version`, the version of the API's contract, once per client:
before it, a route the server has not would be an [HTTP dump](http-dump.md) there.

`isReady()` tells whether the server answers. A test that starts Trap polls it:

```php
$deadline = microtime(true) + 10;
while (!$api->isReady()) {
    microtime(true) < $deadline or throw new RuntimeException('Trap did not start.');
    usleep(100_000);
}
```

- It returns `false` only while the server can't be reached: the connection is refused, reset or timed out, the
  host or network is unreachable or a name lookup fails for now, as while a CI network comes up, no answer comes
  within the timeout, or a proxy in front of it answers `502`, `503` or `504`. PHP tells a failed name lookup by
  its message only, so one that fails for now is known from the English messages of Linux, Alpine, macOS and BSD;
  elsewhere, as on Windows, it throws as a host name that is not known.
- It throws when waiting can't help: `ConnectionFailed` for a host name that is not known, a TLS failure, or another
  status than `200` and `404`; `ProtocolError` for a page that is no JSON; `UnsupportedServer` for a `404`, as of a
  Trap before 1.31 without `--ui` or a port the API is kept off, or for another `api.version` than `1`, as of a
  Buggregator Server.
- It reads the settings each time it is called, so after Trap restarts it tells.

`$api->server()` gives the `version` of Trap and the `apiVersion` of its API.

The client and Trap of one release always match: the client ships in the same package.

## Starting Trap from tests

`trap()::serve()` starts a Trap of the test suite's own and returns its `Api\Process`, which gives a client of it
and stops it. It works from any test framework:

```php
$trap = trap()::serve(logger: $logger);         // a free port; waits until the HTTP API answers
$api = $trap->client();                         // the same Api on every call

// point the application at $trap->host:$trap->port (from a container: the host as it sees it), then run the tests

$trap->stop();                                  // or drop the object: the destructor stops Trap too
```

Trap listens on one port, `$trap->port`, and takes every kind of traffic there: dumps, Monolog, mails, Sentry,
OpenTelemetry, HTTP dumps, and the [HTTP API](http-api.md) at `$trap->url`, as `http://127.0.0.1:52123`. It runs
with no sender but the API one, without the web UI and without the MCP server unless asked for: `mcp: true` adds it at
`$trap->mcpUrl`, `$trap->url` with `/mcp`, as for a coding agent that reads the same Trap.

| Argument          | Default                 | Meaning                                                                                  |
| ----------------- | ----------------------- | ---------------------------------------------------------------------------------------- |
| `$port`           | a free one              | The port to listen on                                                                    |
| `$host`           | `127.0.0.1`             | The host the port listens on; `0.0.0.0` lets containers reach it, the client stays local |
| `$token`          | none                    | The token the MCP server asks for, with `$mcp` only; the HTTP API asks for none          |
| `$senders`        | none                    | More [senders](senders.md), as `['console']` to see what came; not `ui` or `xdebug`      |
| `$ui`             | `false`                 | Turns on the [web UI](web-ui.md) on the same port                                        |
| `$mcp`            | `false`                 | Turns on the [MCP server](mcp.md) at `/mcp` of the same port                             |
| `$options`        | none                    | More options of [`trap run`](cli.md#run), as `['--xdebug=9013']`                         |
| `$env`            | none                    | Variables to add to the inherited environment; `null` removes one                        |
| `$command`        | `PHP_BINARY` and `trap` | What runs Trap, before the options                                                       |
| `$outputFile`     | a temporary file        | Where Trap's output goes; a file given here is kept                                      |
| `$logger`         | none                    | A PSR-3 logger that gets the output at debug level when Trap stops                       |
| `$startTimeout`   | `10.0` seconds          | How long to wait for the HTTP API to answer, per port tried                              |
| `$timeout`        | `5.0` seconds           | The timeout of the client                                                                |
| `$stopWithParent` | `true`                  | Trap stops by itself once this process ends, however it ends                             |

- `trap` is the one of the Composer bin directory of the running tool, as `vendor/bin/trap` next to
  `vendor/bin/testo`, else the `bin/trap` of the package, or Trap's own phar. A PHP that is no CLI, as phpdbg, runs
  it as `php` of `PATH` instead of `PHP_BINARY`; Trap's micro binary runs by itself. A package inside the phar of
  another tool has no script to run: `serve()` asks for `$command`.
- The client connects to `127.0.0.1` when `$host` is `0.0.0.0` or `localhost`, and to `::1` when it is `::`. Trap
  listens on IPv4 for a name, and a client that tried `::1` first would wait for it to fail. `$trap->host` is that
  address without brackets, for an application on this machine; for `::` `127.0.0.1` reaches Trap as well. An
  application in a container needs the host as the container sees it, as `host.docker.internal`.
- Trap inherits the environment of the tests. `serve()` sets the ports, hosts and token from its arguments, and
  refuses them in `$env`: `TRAP_TCP_PORTS`, `TRAP_TCP_HOST`, `TRAP_MCP_PORT`, `TRAP_MCP_HOST`, `TRAP_MCP_TOKEN`,
  `TRAP_UI_PORT`, `TRAP_UI_HOST`, `TRAP_API_PORT`, `TRAP_API_HOST`, `SHELL_VERBOSITY`, `TRAP_LIFELINE`; inherited ones
  are dropped, the UI and MCP ones too when `$ui` or `$mcp` is off. A `$token` without `$mcp` is refused. It refuses `-p`, `--port`, `--mcp`, `--ui`, `--api`, `--lifeline`, `-s`, `--sender`, `-q`, `--quiet`,
  `--silent` in `$options`, `-p` and `-s` in a group of short options too, as `-vp1025`, and a group that starts with
  `-q`, as `-qv`; and the `ui` and `xdebug` senders in `$senders`: each would listen on a port of its own. It sets
  `XDEBUG_MODE=off` unless `$env` names it, so a debug session or coverage of the suite does not hold Trap up; Trap
  then picks up [Xdebug profiles](profiles.md) and [traces](xdebug-traces.md) only from `TRAP_XDEBUG_PATH` and
  `TRAP_XDEBUG_TRACE_PATH`, which `$env` can set. It sets `XDEBUG_PROXY_ENABLED=false` unless `$env` names it, so an
  inherited one does not open the [Xdebug debugger](xdebug.md)'s port; `--xdebug=<port>` in `$options` or
  `XDEBUG_PROXY_ENABLED=true` in `$env` still does.
- `serve()` throws `StartFailed` with Trap's output when the port is taken, Trap exits, does not answer within
  `$startTimeout`, another server answers on the port, or Trap does not take the lifeline. It binds the port for a
  moment before it starts Trap, so a port another process listens on or holds bound fails at once,
  `Port <port> is taken: <reason>.` with no output, as does a port in a range Windows reserves; outside Windows a
  socket that sets `SO_REUSEADDR` and does not listen passes. For `0.0.0.0` it binds `127.0.0.1` as well, for `::`
  both `::1` and `127.0.0.1`. Windows and macOS are the exception for a process that listens on the wildcard address,
  as Docker Desktop or a Trap on `0.0.0.0`: a bind of `127.0.0.1` passes beside it, and the Trap started then takes
  the local traffic of that process. A host that binds no port, as an address of no interface or an unknown name, or a
  port the OS refuses outside Windows (as one below 1024 without root on Linux and macOS), fails as
  `Unable to bind <host>:<port>: <reason>.`, or `Unable to find a free port on <host>: <reason>.`. A free port it
  picks and loses to another process before Trap takes it, it replaces, twice at most, as it does when Trap prints
  `Can't listen on port <port>: <reason>`; a fixed `$port` taken so fails at once.
- Trap's output tells `serve()` that Trap took the port, so a `$command` passes it on. The lifeline token goes as the
  `--lifeline=<token>` option, so a wrapper passes it on with the others. Outside Windows `stop()` signals the started
  process only: a wrapper script hands the signal on, as with `exec`.
- `stop()` ends the process, on Windows with its child processes, and does nothing the second time, or in a child
  process the suite forked. A suite that dies of a fatal error stops it too. `output()` gives what Trap printed,
  without color codes; `isRunning()` tells whether it still runs, in a forked child by whether the process lives
  and its HTTP API answers. One object owns the process: it can't be cloned.
- With `$stopWithParent`, Trap stops by itself when the suite ends without `stop()`, as when it is killed by
  `SIGKILL`, the stop button of an IDE or a cancelled CI job, which runs no code of the suite. Trap runs with a random
  token in `--lifeline`; as soon as it listens, `serve()` opens a connection to it, the lifeline, presents the token
  and keeps the connection open. Trap exits with code 0 once it closes, printing
  `The process that started Trap is gone: stopping.`; the OS closes the connection however the suite dies. The senders
  get about a second for what Trap got just before: a remote server that does not answer can delay the exit, and one
  unreachable misses the last frames. A Trap that gets no lifeline within 60 seconds of its start stops too, printing
  `No lifeline came within 60 s: stopping.`, so a suite killed before it opened the lifeline leaves no Trap behind
  either. A child process the suite forked holds a copy of the connection, so Trap runs until the last of them ends;
  so does a process the suite starts after `serve()`, as an application server, on Windows and macOS, and on Linux
  before PHP 8.4, where the lifeline socket can't be kept from it with `SOCK_CLOEXEC`, or when that socket can't be
  opened and a plain one is used. An older Trap refuses `--lifeline` and exits, which fails the start with its output;
  so does a Trap that does not take the lifeline within `$timeout`, as one a `$command` runs without passing
  `--lifeline` on. With `stopWithParent: false` a suite killed outright leaves its Trap running on the port: find it
  with `lsof -i :<port>`, or `netstat -ano | findstr :<port>` on Windows, and end it.
- Trap inherits what the suite had open when it started, sockets included: a port the suite listened on then
  stays held until Trap stops.

A plugin of a test framework can use a Trap that already runs, as one started by hand, and start its own only
when none answers. `isReady()` is `false` when nothing listens, and throws when something else answers there:

```php
use Buggregator\Trap\Client\Api\Exception\ApiException;

$api = trap()::client();                        // TRAP_URL, or http://127.0.0.1:8000
try {
    $running = $api->isReady();
} catch (ApiException) {
    $running = false;                           // an older Trap, or another server, holds the port
}
$trap = $running ? null : trap()::serve(logger: $logger);  // on a free port of its own
$api = $trap?->client() ?? $api;
```

## Marks

A test takes a mark, runs the code, and reads or waits for what came after the mark:

```php
$mark = $api->mark();

$checkout->placeOrder($order);

[$mail] = $api->events()->since($mark)->type('smtp')->waitFor();
```

- `mark()` takes the cursor of now of the events, the traces and the logs: one request of
  [`GET /api/events/cursor`](http-api.md#cursors), whose cursor holds the place in all of Trap's stores.
- `$api->events()->mark()`, `$api->traces()->mark()` and `$api->logs()->mark()` take the same cursor, a string.
- `since()` takes a `Mark`, of which each query takes the cursor of its stream, or the `cursor` of an earlier page.
- A query without `since()` reads all Trap holds. A wait without `since()` takes the mark first, when the wait
  starts: what is sent before that is missed, so take the mark before the code runs.

## Waiting for events

```php
$events = $api->events()->since($mark)->type('smtp')->where(['to' => 'ann@example.com'])->waitFor();
```

`waitFor()` returns once the events came, without polling: each request of
[`GET /api/events/wait`](http-api.md#waiting-for-events) waits on the server until something changes.
It returns a list of `Event`, and throws `WaitTimeout` when the time runs out.

| Argument   | Default             | Meaning                                                              |
| ---------- | ------------------- | -------------------------------------------------------------------- |
| `$count`   | `1`                 | The number of distinct events to wait for                            |
| `$timeout` | the client's, `5.0` | Seconds; `0` reads what has already arrived; above 50, several waits |
| `$until`   | none                | `fn(Event $e): bool`: turns down the events it returns `false` for   |

```php
use Buggregator\Trap\Client\Api\Event\Event;

$events = $api->events()->since($mark)->type('monolog')
    ->waitFor(count: 2, timeout: 20, until: fn(Event $e): bool => $e->fields['channel'] === 'payments');
```

- An event updated in place by its `replaceKey` comes again, and each version goes through `$until`: passing, it
  replaces the older version among the matched events; failing, the event leaves the matched ones for the rejected
  ones. An event counts once.
- The result is what arrived. An event deleted after it came stays in it.
- The timeout is a soft deadline: a request in flight runs to its end. Past the deadline, the events already stored
  are read on without waiting, 50 a request of the list, while the answers bring events and say there are more, as
  with `$until` turning events down or a `$count` above 50. The reading on starts no request after the client's
  timeout, so the wait runs over its deadline by at most the request in flight and the client's timeout.

A `WaitTimeout` tells what came:

```php
use Buggregator\Trap\Client\Api\Exception\WaitTimeout;

try {
    $api->events()->since($mark)->type('smtp')->waitFor(count: 2);
} catch (WaitTimeout $e) {
    $e->matched;      // list<Event>: the events that passed, fewer than asked
    $e->rejected;     // list<Event>: the events `until` turned down
    $e->getMessage(); // what was waited for and what came, one line per event
    $e->describe();   // plus the events since the mark, matching or not: one more request
}
```

`describe()` reads one page: at most 50 events, and says "more than 50" when there are more.

```text
Waited 5 s for 2 events matching {"type":"smtp"} since the cursor 2026-12-30T10:00:00.123456Z~1a2b3c4d.12.3.40: 1 matched.
Matched:
  - smtp 0b9e4a1c-...: Order confirmed from shop@example.com to ann@example.com
```

`wait()` is one request of the wait with no exception: it returns a `WaitResult` with `items`, `cursor`, `hasMore`
and `timedOut`. Its `$timeout` is 0 to 50 seconds; the client's timeout by default, cut to 50. A timeout of 0 reads
the list instead, as the wait of the API takes none.

To assert that nothing came, wait a moment and check that the wait got nothing:

```php
Assert::same($api->events()->since($mark)->type('smtp')->wait(timeout: 1)->items, []);
```

Trap stores what it receives on its own loop, so an event sent just before a check may not be listed yet: an
`all()` right after the code finished races with delivery.

## Queries

`$api->events()` returns a query. Each method returns a new query, so a query can be kept and narrowed:

```php
$errors = $api->events()->since($mark)->type('monolog', 'sentry');
$payments = $errors->where(['channel' => 'payments']);
```

| Method                     | Matches                                                                                                                  |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `type(...$types)`          | Events of any of these types: `var-dump`, `smtp`, `monolog`, `sentry`, `http-dump`...                                    |
| `project(...$projects)`    | Events of any of these projects; `default` for those sent without one                                                    |
| `where($fields)`           | Events whose [fields](http-api.md#event-summary-fields-and-conditions) match all of these; `*` stands for any characters |
| `search($words)`           | Events whose summary or text holds all the words, in any order and case                                                  |
| `match($pattern)`          | Events whose summary or text matches the PCRE pattern, without delimiters, in any case                                   |
| `from($time)`, `to($time)` | Events caught from or until the time                                                                                     |

- A time is a timestamp above 0, a `DateTimeInterface`, ISO 8601 as `2026-12-07` or `2026-12-07T10:00:00` (UTC
  without an offset, or with `Z` or `+02:00`), or a duration back from now: `30s`, `5m`, `2h`, `1d`, `1w`. A date
  alone is the start of its day as `from()` and the end of it as `to()`; a time is that instant. The client sends every time as a timestamp,
  a duration counted back from the start of the method that calls the server, fixed for all its requests.
- A filter Trap would refuse fails at once with `InvalidArgumentException`: an empty list or string, a search
  without words, an empty `where`, an empty string, a boolean or `null` in `where`, `type('*')` (leave `type()` out
  for any type), a date that does not exist, `5M`.
- A number in `where()` matches the field written as that number: `200` or `0.5`.
- A condition only narrows a query. Another `where()` adds its fields, and an event must match all of them. A
  condition given again throws `LogicException`, as it would replace the first one and widen the query: a second
  `type()`, `project()`, `search()` or `match()`, `from()` or `to()`, or a `where()` field held already. Build a new
  query from `$api->events()` for another one.

The other methods shape the answer:

| Method                 | Does                                                                                                       |
| ---------------------- | ---------------------------------------------------------------------------------------------------------- |
| `newest()`             | The latest events first; the default is the oldest first                                                   |
| `withText($maxLength)` | Adds the text of each event, cut at 100 to 50 000 characters, 2 000 by default: one more request per event |
| `limit($limit)`        | The most events of a page: 1 to 200, 50 by default                                                         |

Then a terminal method calls the server:

| Method      | Returns                                                             |
| ----------- | ------------------------------------------------------------------- |
| `page()`    | `Page`: `items`, `cursor`, `hasMore`: one request                   |
| `all()`     | Every matching event, oldest first, each once at its latest version |
| `first()`   | The first matching event, the latest with `newest()`, or `null`     |
| `mark()`    | The cursor of now, a string                                         |
| `wait()`    | `WaitResult`: one request of the wait                               |
| `waitFor()` | A list of `Event`; see [Waiting for events](#waiting-for-events)    |
| `clear()`   | `ClearResult`; see [Clearing events](#clearing-events)              |

A terminal method refuses with `LogicException` what it can't send: `all()` takes no `newest()` (its `limit()` is
the page size), `first()` no `limit()`, `wait()` and `waitFor()` neither `newest()` nor `limit()`, and `clear()` no
`newest()`, `limit()` or `withText()`.

## Events

An `Event` has the fields of [`GET /api/events`](http-api.md#lists): `uuid`, `type`, `project`, `timestamp` (Unix
seconds, float), `isPinned`, `isSticky`, `replaceKey`, `summary`, `fields`, and `text` with `withText()`: the text of
`read()` without its header line, or `null` for an event gone before its text was read.

```php
$event->read();        // the text of the event: a header line, the summary, an empty line, the body
$event->read(1_000);   // cut at 1 000 characters
$pinned = $event->pin();   // a new Event: a clear keeps it
$event->unpin();
$event->delete();
```

- `pin()` and `unpin()` return the same event with the `uuid` and `isPinned` Trap answered: the UUID the event is
  stored under, another one only for an event reached by the UUID an update in place came with; the other fields,
  and a payload read already, stay as they were read. The object they are called on keeps its old
  `isPinned`.
- `delete()` of an event gone already throws `NotFound`.
- `$api->event($uuid)` reads one event by its UUID and throws `NotFound`; `$api->findEvent($uuid)` returns `null`
  instead. A UUID of other characters than hex digits and dashes is `NotFound` without a request: Trap
  would take that path for an HTTP dump.
- An event calls Trap through the client it came from, with its timeout. A dump of an event shows its data only.

### Payload and assets

`$event->payload()` reads the event as the web UI gets it: `data`, the payload of the event type, and `assets`, its
files: the attachments of a mail, the files uploaded with a request, the raw bytes no protocol took.

```php
[$mail] = $api->events()->since($mark)->type('smtp')->waitFor();
$payload = $mail->payload();

$payload->data['subject'] ?? null;       // the shape the web UI reads for the type; null when omitted
foreach ($payload->assets as $asset) {
    $asset->name;                        // invoice.pdf
    $asset->mimeType;                    // application/pdf, or null when none was sent
    $asset->size;                        // bytes
    $pdf = $asset->read();               // the bytes
}
```

- An event reads its payload once. `$api->event()`, `findEvent()` and `LogLine::event()` read it with the event, so
  their `payload()` makes no call.
- A payload whose JSON is larger than 1 MiB comes without `data`: `data` is `null`, and `omitted` tells why
  (`reason` `too_large`, `size` and `limit` in bytes). The assets are still there, and `$event->read($maxLength)`
  gives the text, cut at that length. A mail's payload holds its raw source, attachments included, so a mail with
  about 750 KiB of attachments comes without `data`: its `fields` keep the subject and the addresses.
- An asset's `uri` is the path of its bytes, `/api/event/{uuid}/assets/{asset}`; a link of the web UI to an asset in
  `data`, as an attachment in the HTML of a mail, is that path too.
- `$asset->read()` reads the bytes on each call, within the client's timeout, and holds them in memory: a read of
  tens of MiB needs a `memory_limit` to match, and maybe `$api->withTimeout()`. The asset of an event deleted, or
  updated in place, since the payload was read throws `NotFound`: an update brings assets of its own.

## Clearing events

```php
$api->events()->since($mark)->type('var-dump')->clear();   // ClearResult: removed, keptPinned
$api->events()->clear(all: true);                          // every event but the pinned ones
$api->events()->clear(all: true, includePinned: true);
```

- A query without `since()` and without a filter is refused unless `all: true`, so a forgotten filter does not wipe
  the store; `all: true` with a filter is refused too.
- A clear is one request of [`DELETE /api/events`](http-api.md#changing-events), with the filter of the query.

## Traces

`$api->traces()` is a query of the traces Trap caught from Sentry SDKs and OpenTelemetry exporters, one row per
trace ID. A trace comes in parts, an SDK sends its spans in batches, so a test waits for the filter that says the
trace is whole, and checks the rest in `until`:

```php
use Buggregator\Trap\Client\Api\Trace\TraceTree;

$mark = $api->mark();

$client->request('POST', '/checkout');

[$tree] = $api->traces()->since($mark)->name('POST /checkout')->hasRoot()
    ->waitFor(until: fn(TraceTree $t): bool => count($t->findAll(op: 'db.sql.*')) >= 3);
```

| Method                     | Matches                                                                               |
| -------------------------- | ------------------------------------------------------------------------------------- |
| `traceId(...$ids)`         | These traces; a trace ID in any case                                                  |
| `project(...$projects)`    | The part of each trace sent to these projects                                         |
| `source($source)`          | Traces with a part from `sentry` or `otel`                                            |
| `hasErrors()`              | Traces with a failed span, a Sentry error or an error log line                        |
| `nPlusOne()`               | Traces with a group of repeated queries                                               |
| `service(...$services)`    | Traces with a part of these services; `*` stands for any characters                   |
| `name($pattern)`           | Traces whose root is named so, as `GET /api/*`                                        |
| `minDurationMs($ms)`       | Traces that last this long or longer                                                  |
| `spans(...$conditions)`    | Traces where each condition is met by a span; see [Span conditions](#span-conditions) |
| `minSpans($count)`         | Traces of at least this many spans and transactions                                   |
| `hasRoot($hasRoot = true)` | Traces whose root transaction has arrived: the service is done with the request       |
| `search()`, `match()`      | Traces whose spans hold the words, or match the pattern                               |
| `from($time)`, `to($time)` | Traces last changed from or until the time                                            |

`newest()` and `limit()` (1 to 100, 20 by default) shape a page, and the terminal methods are those of events but
`clear()`. `page()`, `all()`, `first()` and `wait()` return `Trace` rows; `waitFor()` returns `TraceTree`s.

- A `Trace` row has the fields of [`GET /api/traces/find`](http-api.md#trace-lists-of-the-mcp-tools): `traceId`, `transactionId`, `transactionName`, `op`, `status`,
  `rootStatus`, `timestamp`, `updatedTimestamp`, `durationMs`, `services`, `sources`, `projects`, `spanCount`,
  `errorCount`, `failedSpans`, `exceptions`, `errorLogs`, `nPlusOneCount`. `$row->tree()` reads its spans,
  `$row->read()` its text, as a reader sees it.
- `$api->trace($traceId)` reads one tree and throws `NotFound`; `$api->findTrace($traceId)` returns `null` instead. An ID
  of other characters than letters, digits, `_` and `-` is `NotFound` without a request.
- A tree holds at most 2 000 spans, the earliest first, by default; `tree(maxSpans: 100)` and
  `trace($id, maxSpans: 100)` take fewer. A tree cut there has `spansOmitted`.
- With one `project()`, the rows and the trees of a query hold the part of each trace sent to that project; with
  several, a tree holds the whole trace.

### Waiting for a trace

`waitFor()` waits with `GET /api/traces/find/wait`, then reads the tree of each trace that came with
[`GET /api/traces/{id}/spans`](http-api.md#one-trace), and hands it to `until`. A trace comes again whenever it changes, as when more spans arrive, and each version goes through `until`:
a check over a growing trace passes once the trace has grown enough. A trace pushed out or cleared before its tree
was read leaves the result. The rest is as in [Waiting for events](#waiting-for-events), with the reads of the trees
on top of the overrun.

### Trace trees

A `TraceTree` has `traceId`, `durationMs`, `transaction` (the root, `null` while none has arrived), `summary`,
`spans`, `nPlusOne`, `relatedErrors`, `relatedLogCount` and `spansOmitted`.

```php
$tree->find(op: 'db.sql.query', description: 'SELECT * FROM orders*');   // the first match, or null
$tree->findAll(serviceName: 'billing');          // every match
$tree->rootSpan();                               // the root as a span, or null while none has arrived
$tree->byId($spanId);                            // a span, the root included, or null
$tree->children($span);                          // the spans under a span
$tree->errors();                                 // the failed spans, the root first when it failed
```

- The lookups return `Span`s and look at the root transaction too, first, as a `Span`: the span of the root's ID
  when the trace has one, else a span built from `transaction`, with `isTransaction`, the root's name as its
  `description`, `startOffsetMs` 0 (`null` when the root's start is unknown), the transaction's `parentSpanId`,
  `isError` and `attributes`, and no peer. That built span is not in `spans`, which stays as Trap sent it.
- `find()` and `findAll()` match the whole value in any case, `*` standing for any characters, as the `spans`
  filter does.
- A `Span` has `spanId`, `parentSpanId`, `op`, `description`, `status` (as sent), `startOffsetMs`, `durationMs`,
  `isError`, `source`, `serviceName`, `attributes`, `isTransaction`, `transactionId`, `peerType`, `peerAddress`. A
  transaction of another service, where a request entered it, is a span with `isTransaction`.
- A `Transaction` has `id`, `transactionName`, `op`, `status`, `timestamp`, `endTimestamp`, `durationMs`,
  `sources`, `spanId`, `source`, `serviceName`, `profileUuid`, `isError`, `parentSpanId` (not `null` when the root
  continues a remote call) and `attributes`.
- `summary` holds the `status` and the counts of the row; `nPlusOne` the groups of repeated queries (`query`,
  `count`, `totalMs`, `origin`, `spanIds`); `relatedErrors` the Sentry errors (`uuid`, `spanId`, `exceptionType`,
  `exceptionValue`, `frame` with `file`, `line`, `function`), the newest first.

### Span conditions

`spans()` takes `SpanCondition`s, or their arrays by the keys of the [trace filter](mcp.md#trace-filter). A trace matches when each condition is
met by a span of it; another `spans()` adds its conditions.

```php
use Buggregator\Trap\Client\Api\Trace\SpanCondition;

$api->traces()->since($mark)->spans(
    new SpanCondition(op: 'http.server', description: 'POST /checkout'),
    ['op' => 'db*', 'attributes' => ['db.system' => 'mysql']],
);
```

| Field                         | Matches                                                                |
| ----------------------------- | ---------------------------------------------------------------------- |
| `op`                          | The operation, as `db.sql.query`                                       |
| `description`                 | The SQL or the URL of a Sentry span; the name of an OpenTelemetry span |
| `serviceName`, `service_name` | The service                                                            |
| `source`                      | `sentry` or `otel`                                                     |
| `peerType`, `peer_type`       | What the span called: `db`, `http`, `cache`, `queue`, `unknown`        |
| `isError`, `is_error`         | `true` for a failed span, `false` for another                          |
| `attributes`                  | A map: each attribute given must match                                 |

A value is a string, matched in any case with `*` for any characters, a number, or a list of them, matched when
any matches; `isError` takes one boolean. A condition takes one field at least.

## Log lines

`$api->logs()` is a query of the log lines of every source in one stream: Monolog records, Sentry logs and
OpenTelemetry logs.

```php
$errors = $api->logs()->since($mark)->traceId($traceId)->level('error', 'fatal')->waitFor();
```

| Method                     | Matches                                                                      |
| -------------------------- | ---------------------------------------------------------------------------- |
| `source(...$sources)`      | Lines of `monolog`, `sentry`, `otel`                                         |
| `level(...$levels)`        | Lines of `trace`, `debug`, `info`, `warn`, `error`, `fatal`                  |
| `channel($channel)`        | Monolog records of this channel, as sent                                     |
| `service($service)`        | Sentry and OpenTelemetry logs of this service, as sent                       |
| `traceId($id)`             | Lines of this trace, in any case: the logs of one request                    |
| `spanId($id)`              | Lines of this span; Monolog records have none                                |
| `project(...$projects)`    | Lines of these projects                                                      |
| `search()`, `match()`      | Lines whose message or attribute values hold the words, or match the pattern |
| `from($time)`, `to($time)` | Lines made from or until the time; a line without a time is left out         |

- A Monolog `NOTICE` is `info`, `WARNING` is `warn`, and `CRITICAL`, `ALERT` and `EMERGENCY` are `fatal`.
- `limit()` takes 1 to 200, 100 by default, and a request of the wait takes up to 100 lines.
- `newest()` sorts a `page()` by the time a line was made, the newest first; `first()` and `all()` refuse it.
- `page()` returns a `LogPage`, which adds `total`: the lines that match the filter and came after `since`, whatever
  the limit.

A `LogLine` has `source`, `id`, `level`, `levelName` (as sent), `body`, `channel`, `serviceName`, `traceId`,
`spanId`, `timestamp` (Unix seconds, float, or `null`), `project`, `attributes` (`context` and `extra` of a Monolog record). `$line->event()` reads the
`Event` of a Monolog record; it is `null` for a Sentry or OpenTelemetry log, and for a record whose event is gone.

## Timeouts

One timeout per client, 5 seconds by default: how long the client waits for an answer beyond the time Trap is
asked to spend, and the default length of a wait.

```php
$api = trap()::client(timeout: 20.0);  // a slow CI
$slow = $api->withTimeout(30.0);       // another client for some calls; $api keeps its timeout
```

- `withTimeout()` copies share the settings read, so a copy reads them no more.
- The queries, events, assets, trace rows and log lines a client returns call with its timeout.
- A request holds the PHP process until it is answered, a wait included: requests of parallel fibers run one after
  another.

## Errors

Every exception of the server or the connection implements `Buggregator\Trap\Client\Api\Exception\ApiException`.

| Exception           | When                                                                                                        |
| ------------------- | ----------------------------------------------------------------------------------------------------------- |
| `ConnectionFailed`  | No connection, no answer in time, or an HTTP status the client does not read                                |
| `ProtocolError`     | An answer that is no JSON the client reads                                                                  |
| `UnsupportedServer` | No HTTP API of version `1`: a `404` to `GET /api/settings`, or another `api.version`                        |
| `RequestFailed`     | Trap refused or failed a request, `{message, code, kind}`: `method`, `path`, `parameters`, `kind`, `status` |
| `InvalidArgument`   | A parameter Trap refused, `invalid_argument`; extends `RequestFailed`                                       |
| `NotFound`          | No event, trace or asset of the ID: deleted, pushed out, or mistyped; extends `RequestFailed`               |
| `ScanIncomplete`    | `first()` with `newest()` got only pages cut by Trap's time limit; extends `RequestFailed`                  |
| `WaitTimeout`       | `waitFor()` ran out of time                                                                                 |
| `StartFailed`       | `trap()::serve()` could not bind the port (empty `output`), or its Trap failed: `output`                    |

`RequestFailed::$kind` is the [kind of the error](http-api.md#version-and-errors) Trap answered, as
`limit_exceeded` of a pattern that hits a PCRE limit; a kind the client does not know is `internal`.

A mistake in the calling code, as an empty filter, is an `InvalidArgumentException` or a `LogicException`.
