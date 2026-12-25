# HTTP API

The [web UI](web-ui.md) reads Trap over an HTTP API, and so can a test or a CI script: `curl` or any HTTP client.
The API comes with `--ui`, on the UI port (`8000` by default), with the guard of the UI and without a token: see
[who can call it](web-ui.md#port).

It follows the API of [Buggregator Server](https://github.com/buggregator/server): the same routes take the same
parameters. Trap adds what this page marks as its own; Buggregator Server ignores those.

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
compares the time Trap stored an item at, by Trap's clock: not a time the sender put in it, nor the time a
connection opened, which a Monolog socket of a long-running worker gives all its records.

`since` answers `400` when it is empty, is no cursor or time, or is a time later than Trap's clock: read as absent, it
would let the test pass on the wrong events.

An item changed after the cursor is after it, by place and by time: a Ray event that got more payloads, an event
replaced by its replace key, a trace that got a span or a transaction. An exception or an error log line of a trace
changes its error counts, not its place after a cursor.

## Lists

The lists of events, traces and log lines take `since`, Trap's own on all three, and answer the cursor of the moment
of the answer in `meta.cursor`. The lists are pages, the newest first: read every page with the same `since` until a
page is short, then pass the `meta.cursor` of the first page as `since` of the next round, to read only what came
since. Moving on after the first page would skip the older items of a longer page; an item that comes while you read
the pages shifts them, so an older one may come twice.

- `GET /api/events`: the events, the newest first. Filters: `type`, `project`, the feed filters as `level=error` or
  `not.host=web-1` (see [Logs and feed filters](web-ui.md#logs-and-feed-filters)), `q`, the period as `window`
  (`1h`, `7d`, `all`) or `from` and `to` (Unix seconds, RFC 3339 or `2026-12-25`; either one turns `window` off),
  and the page as `limit` with `offset` or `page` (`offset` wins; without `limit` every page has all the events).
- `GET /api/event/{uuid}`: one event; `DELETE` deletes it, `POST` and `DELETE /api/event/{uuid}/pin` pin and unpin it.
- `DELETE /api/events`: deletes the events of a JSON body `{type, project, uuids, keep_pinned}`, all without one.
- `GET /api/traces`: one row per trace, see [Sentry pages](web-ui.md#sentry-pages). `since` takes the traces that
  got a span or a transaction after the cursor, while `from` and `to` filter by the start of the
  root transaction.
- `GET /api/logs`: the Monolog records and the Sentry and OpenTelemetry logs in one stream, see
  [Logs and feed filters](web-ui.md#logs-and-feed-filters).
