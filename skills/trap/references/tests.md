# Tests that read Trap

`Buggregator\Trap\Client\Mcp` reads Trap's events from PHP: a test of the project asserts on the mail, dump, log
record or Sentry event the code under test sent. It ships with Trap, needs a Trap started with `--mcp`, and covers
events only; traces and logs go through `call()`. Full docs:
<https://github.com/buggregator/trap/blob/master/docs/mcp-client.md>.

## The pattern

Mark, run, wait:

```php
use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event;

$mcp = Mcp::create();                        // TRAP_MCP_URL, TRAP_MCP_TOKEN from $_SERVER, $_ENV or getenv(); no I/O yet
$mark = $mcp->mark();                        // before the code runs

$checkout->placeOrder($order);               // the code under test

[$mail] = $mcp->events()->since($mark)->type('smtp')->where(['to' => 'ann@example.com'])->waitFor();
self::assertStringContainsString('Order confirmed', $mail->summary);
self::assertStringContainsString('#42', $mail->read());
```

- Take the mark before the code runs: a wait without `since()` counts only what comes after the wait starts.
- `waitFor()` blocks on the server until the events come, so the test needs no sleep or retry loop. It returns
  `list<Event>` and throws `WaitTimeout` whose message names the filter and each event that came; let it fail the
  test as it is. `$e->describe()` adds one page of the events since the mark, matching or not: at most 50, "more
  than 50" when the page is cut.
- `waitFor(count: 2, timeout: 20, until: fn(Event $e): bool => ...)`: `count` distinct events; the client's timeout
  (5 s) by default; `until` for what no filter expresses. Each version of an event updated in place goes through
  `until`: passing, it replaces the older one; failing, the event leaves the matched ones for the rejected ones.
  The timeout is soft: past it, events already stored are read on, 50 a call; the overrun is at most the call in
  flight, the client's timeout and one more server check (5 s in Trap).
- To assert that nothing came, wait a moment and check the wait is empty:
  `$mcp->events()->since($mark)->type('smtp')->wait(timeout: 1)->items === []`. Trap stores what it receives on its
  own loop, so an event sent just before the check may not be listed yet: a read with `all()` races with delivery.

## The query

Filters: `type(...)`, `project(...)`, `where([field => value])` (`*` for any characters; the fields per type are
in `events_list`), `search('words')`, `match('pcre')`, `from()`/`to()` (timestamp, `DateTimeInterface`, ISO 8601,
or `5m`). Shape: `newest()`, `withText(2_000)`, `limit(50)`. Terminals: `page()`, `all()`, `first()`, `mark()`,
`wait()`, `waitFor()`, `clear()`.

Conditions only narrow: another `where()` adds its fields, and a condition given again throws `LogicException`
(a second `type()`, `project()`, `search()`/`match()`, `from()`, `to()`, or a `where()` field held already). Build a
new query from `$mcp->events()` for another one.

A filter Trap would refuse throws `InvalidArgumentException` at the line that built it, and a terminal throws
`LogicException` on state it can't send: no `newest()` or `limit()` in a wait, no `newest()` in `all()` (its
`limit()` is the page size), no `limit()` in `first()`, and no `newest()`, `limit()` or `withText()` in `clear()`.

## Events

`Event`: `uuid`, `type`, `project`, `timestamp`, `isPinned`, `isSticky`, `replaceKey`, `summary`, `fields`,
`text` (with `withText()`). `read()` gives the full text; `pin()` and `unpin()` return a new `Event`; `delete()`.
`$mcp->event($uuid)` throws `NotFound`, `$mcp->findEvent($uuid)` returns `null`.

## Setup and cleanup

- Start Trap once for the suite: `vendor/bin/trap --mcp=<port>` on a free port, with
  `TRAP_MCP_URL=http://127.0.0.1:<port>/mcp` for the tests, then poll `$mcp->isReady()`: `false` while Trap starts
  or the network comes up (refused, unreachable, a name lookup that fails for now, told from English system messages
  only, so not on Windows), an exception for a wrong token,
  path, an unknown host, a TLS failure or an old Trap. The client reads the whole URL only: `TRAP_MCP_PORT`
  and `TRAP_MCP_HOST` move Trap's server, not the client.
- Point the application at the same Trap: its dump, Monolog, mailer or Sentry settings, see
  [integrations.md](integrations.md).
- Clean the events of a test with `$mcp->events()->since($mark)->clear()`; `clear()` without `since()` or a filter
  needs `all: true`.
- A slow CI: `Mcp::create(timeout: 20.0)`, or `$mcp->withTimeout(30.0)` for some calls.

Exceptions implement `Mcp\Exception\McpException`: `ConnectionFailed`, `AuthenticationFailed`, `ProtocolError`,
`UnsupportedServer`, `CallFailed` with `NotFound`, `InvalidArgument`, `UnsupportedTool`, `ToolFailed`,
`ScanIncomplete`; and `WaitTimeout`.
