# MCP client

`Buggregator\Trap\Client\Mcp` reads what an application sent to Trap from PHP code: a test asserts on the mail it
sent, waits for the dump of a worker, reads a log record. It talks to the [MCP server](mcp.md) of a Trap started
with `--mcp` over the MCP contract Trap shares with Buggregator Server, and needs no other package.

The client covers events: dumps, Monolog records, Sentry events, mails, HTTP dumps, profiles. Traces and log lines
are to come; until then, [`call()`](#any-tool) reaches their tools.

- [Connecting](#connecting)
- [Marks](#marks)
- [Waiting for events](#waiting-for-events)
- [Queries](#queries)
- [Events](#events)
- [Clearing events](#clearing-events)
- [Timeouts](#timeouts)
- [Errors](#errors)
- [Any tool](#any-tool)

## Connecting

```php
use Buggregator\Trap\Client\Mcp;

$mcp = Mcp::create();                                          // from the environment
$mcp = Mcp::create('http://127.0.0.1:8000/mcp', token: $token, timeout: 10.0);
```

| Argument   | Else                               | Default                     |
| ---------- | ---------------------------------- | --------------------------- |
| `$url`     | `TRAP_MCP_URL`                     | `http://127.0.0.1:8000/mcp` |
| `$token`   | `TRAP_MCP_TOKEN`, as Trap reads it | none                        |
| `$timeout` |                                    | `5.0` seconds               |

The variables are read from `$_SERVER`, then `$_ENV`, then `getenv()`, so a `.env` loader or the `<env>` of a test
config sets them too. An empty variable counts as unset.

The client takes the whole URL: it does not read `TRAP_MCP_PORT` or `TRAP_MCP_HOST`, which move Trap's own
server. For a Trap on another port, point the URL at it:

```bash
vendor/bin/trap --mcp=8100
TRAP_MCP_URL=http://127.0.0.1:8100/mcp vendor/bin/testo
```

`create()` does not connect: a test builds the client in its setup, before Trap is up. The first call that needs
the server runs the MCP handshake.

`isReady()` tells whether the server answers. A test that starts Trap polls it:

```php
$deadline = microtime(true) + 10;
while (!$mcp->isReady()) {
    microtime(true) < $deadline or throw new RuntimeException('Trap did not start.');
    usleep(100_000);
}
```

- It returns `false` only while the server can't be reached: the connection is refused, reset or timed out, the
  host or network is unreachable or a name lookup fails for now, as while a CI network comes up, no answer comes
  within the timeout, or a proxy in front of it answers `502`, `503` or `504`. PHP tells a failed name lookup by
  its message only, so one that fails for now is known from the English messages of Linux, Alpine, macOS and BSD;
  elsewhere, as on Windows, it throws as a host name that is not known.
- It throws when waiting can't help: `AuthenticationFailed` for a missing or wrong token; `ConnectionFailed` for a
  host name that is not known, a TLS failure, or another status, as `404` of a Trap without `--mcp`;
  `ProtocolError` for a page that is no MCP answer;
  `UnsupportedServer` for a Trap older than the client, without the MCP contract `1`.
- It runs the handshake each time it is called, so after Trap restarts it tells.

`$mcp->server()` gives the `name`, `version`, `protocolVersion` and `contract` of the server, and `hasTool($name)`.

The client and Trap of one release always match: the client ships in the same package.

## Marks

A test takes a mark, runs the code, and reads or waits for what came after the mark:

```php
$mark = $mcp->mark();

$checkout->placeOrder($order);

[$mail] = $mcp->events()->since($mark)->type('smtp')->waitFor();
```

- `mark()` takes the cursors of now of the events, the traces and the logs: three short calls.
- `$mcp->events()->mark()` takes the cursor of the events alone, a string.
- `since()` takes a `Mark` or the `cursor` of an earlier page.
- A query without `since()` reads every event Trap holds. A wait without `since()` takes the mark first, when the
  wait starts: an event sent before that is missed, so take the mark before the code runs.

## Waiting for events

```php
$events = $mcp->events()->since($mark)->type('smtp')->where(['to' => 'ann@example.com'])->waitFor();
```

`waitFor()` returns once the events came, without polling: each call waits on the server until something changes.
It returns a list of `Event`, and throws `WaitTimeout` when the time runs out.

| Argument   | Default             | Meaning                                                             |
| ---------- | ------------------- | ------------------------------------------------------------------- |
| `$count`   | `1`                 | The number of distinct events to wait for                           |
| `$timeout` | the client's, `5.0` | Seconds; `0` reads what has already arrived; above 50, several calls |
| `$until`   | none                | `fn(Event $e): bool`: turns down the events it returns `false` for   |

```php
$events = $mcp->events()->since($mark)->type('monolog')
    ->waitFor(count: 2, timeout: 20, until: fn(Event $e): bool => $e->fields['channel'] === 'payments');
```

- An event updated in place by its `replaceKey` comes again, and each version goes through `$until`: passing, it
  replaces the older version among the matched events; failing, the event leaves the matched ones for the rejected
  ones. An event counts once.
- The result is what arrived. An event deleted after it came stays in it.
- The timeout is a soft deadline: a call in flight finishes its check on the server, up to 5 seconds in Trap. Past
  the deadline, the events already stored are read on without waiting, 50 a call, while the answers bring events
  and say there are more, as with `$until` turning events down or a `$count` above 50; a check Trap cut at its time
  limit gets one more call. The reading on starts no call after the client's timeout, so the wait runs over its
  deadline by at most the call in flight, the client's timeout, and one more server check (5 seconds in Trap).

A `WaitTimeout` tells what came:

```php
try {
    $mcp->events()->since($mark)->type('smtp')->waitFor(count: 2);
} catch (WaitTimeout $e) {
    $e->matched;      // list<Event>: the events that passed, fewer than asked
    $e->rejected;     // list<Event>: the events `until` turned down
    $e->getMessage(); // what was waited for and what came, one line per event
    $e->describe();   // plus the events since the mark, matching or not: one more call
}
```

`describe()` reads one page: at most 50 events, and says "more than 50" when there are more.

```text
Waited 5 s for 2 events matching {"type":"smtp"} since the cursor e.5f3a9c1e:12: 1 matched.
Matched:
  - smtp 0b9e4a1c-...: Order confirmed from shop@example.com to ann@example.com
```

`wait()` is one wait call with no exception: it returns a `WaitResult` with `items`, `cursor`, `hasMore` and
`timedOut`. Its `$timeout` is 0 to 50 seconds; the client's timeout by default, cut to 50.

To assert that nothing came, wait a moment and check that the wait got nothing:

```php
Assert::same($mcp->events()->since($mark)->type('smtp')->wait(timeout: 1)->items, []);
```

Trap stores what it receives on its own loop, so an event sent just before a check may not be listed yet: an
`all()` right after the code finished races with delivery.

## Queries

`$mcp->events()` returns a query. Each method returns a new query, so a query can be kept and narrowed:

```php
$errors = $mcp->events()->since($mark)->type('monolog', 'sentry');
$payments = $errors->where(['channel' => 'payments']);
```

| Method                       | Matches                                                                               |
| ---------------------------- | ------------------------------------------------------------------------------------- |
| `type(...$types)`            | Events of any of these types: `var-dump`, `smtp`, `monolog`, `sentry`, `http-dump`... |
| `project(...$projects)`      | Events of any of these projects; `default` for those sent without one                 |
| `where($fields)`             | Events whose [fields](mcp.md#filters) match all of these; `*` stands for any characters |
| `search($words)`             | Events whose summary or text holds all the words, in any order and case                |
| `match($pattern)`            | Events whose summary or text matches the PCRE pattern, without delimiters, in any case |
| `from($time)`, `to($time)`   | Events caught from or until the time                                                   |

- A time is a timestamp, a `DateTimeInterface`, ISO 8601 (UTC without an offset) or a duration back from now:
  `30s`, `5m`, `2h`, `1d`, `1w`. A duration counts back from the start of the method that calls the server, and
  stays fixed for all its calls.
- A filter Trap would refuse fails at once with `InvalidArgumentException`: an empty list or string, a search
  without words, an empty `where`, an empty string, a boolean or `null` in `where`, `5M`.
- A condition only narrows a query. Another `where()` adds its fields, and an event must match all of them. A
  condition given again throws `LogicException`, as it would replace the first one and widen the query: a second
  `type()`, `project()`, `search()` or `match()`, `from()` or `to()`, or a `where()` field held already. Build a new
  query from `$mcp->events()` for another one.

The other methods shape the answer:

| Method                 | Does                                                                |
| ---------------------- | ------------------------------------------------------------------- |
| `newest()`             | The latest events first; the default is the oldest first            |
| `withText($maxLength)` | Adds the text of each event, cut at 100 to 50 000 characters, 2 000 by default |
| `limit($limit)`        | The most events of a page: 1 to 200, 50 by default                  |

Then a terminal method calls the server:

| Method      | Returns                                                                                        |
| ----------- | ---------------------------------------------------------------------------------------------- |
| `page()`    | `Page`: `items`, `cursor`, `hasMore`: one call                                                  |
| `all()`     | Every matching event, oldest first, each once at its latest version                            |
| `first()`   | The first matching event, the latest with `newest()`, or `null`                                 |
| `mark()`    | The cursor of now, a string                                                                    |
| `wait()`    | `WaitResult`: one wait call                                                                    |
| `waitFor()` | A list of `Event`; see [Waiting for events](#waiting-for-events)                               |
| `clear()`   | `ClearResult`; see [Clearing events](#clearing-events)                                         |

A terminal method refuses with `LogicException` what it can't send: `all()` takes no `newest()` (its `limit()` is
the page size), `first()` no `limit()`, `wait()` and `waitFor()` neither `newest()` nor `limit()`, and `clear()` no
`newest()`, `limit()` or `withText()`.

A page may come empty with `hasMore` when Trap stopped a long search at its time limit; `all()` and `first()` go on
through such pages.

## Events

An `Event` has the fields of the [MCP tools](mcp.md#tools): `uuid`, `type`, `project`, `timestamp` (Unix seconds,
float), `isPinned`, `isSticky`, `replaceKey`, `summary`, `fields`, and `text` with `withText()`.

```php
$event->read();        // the text of the event: a header line, the summary, an empty line, the body
$event->read(1_000);   // cut at 1 000 characters
$pinned = $event->pin();   // a new Event: a clear keeps it
$event->unpin();
$event->delete();
```

- `pin()` and `unpin()` return the same event with the `uuid` and `isPinned` Trap answered, the UUID changed for an
  event updated in place; the other fields stay as they were read. The object they are called on keeps its old
  `isPinned`.
- `delete()` of an event gone already throws `NotFound`.
- `$mcp->event($uuid)` reads one event by its UUID and throws `NotFound`; `$mcp->findEvent($uuid)` returns `null`
  instead.
- An event calls Trap through the client it came from, with its timeout. A dump of an event shows its data only.

## Clearing events

```php
$mcp->events()->since($mark)->type('var-dump')->clear();   // ClearResult: removed, keptPinned
$mcp->events()->clear(all: true);                          // every event but the pinned ones
$mcp->events()->clear(all: true, includePinned: true);
```

- A query without `since()` and without a filter is refused unless `all: true`, so a forgotten filter does not wipe
  the store; `all: true` with a filter is refused too.
- A clear Trap cuts at its time limit goes on in more calls; `removed` and `keptPinned` add them up.

## Timeouts

One timeout per client, 5 seconds by default: how long the client waits for an answer beyond the time Trap is
asked to spend, and the default length of a wait.

```php
$mcp = Mcp::create(timeout: 20.0);  // a slow CI
$slow = $mcp->withTimeout(30.0);    // another client for some calls; $mcp keeps its timeout
```

- `withTimeout()` copies share the connection state, so a copy runs no new handshake.
- The queries and the events a client returns call with its timeout.
- A request holds the PHP process until it is answered, a wait included: requests of parallel fibers run one after
  another.

## Errors

Every exception of the server or the connection implements `Buggregator\Trap\Client\Mcp\Exception\McpException`.

| Exception              | When                                                                                     |
| ---------------------- | ---------------------------------------------------------------------------------------- |
| `ConnectionFailed`     | No connection, no answer in time, or an HTTP status the call can't go on with            |
| `AuthenticationFailed` | `401`: the token is missing or wrong; extends `ConnectionFailed`                          |
| `ProtocolError`        | An answer that is no MCP answer                                                           |
| `UnsupportedServer`    | A server without the MCP contract `1`, as a Trap older than the client                   |
| `CallFailed`           | Trap refused or failed a call: `method`, `target` (the tool), `arguments`, `kind`         |
| `InvalidArgument`      | An argument Trap refused; extends `CallFailed`                                            |
| `NotFound`             | No event of the UUID: deleted, pushed out by newer events, or mistyped; extends `CallFailed` |
| `UnsupportedTool`      | Trap has no such tool; extends `CallFailed`                                               |
| `ToolFailed`           | Another failed call, as a pattern that hits a PCRE limit; extends `CallFailed`            |
| `ScanIncomplete`       | `first()` with `newest()` got only pages cut by Trap's time limit; extends `CallFailed`   |
| `WaitTimeout`          | `waitFor()` ran out of time                                                              |

A mistake in the calling code, as an empty filter, is an `InvalidArgumentException` or a `LogicException`.

## Any tool

`call()` calls any tool of the [MCP server](mcp.md#tools) with its arguments, and returns a `Result`: `content`
(the items as sent), `structured` (the `structuredContent`, or `null`), `meta` and `text()`.

```php
$traces = $mcp->call('traces_list', ['since' => $mark->traces, 'has_errors' => true])->structured['traces'];
```

A failed call throws as above.

The answer may take the client's timeout plus the server's time limit of a check. A `*_wait` tool, as `logs_wait`
or `traces_wait`, gets the wait it asks for on top, its `timeout` argument or the default 30 seconds, up to 50:

```php
$logs = $mcp->call('logs_wait', ['since' => $mark->logs, 'level' => 'error', 'timeout' => 10])->structured['logs'];
```

A tool that waits under another name, as `xdebug_continue` with `wait` or the old `wait_for_events`, gets no wait
time: call it through `$mcp->withTimeout(60.0)->call(...)`.
