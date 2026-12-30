# Changelog

## [1.32.0](https://github.com/buggregator/trap/compare/1.31.0...1.32.0) (2026-12-30)


### Features

* **profiler:** give the comparison of two profiles the totals of each, `total` of its functions and a `limit` of up to 1000 ([894f2b2](https://github.com/buggregator/trap/commit/894f2b235a5ec1e378d52b145c3bc472ddee2b3e))
* **sentry:** take the test event the web UI sends from its own page to `/api/{project}/store/` into the project of the path ([d05a81b](https://github.com/buggregator/trap/commit/d05a81b2434678fa8ebd52d3baec7b64599890e8))
* **ui:** delete only what Trap stored until a moment: `until` in the body of `DELETE /api/events` and in the query of `DELETE /api/sentry/all` ([22e225c](https://github.com/buggregator/trap/commit/22e225c43604f69d637d4543bb39a7cebea4344b))
* **ui:** update the web UI to buggregator/frontend 1.51.0 ([f1e2755](https://github.com/buggregator/trap/commit/f1e275547a030cd8d7e70d4be8acd9a89a5f17ce))

## [1.31.0](https://github.com/buggregator/trap/compare/1.30.0...1.31.0) (2026-12-30)


### Features

* **client:** give the MCP client one entry, trap()::client() and trap()::serve(), and group its classes by events, traces and logs ([#445](https://github.com/buggregator/trap/issues/445)) ([3618275](https://github.com/buggregator/trap/commit/3618275c668079c1c7c21cd487ab4462ead303e6))
* **client:** read `isError`, `parentSpanId` and `attributes` of the root transaction of a trace tree ([#441](https://github.com/buggregator/trap/issues/441)) ([b2fda77](https://github.com/buggregator/trap/commit/b2fda77961d99b2231875c43031ac50fa2aa79b2))
* **client:** read the payload and assets of an event in `Trap\Client\Mcp` ([#440](https://github.com/buggregator/trap/issues/440)) ([d7bcf18](https://github.com/buggregator/trap/commit/d7bcf18c556ed6d9e1a9e556ced706bd8412f245))
* **client:** read Trap over its HTTP API: `trap()::client()` is `Trap\Client\Api` at `TRAP_URL`, and `trap()::serve()` starts no MCP server unless `mcp: true` ([#471](https://github.com/buggregator/trap/issues/471)) ([17f8db0](https://github.com/buggregator/trap/commit/17f8db012d4850af664a3160cf818cb3be5d1365))
* **client:** start a Trap of a test suite's own with `Mcp\TrapServer` ([#442](https://github.com/buggregator/trap/issues/442)) ([bc7d7df](https://github.com/buggregator/trap/commit/bc7d7df239438b287d782f8b8df566fe2ba047df))
* **client:** stop the Trap of `TrapServer` when the process that started it dies ([#444](https://github.com/buggregator/trap/issues/444)) ([c3613da](https://github.com/buggregator/trap/commit/c3613dac8b220008b37f649d06480470f2826ab0))
* **mcp:** add `events_facets`, the counts of the values of `type`, `project` and the event fields over the events of a filter ([#450](https://github.com/buggregator/trap/issues/450)) ([5cadc25](https://github.com/buggregator/trap/commit/5cadc25e454081cc73acd2c3b0e7afd465573a57))
* **mcp:** add `service_map_get`, the service map of the stored traces for an agent: which services call which, with request and error counts, durations and example traces ([02c2767](https://github.com/buggregator/trap/commit/02c2767c5fcf5042cb9cd81b48aaefdbea0a113b))
* **mcp:** add `smtp_extract`, the links and one-time codes of a caught mail ([2c4c5cb](https://github.com/buggregator/trap/commit/2c4c5cb1f4e2a4dc49b91c2e811a24ddeefa93f3))
* **mcp:** give `transaction` of `trace_get` its `parent_span_id`, `is_error` and `attributes`, as a span has them ([#438](https://github.com/buggregator/trap/issues/438)) ([06c3ea4](https://github.com/buggregator/trap/commit/06c3ea40ce6edb981c8a48c51757398cd9f138f2))
* **sentry:** answer the metric charts of the web UI 1.50: `/api/sentry/metrics/names` and `/api/sentry/metrics/series`, and filter `/api/sentry/metrics` by `source`, `unit` and `service` ([de9731d](https://github.com/buggregator/trap/commit/de9731de8a36a9b185c7593b33e9ec3ac1381b50))
* **server:** stop once the last connection that presented the token of `run --lifeline` or `TRAP_LIFELINE` closes, or when none came within 60 s ([c3613da](https://github.com/buggregator/trap/commit/c3613dac8b220008b37f649d06480470f2826ab0))
* **tracing:** keep the aggregation temporality, the start of a running total, the buckets of a histogram, the quantiles of a summary and up to 20 exemplars of a point of OTLP metrics ([de9731d](https://github.com/buggregator/trap/commit/de9731de8a36a9b185c7593b33e9ec3ac1381b50))
* **ui:** `since` of `/api/traces` and `/api/traces/wait` takes a trace that got an error after the cursor too, as `traces_list` does, with `--mcp` or without ([7d52367](https://github.com/buggregator/trap/commit/7d523671a4042772b662368ae5fb4905ee205b8f))
* **ui:** add `GET /api/events/cursor` and `since` on `/api/events`, `/api/traces` and `/api/logs`, with `from`, `to` and `page` on `/api/events`, for tests and CI scripts over the HTTP API ([#453](https://github.com/buggregator/trap/issues/453)) ([1522bfc](https://github.com/buggregator/trap/commit/1522bfcb97f6a07cbdf793fa8bab876a2cf718fc))
* **ui:** add `GET /api/events/wait` and `GET /api/assert/no-errors` of the testing API of Buggregator Server, so a test waits for its events and asserts that the application stayed clean over HTTP ([#455](https://github.com/buggregator/trap/issues/455)) ([aef8af1](https://github.com/buggregator/trap/commit/aef8af134882d39edc21682d121e25155fbbf657))
* **ui:** add `GET /api/traces/wait` and `GET /api/logs/wait`, so a test waits for its traces and log lines over HTTP as for its events ([#456](https://github.com/buggregator/trap/issues/456)) ([7250274](https://github.com/buggregator/trap/commit/7250274cbd5cc79b1f9d399311a937fbc84af036))
* **ui:** add Trap's own `GET /api/traces/find` and `GET /api/traces/find/wait`, the trace lists of `traces_list` and `traces_wait` over the HTTP API: their filter by the same names and meaning, their rows, traces without a root included, read by cursor ([#466](https://github.com/buggregator/trap/issues/466)) ([b04a509](https://github.com/buggregator/trap/commit/b04a50995c23ea3f79370637b21630c51f18048f))
* **ui:** give each event of `/api/events`, `/api/event/{uuid}` and `/api/events/wait` its `summary` and `fields`, and take Trap's own `where[field]`, `search`, `match` and repeated `type` and `project` there ([#460](https://github.com/buggregator/trap/issues/460)) ([5d116a0](https://github.com/buggregator/trap/commit/5d116a09ceb0fbf02fa429a353981ef93aab30d4))
* **ui:** read one event over the HTTP API as `event_get` gives it: Trap's own `GET /api/event/{uuid}/text`, `GET /api/event/{uuid}/payload` and `GET /api/event/{uuid}/assets/{asset}`, one asset route for every event type ([#462](https://github.com/buggregator/trap/issues/462)) ([f4fb468](https://github.com/buggregator/trap/commit/f4fb468ec8c63e2f782a0093f5a00a6923c04e59))
* **ui:** read one trace over the HTTP API as `trace_get` gives it: Trap's own `GET /api/traces/{id}/text` and `GET /api/traces/{id}/spans`, with `project`, `max_length` and `max_spans`, traces without a root included ([#467](https://github.com/buggregator/trap/issues/467)) ([a42ac70](https://github.com/buggregator/trap/commit/a42ac7060099261a6aabc19ca9b83c2586af8a1a))
* **ui:** read the events by cursor with Trap's own `order=oldest` on `/api/events` and `/api/events/wait`, and tell `meta.has_more` ([#461](https://github.com/buggregator/trap/issues/461)) ([aaa1e50](https://github.com/buggregator/trap/commit/aaa1e506a63ea90311ceed809074bf55290149f2))
* **ui:** read the log lines by cursor with Trap's own `order=oldest` on `/api/logs` and `/api/logs/wait`, `meta.has_more`, a float `time` on each line, `match` and a list of `project`, as `logs_list` and `logs_wait` give them ([#464](https://github.com/buggregator/trap/issues/464)) ([9a90b04](https://github.com/buggregator/trap/commit/9a90b04a92f4e08309f0f9a767bd9e20430ff2dc))
* **ui:** serve the HTTP API on every port Trap takes HTTP on, without `--ui`, or on the one port of `--api` ([#470](https://github.com/buggregator/trap/issues/470)) ([48d80bf](https://github.com/buggregator/trap/commit/48d80bff7d77b24b5174925cc744b76c473d9075))
* **ui:** tell the changes of events over the HTTP API as the MCP tools do: Trap's own `uuid` and `is_pinned` of a pin, `deleted` of a delete, `removed` and `kept_pinned` of `DELETE /api/events`, which takes the filters of `GET /api/events` in its query ([#463](https://github.com/buggregator/trap/issues/463)) ([ec169eb](https://github.com/buggregator/trap/commit/ec169ebd9e8391e81a1a32d598053acf58f4c610))
* **ui:** tell the kind of an error of the HTTP API as the MCP tools do: Trap's own `kind` beside `message` and `code` (`invalid_argument`, `limit_exceeded`, `not_found`, `timeout` of a wait, `internal`), and the version of the API's contract as `api.version` of `/api/settings` ([#468](https://github.com/buggregator/trap/issues/468)) ([eb02dd2](https://github.com/buggregator/trap/commit/eb02dd294681e48ef7a5ffca8c265b782f0a134e))
* **ui:** update the web UI to buggregator/frontend 1.50.0 ([00e22e5](https://github.com/buggregator/trap/commit/00e22e56e3137e9001f7c6661c00ac3df3e1f3d9))


### Bug Fixes

* **http-dump:** give the web UI the path of an HTTP dump decoded ([#448](https://github.com/buggregator/trap/issues/448)) ([0c9623d](https://github.com/buggregator/trap/commit/0c9623d7de7b3f4df5310f03f8fd60f1795ba09b))
* **mcp:** give `op` of `trace_get` as null when none was sent, for the root transaction and for a span, so a `traces_list` `op` condition takes no span without an op ([06c3ea4](https://github.com/buggregator/trap/commit/06c3ea40ce6edb981c8a48c51757398cd9f138f2))
* **mcp:** keep the `path` of an HTTP dump as received, without the markup clean-up of a summary ([0c9623d](https://github.com/buggregator/trap/commit/0c9623d7de7b3f4df5310f03f8fd60f1795ba09b))
* **monolog:** give each record of a socket the time it came at, not the time the connection opened ([#454](https://github.com/buggregator/trap/issues/454)) ([39cb4e5](https://github.com/buggregator/trap/commit/39cb4e5f469a86192a9ad63080fc7e8c893861d9))
* **sentry:** draw the service map of the web UI for a period without calls instead of failing with a `TypeError` ([02c2767](https://github.com/buggregator/trap/commit/02c2767c5fcf5042cb9cd81b48aaefdbea0a113b))
* **sentry:** read a JSON list sent as the `data`, `attributes`, `contexts` or `sdk` of a Sentry transaction, span, log line or metric as no attributes, so an attribute map never goes out as a JSON list ([06c3ea4](https://github.com/buggregator/trap/commit/06c3ea40ce6edb981c8a48c51757398cd9f138f2))
* **server:** give the senders about a second to deliver what Trap got just before a lifeline stopped it ([c3613da](https://github.com/buggregator/trap/commit/c3613dac8b220008b37f649d06480470f2826ab0))
* **server:** reuse the address of a closed port outside Windows, so a restarted Trap takes its port at once, and print a port Trap can't listen on once at the default verbosity ([bc7d7df](https://github.com/buggregator/trap/commit/bc7d7df239438b287d782f8b8df566fe2ba047df))
* **smtp:** give each mail of a session the time it came at, not the time the session opened ([39cb4e5](https://github.com/buggregator/trap/commit/39cb4e5f469a86192a9ad63080fc7e8c893861d9))
* **ui:** refuse a field or a query filter the WebSocket call of a route cannot read, which a delete of some events read as none and so deleted all of them; answer `404` for the HTML of an event other than a mail ([#469](https://github.com/buggregator/trap/issues/469)) ([a98de9c](https://github.com/buggregator/trap/commit/a98de9c0555ef42a675ccae113ac435a48ad841f))


### Code Refactoring

* **client:** make `Mcp::call()` internal and move `CallResult` to `Mcp\Internal` ([#446](https://github.com/buggregator/trap/issues/446)) ([8e7669e](https://github.com/buggregator/trap/commit/8e7669ee11711cfb72f82e8b6a9253297ae003a2))
* **client:** type `StaticState::getValue()` as `?self`, as Rector asks ([ec169eb](https://github.com/buggregator/trap/commit/ec169ebd9e8391e81a1a32d598053acf58f4c610))
* **mcp:** move the event views to the server layer, so that the HTTP API can give the summary, fields and text of an event as the MCP tools do ([#457](https://github.com/buggregator/trap/issues/457)) ([0f239ec](https://github.com/buggregator/trap/commit/0f239ec1f19c4db36a8f19583da0a7f5f3118591))
* **mcp:** move the matchers of `where` and the text searches to the support layer and the event conditions to the server layer, so that the HTTP API matches events as the MCP tools do ([5d116a0](https://github.com/buggregator/trap/commit/5d116a09ceb0fbf02fa429a353981ef93aab30d4))
* **tracing:** move the trace summary, counts, filter, span conditions and trace events of the MCP tools to the server layer, for the trace routes of the HTTP API ([#465](https://github.com/buggregator/trap/issues/465)) ([7d52367](https://github.com/buggregator/trap/commit/7d523671a4042772b662368ae5fb4905ee205b8f))

## [1.30.0](https://github.com/buggregator/trap/compare/1.29.1...1.30.0) (2026-12-23)


### Features

* **client:** add `Trap\Client\Mcp`, an MCP client that reads, waits for and clears the events Trap caught, for tests ([8285cea](https://github.com/buggregator/trap/commit/8285cea571096a78718a0f8790b9102e311f9433))
* **mcp:** bring the MCP tools to a contract shared with Buggregator Server: renamed tools, cursors and waits for events, traces and logs, event payloads and assets ([e7c9bab](https://github.com/buggregator/trap/commit/e7c9baba1574e761a849bab77c99797520f6979e))
* **mcp:** return the `closed_reason` of a session that ended while `xdebug_continue` waited ([1f27ae7](https://github.com/buggregator/trap/commit/1f27ae7500e7bf87b7c054aa6d546997cdc0d791))
* **mcp:** tell the kind of a failed tool call in `_meta` `buggregator.dev/error`, and release the MCP contract as version 1 ([9e10f7e](https://github.com/buggregator/trap/commit/9e10f7ef7b0d35569fbea506c36c1cb5e1d8affa))
* **sentry:** give the exception lists and the errors of a trace a `message`, the text of `captureMessage` or the log line sent with the exception, and the errors of a trace their own time as `event_ts` ([8af3a23](https://github.com/buggregator/trap/commit/8af3a23019a12ebcb9ed1b977a00c99c3e9b144d))
* **ui:** update the web UI to buggregator/frontend 1.49.0 ([2d77675](https://github.com/buggregator/trap/commit/2d776755d6324fdc27019be1ac93f8a6edc037a6))
* **xdebug:** the web UI API answers an unreadable Xdebug reply with `protocol_error` (502) and an expression Xdebug refuses with `eval_error` ([9e10f7e](https://github.com/buggregator/trap/commit/9e10f7ef7b0d35569fbea506c36c1cb5e1d8affa))


### Bug Fixes

* **sentry:** read an `exception` sent as a single object as one exception, not its `stacktrace` and `mechanism` as exceptions ([8af3a23](https://github.com/buggregator/trap/commit/8af3a23019a12ebcb9ed1b977a00c99c3e9b144d))
* **sentry:** title and group a chained exception by the exception that was thrown, not by its root cause ([8af3a23](https://github.com/buggregator/trap/commit/8af3a23019a12ebcb9ed1b977a00c99c3e9b144d))
* **xdebug:** close a session the IDE detached before its end as `detached`, not as `stopped` ([1f27ae7](https://github.com/buggregator/trap/commit/1f27ae7500e7bf87b7c054aa6d546997cdc0d791))
* **xdebug:** close a session whose script ran to its end with `closed_reason: finished`, and keep `stopped` for a script stopped before its end ([1f27ae7](https://github.com/buggregator/trap/commit/1f27ae7500e7bf87b7c054aa6d546997cdc0d791))
* **xdebug:** pass on to the IDE the `stopping` Xdebug sends after the IDE's stop at a pause, so the IDE stops once more and the script ends ([1f27ae7](https://github.com/buggregator/trap/commit/1f27ae7500e7bf87b7c054aa6d546997cdc0d791))


### Documentation

* **readme:** list cron jobs, profile formats and Sentry and OTLP data in "What Trap receives" ([df3f536](https://github.com/buggregator/trap/commit/df3f536817f39a70455b81daf2a6cc9672638a5c))

## [1.29.1](https://github.com/buggregator/trap/compare/1.29.0...1.29.1) (2026-12-14)


### Bug Fixes

* **mcp:** `clear_events` fails on a foreign or stale `since` and on a `null` argument instead of deleting every event ([7a4ae7c](https://github.com/buggregator/trap/commit/7a4ae7ceb3ea867aa18c0e426ec6afdb9d39b646))

## [1.29.0](https://github.com/buggregator/trap/compare/1.28.0...1.29.0) (2026-12-11)


### Features

* **mcp:** add `logs_list`, the Monolog records, Sentry logs and OpenTelemetry logs in one stream, newest first, with the filters and search of `/api/logs` ([943979a](https://github.com/buggregator/trap/commit/943979a30be806c90041c5c3b95eb1abac83f6ed))
* **sentry:** answer the log endpoints of the web UI 1.48: `/api/logs` lists Monolog, Sentry and OpenTelemetry logs in one stream, `/api/logs/facets` and `/api/logs/histogram` count them ([b634946](https://github.com/buggregator/trap/commit/b63494669bfd49e79dcc279254f610435b680f56))
* **sentry:** answer the trace endpoints of the web UI 1.48: `/api/traces*`, `known`, `related`, one summary of a trace's spans and errors, and `by_source` counts ([d0a5d10](https://github.com/buggregator/trap/commit/d0a5d1035309c8a0de50682ceb5032b3f0364307))


### Bug Fixes

* **ui:** update the web UI to buggregator/frontend 1.48.0 ([57cb1c6](https://github.com/buggregator/trap/commit/57cb1c689a171bfa58641184d03dceb20468d873))

## [1.28.0](https://github.com/buggregator/trap/compare/1.27.0...1.28.0) (2026-12-09)


### Features

* **profiler:** tell the web UI what a profile measures: `metrics`, `sampled` with `samples` and `period_ns`, and `count_type` ([#426](https://github.com/buggregator/trap/issues/426)) ([26ac47d](https://github.com/buggregator/trap/commit/26ac47d25089606ee7d781f1f7e0151f238c4b3b)), closes [#414](https://github.com/buggregator/trap/issues/414)


### Bug Fixes

* **profiler:** keep what a profile measures when a remote sender passes it on to another Trap ([#427](https://github.com/buggregator/trap/issues/427)) ([5703904](https://github.com/buggregator/trap/commit/57039041a678857d55686fce0acf4acff94bb412))
* **ui:** update the web UI to buggregator/frontend 1.47.0 ([#424](https://github.com/buggregator/trap/issues/424)) ([355dd0f](https://github.com/buggregator/trap/commit/355dd0f34471ceb041340c0cfc12a3485c7000ed))

## [1.27.0](https://github.com/buggregator/trap/compare/1.26.0...1.27.0) (2026-12-08)


### Features

* **sentry:** turn the profiles Sentry SDKs send with their transactions into profiler events, linked from the trace ([#423](https://github.com/buggregator/trap/issues/423)) ([e74f95a](https://github.com/buggregator/trap/commit/e74f95abccf12b874ea7463a0d3dfa86f2327419))
* **server:** cap every HTTP request body at `TRAP_HTTP_MAX_BODY_SIZE` (128M; `TRAP_HTTP_MAX_INFLATED_SIZE` stays an alias) and answer `413` before reading one past it ([#418](https://github.com/buggregator/trap/issues/418)) ([0c86d24](https://github.com/buggregator/trap/commit/0c86d247bbd5e15e7c8bbb85b0efb78facf2082e))
* **server:** decode `deflate`, `zlib`, `br`, `zstd` and multi-member gzip request bodies ([3931ffc](https://github.com/buggregator/trap/commit/3931ffc523c9265dfc3ae6f094e4c0606bfade43))


### Bug Fixes

* **http-dump:** keep the first 128 KiB of a request body or its form fields in the event and 32 KiB in the web UI feed, and at most 20 listed files with cut names and types, marking what was cut ([0c86d24](https://github.com/buggregator/trap/commit/0c86d247bbd5e15e7c8bbb85b0efb78facf2082e))
* **mcp:** refuse a `/mcp` request without `Content-Type: application/json` with `415` ([#420](https://github.com/buggregator/trap/issues/420)) ([3c5096e](https://github.com/buggregator/trap/commit/3c5096e03376712748d4d3678157dec6e6f21286))
* **sentry:** print a message sent as `logentry` or a `message` object in the console, and find it by the web UI search ([#421](https://github.com/buggregator/trap/issues/421)) ([5886c65](https://github.com/buggregator/trap/commit/5886c65c7e3920695eeb83cb98fff7e64f607902))
* **server:** answer `400` with `Connection: close` to a `Content-Length` that is not one number ([0c86d24](https://github.com/buggregator/trap/commit/0c86d247bbd5e15e7c8bbb85b0efb78facf2082e))
* **server:** decode every `Content-Encoding` a request lists, and refuse what Trap can't decode ([#417](https://github.com/buggregator/trap/issues/417)) ([3931ffc](https://github.com/buggregator/trap/commit/3931ffc523c9265dfc3ae6f094e4c0606bfade43))
* **ui:** refuse a malformed body of the web UI API instead of deleting every event ([#416](https://github.com/buggregator/trap/issues/416)) ([d3fe0bf](https://github.com/buggregator/trap/commit/d3fe0bfed898d6feac11b1dc72bf9141d72ba97d))
* **ui:** update the web UI to buggregator/frontend 1.46.0 ([#412](https://github.com/buggregator/trap/issues/412)) ([8e0761f](https://github.com/buggregator/trap/commit/8e0761fa9425b545f7f97feda725ff815ad9177d))

## [1.26.0](https://github.com/buggregator/trap/compare/1.25.0...1.26.0) (2026-12-04)


### Features

* **html:** keep a page on top of the web UI with `is_sticky`, and update it in place with `replace_key` in its JSON ([ff967bc](https://github.com/buggregator/trap/commit/ff967bcec71351706ca1ca6b5c53e050fcf3fa9c))
* **mcp:** pin and unpin an event with `pin_event` ([#410](https://github.com/buggregator/trap/issues/410)) ([ff967bc](https://github.com/buggregator/trap/commit/ff967bcec71351706ca1ca6b5c53e050fcf3fa9c))
* **profiler:** follow a directory of phpspy and reli-prof traces and update their profiles as they grow ([#404](https://github.com/buggregator/trap/issues/404)) ([a289972](https://github.com/buggregator/trap/commit/a2899729dc23bb3276900f4db38e0c1af9d11501))
* **profiler:** measure the sampling period of a phpspy trace by the timestamps of `-d t` ([a289972](https://github.com/buggregator/trap/commit/a2899729dc23bb3276900f4db38e0c1af9d11501)), closes [#401](https://github.com/buggregator/trap/issues/401)
* **server:** update a stored event in place by its replace key, and send `is_sticky` to the web UI ([#406](https://github.com/buggregator/trap/issues/406)) ([d536b50](https://github.com/buggregator/trap/commit/d536b508364cabe1f8b31a01dbed02d105b39791))
* **ui:** update the web UI to buggregator/frontend 1.45.0 ([#405](https://github.com/buggregator/trap/issues/405)) ([35694dc](https://github.com/buggregator/trap/commit/35694dc329809782fac1bc8fd5becd8921281328))


### Bug Fixes

* **http-dump:** serve the `_debug` test form as a sandboxed page ([2d3f677](https://github.com/buggregator/trap/commit/2d3f67790b7f1cb88136074a826c20f8f8b6d778))
* **ui:** refuse the web UI API, event files and WebSocket to pages of another origin ([#411](https://github.com/buggregator/trap/issues/411)) ([2d3f677](https://github.com/buggregator/trap/commit/2d3f67790b7f1cb88136074a826c20f8f8b6d778))

## [1.25.0](https://github.com/buggregator/trap/compare/1.24.0...1.25.0) (2026-11-27)


### Features

* **profiler:** collapse the recursion of the call graph into a node per function on request ([8bfa838](https://github.com/buggregator/trap/commit/8bfa838fddc48342f9e64f2d5f0fc9aa0f6be94d))
* **ui:** update the web UI to buggregator/frontend 1.44.0 ([509698a](https://github.com/buggregator/trap/commit/509698a9998dabc829e2a3a0ed1fd39e6eb8590f))

## [1.24.0](https://github.com/buggregator/trap/compare/1.23.0...1.24.0) (2026-11-26)


### Features

* **profiler:** Support `phpspy` and `reli-prof`, and collapsed stacks ([#396](https://github.com/buggregator/trap/issues/396)) ([c18e0a3](https://github.com/buggregator/trap/commit/c18e0a3e4ac815d906a673a9c6696b0d26c5c0e0))

## [1.23.0](https://github.com/buggregator/trap/compare/1.22.0...1.23.0) (2026-11-26)


### Features

* **html:** receive HTML pages (`html@` address, `X-Buggregator-Event: html`, `/html/{project}`) and show them in the web UI, the console and over MCP ([1f9503e](https://github.com/buggregator/trap/commit/1f9503e9c7d9386f3dfb0fd669230e22d58164ee))
* **profiler:** receive profiles of the Blackfire probe in place of its agent, no Blackfire account needed ([#390](https://github.com/buggregator/trap/issues/390)) ([a5e4b95](https://github.com/buggregator/trap/commit/a5e4b9559b5b5cfca5cf83232a4f552cd0dea578))
* **profiler:** skip `trap()::profile()` while the Blackfire probe profiles the request ([a5e4b95](https://github.com/buggregator/trap/commit/a5e4b9559b5b5cfca5cf83232a4f552cd0dea578))
* **skill:** detect PHP Debugger in the environment check of the trap skill ([2e67cd1](https://github.com/buggregator/trap/commit/2e67cd10db160ce6e206a260ecd850a97b334158))
* **ui:** update the web UI to buggregator/frontend 1.43.0 ([#393](https://github.com/buggregator/trap/issues/393)) ([1f9503e](https://github.com/buggregator/trap/commit/1f9503e9c7d9386f3dfb0fd669230e22d58164ee))
* **xdebug:** turn the debugger on with XDEBUG_PROXY_ENABLED, as in Buggregator Server ([#394](https://github.com/buggregator/trap/issues/394)) ([0de548c](https://github.com/buggregator/trap/commit/0de548c3c03d9503daaeec675389ccf6f1b26d17))


### Bug Fixes

* **sentry:** count the whole trace in the duration of the trace list ([#392](https://github.com/buggregator/trap/issues/392)) ([f2c871e](https://github.com/buggregator/trap/commit/f2c871e62ab3400db58ff93c021c0261a0be4e04))


### Documentation

* **readme:** show the web UI and point the Documentation badge to the docs in the repository ([#388](https://github.com/buggregator/trap/issues/388)) ([0303faf](https://github.com/buggregator/trap/commit/0303fafe11bfd948936135f6ad44258f859b5a74))
* **xdebug:** step through code with PHP Debugger: what works with Trap and how to install it ([#387](https://github.com/buggregator/trap/issues/387)) ([2e67cd1](https://github.com/buggregator/trap/commit/2e67cd10db160ce6e206a260ecd850a97b334158))

## [1.22.0](https://github.com/buggregator/trap/compare/1.21.0...1.22.0) (2026-11-24)


### Features

* **command:** send an invite, an AMP version and a cancelled invite with `trap test` ([ceedadc](https://github.com/buggregator/trap/commit/ceedadc51468ac745c5c09ec7321664a8a38b276))
* **csp:** receive browser CSP and Reporting API reports, show them in the web UI and over MCP ([9ff91cf](https://github.com/buggregator/trap/commit/9ff91cf404ef59bca47f8ce1a33a09158c3b80a0))
* **mcp:** end the summary of a mail with its other versions and its invite ([ceedadc](https://github.com/buggregator/trap/commit/ceedadc51468ac745c5c09ec7321664a8a38b276))
* **ray:** show the state of a released pause in every UI tab and after a reload ([074c86d](https://github.com/buggregator/trap/commit/074c86d6c10c02e317884c88c895d9599d5826d0))
* **sentry:** show queue jobs on the Sentry Queues tab of the web UI and over MCP ([d91e573](https://github.com/buggregator/trap/commit/d91e573528afea184270bccdc6c5e8c5ecfe5019))
* **sentry:** show Sentry user feedback on the Feedback tab and the page of its error ([676bb95](https://github.com/buggregator/trap/commit/676bb9597de97a73a80dbf22a60cf8992c870ba2))
* **sentry:** watch cron jobs: Sentry Crons check-ins, ping URLs, missed and timed-out runs on the Crons tab and over MCP ([5cb5927](https://github.com/buggregator/trap/commit/5cb5927adc1818dd4f14010a41f21606b37c5c39))
* **smtp:** show the Apple Watch, AMP and calendar versions of an email and its invite card in the web UI ([ceedadc](https://github.com/buggregator/trap/commit/ceedadc51468ac745c5c09ec7321664a8a38b276))
* **tracing:** find N+1 queries in traces: the N+1 hint of the trace page and findings over MCP ([709d4d3](https://github.com/buggregator/trap/commit/709d4d38a62831f4048653881159df45add0c3c9))
* **ui:** name Trap after its version in the settings of the web UI ([62de8f7](https://github.com/buggregator/trap/commit/62de8f7f98d300bd6ccd6fa18755a891f53e4b64))
* **ui:** update the web UI to buggregator/frontend 1.42.0 ([d114ac5](https://github.com/buggregator/trap/commit/d114ac52c69106eda245670c43e27a23016dfa2e))


### Bug Fixes

* **profiler:** leave out a hostname, file name or app name a profile sends as a structure ([73bea3d](https://github.com/buggregator/trap/commit/73bea3dc223581fde815fbf63b8abc2a1055d37a))
* **ui:** preload the styles of the early hints in the CORS mode of their tags ([d114ac5](https://github.com/buggregator/trap/commit/d114ac52c69106eda245670c43e27a23016dfa2e))
* **ui:** show the version of Trap in the web UI as `v1.21.0-trap` ([73482aa](https://github.com/buggregator/trap/commit/73482aa2f8da64dcc88dc40b33a7b3904c130cfe))

## [1.21.0](https://github.com/buggregator/trap/compare/1.20.1...1.21.0) (2026-11-22)


### Features

* **command:** make `trap test` send a sample of every kind of event ([474bcd4](https://github.com/buggregator/trap/commit/474bcd4dd838058864014fa667a43923f7ebc6b5))
* **http-dump:** download the files uploaded with a dumped request ([dbae2eb](https://github.com/buggregator/trap/commit/dbae2eb4b80957fa8503fd6f8edf46d3335c76f0))
* **mailer:** serve mail attachments at the paths of the UI 1.39 ([4d4f82b](https://github.com/buggregator/trap/commit/4d4f82bebbf2d54f0c89576f76bac01d8976dae7))
* **mcp:** keep pinned events in `clear_events` unless `include_pinned` is set ([a0cbb29](https://github.com/buggregator/trap/commit/a0cbb298d1ad793a00ebf2ef6bbe3993f8bbe939))
* **mcp:** read Sentry and OpenTelemetry traces from the store of the web UI ([77af46e](https://github.com/buggregator/trap/commit/77af46e729f879fae0730b53ce01a9dcbde3ab1e))
* **profiler:** draw the flame chart by any metric and compare two profiles ([a7dfe9e](https://github.com/buggregator/trap/commit/a7dfe9e936a060eeb08688698b4cc4d3bc5aae7e))
* **sentry:** clear Sentry events with `DELETE /api/sentry/all` ([888af44](https://github.com/buggregator/trap/commit/888af44753d89bcc46764d42e4034eecf80aff1d))
* **sentry:** keep transactions out of the event feed, as traces only ([60f5e8c](https://github.com/buggregator/trap/commit/60f5e8c0a5d37b6f66a88acdf30a887b2e1016fb))
* **ui:** pin events and keep pinned ones on clear ([918d988](https://github.com/buggregator/trap/commit/918d988b94bb92dd1ea0cccc8e9c50a7aa0ff6b6))
* **ui:** push events, their deletes and clears to project channels ([aef903f](https://github.com/buggregator/trap/commit/aef903f2d6dcaeb74d5bf5b208d41386ee2173c8))
* **ui:** Sentry v2 and OpenTelemetry data for the web UI: ingestion, store, lists ([#373](https://github.com/buggregator/trap/issues/373)) ([95ce1a7](https://github.com/buggregator/trap/commit/95ce1a75bf75882ecf63d58e1163ca2851318bb4))
* **ui:** service map and call sequence of the Sentry traces ([#374](https://github.com/buggregator/trap/issues/374)) ([123cc0b](https://github.com/buggregator/trap/commit/123cc0bfe2e81103cee22179d27af7812747b4f2))
* **ui:** update the web UI to buggregator/frontend 1.39.0 ([d308043](https://github.com/buggregator/trap/commit/d3080436a172a614a35f5ba25888b173c0427ec2))
* **xdebug:** receive Xdebug function traces and serve their call tree ([#372](https://github.com/buggregator/trap/issues/372)) ([9f45d49](https://github.com/buggregator/trap/commit/9f45d49604b9a47b43e44db9a8d328d178c00be1))
* **xdebug:** step-debug PHP from the web UI and AI agents, or relay to the IDE ([#375](https://github.com/buggregator/trap/issues/375)) ([472f063](https://github.com/buggregator/trap/commit/472f0632528e1108b411d3e2eef4309e7e858ad7))


### Bug Fixes

* **support:** format a zero memory size without a float-to-int warning ([547e19b](https://github.com/buggregator/trap/commit/547e19be6a26bd1f1938e724abd6d5bc4aa00e48))
* **ui:** answer 400 to a request parameter of a wrong type or a missing one ([78b4e52](https://github.com/buggregator/trap/commit/78b4e52f06b9cb2469eced069731c0f9d85f3c27))
* **ui:** drop CORS from the web UI ([1375a56](https://github.com/buggregator/trap/commit/1375a5669220fea52abae28aea10ae4391fb9f59))


### Documentation

* **skill:** align the trap skill with the web UI routing, limits and 4xx answers ([f064c98](https://github.com/buggregator/trap/commit/f064c9818a3439cc8506e5eba98b910bfbae5828))


### Code Refactoring

* **ui:** serve the Xdebug and Sentry pages through the responses of the UI ([3b6f021](https://github.com/buggregator/trap/commit/3b6f021426befee16a81196a63538a5d377c43c9))

## [1.20.1](https://github.com/buggregator/trap/compare/1.20.0...1.20.1) (2026-11-20)


### Bug Fixes

* **mailer:** name an attachment by `name` of Content-Type when Content-Disposition has no file name ([#366](https://github.com/buggregator/trap/issues/366)) ([a93d620](https://github.com/buggregator/trap/commit/a93d62078bd4fd9624023466cf688cfc15bf07b8))
* **server:** convert RFC 2231 file names by iconv when mbstring is missing or lacks the charset ([a93d620](https://github.com/buggregator/trap/commit/a93d62078bd4fd9624023466cf688cfc15bf07b8))


### Code Refactoring

* fix psalm 7.10 findings ([#367](https://github.com/buggregator/trap/issues/367)) ([7a43413](https://github.com/buggregator/trap/commit/7a4341365b6349568299b052179cd056cc350ac4)), closes [#364](https://github.com/buggregator/trap/issues/364)

## [1.20.0](https://github.com/buggregator/trap/compare/1.19.1...1.20.0) (2026-11-19)


### Features

* **client:** send TrapLogger records over TLS ([8f7a1e0](https://github.com/buggregator/trap/commit/8f7a1e09b76fb8b135bcee0eb3ee22ea532c5be6)), closes [#302](https://github.com/buggregator/trap/issues/302)
* **mailer:** accept SMTP AUTH and show the credentials with each mail ([6b5e5c0](https://github.com/buggregator/trap/commit/6b5e5c09248109607a2447930410ef9eb3531162))
* **mailer:** support STARTTLS in SMTP sessions ([88ffb33](https://github.com/buggregator/trap/commit/88ffb33df5ef341cbba2fe53a8b7fad2eb862f7a)), closes [#302](https://github.com/buggregator/trap/issues/302)
* **mcp:** delete events by id with `delete_event` ([3c8360f](https://github.com/buggregator/trap/commit/3c8360ffb960545be5c50507cba92c74011e671a))
* **mcp:** filter events and traces by time, text and fields ([#307](https://github.com/buggregator/trap/issues/307)) ([e3dafad](https://github.com/buggregator/trap/commit/e3dafade1eb1b701a7a314e535e1a6521d29c3d3))
* **mcp:** require a Bearer token with `TRAP_MCP_TOKEN` ([#311](https://github.com/buggregator/trap/issues/311)) ([8bebab6](https://github.com/buggregator/trap/commit/8bebab6de7327219eb909620bd686d03bc990459))
* **mcp:** return structured content with output schemas ([4e4b698](https://github.com/buggregator/trap/commit/4e4b6981a069d4ddc27e9c6e5d2ee2ad5c4aec37))
* **mcp:** serve an MCP endpoint for AI agents with `--mcp` ([85c343a](https://github.com/buggregator/trap/commit/85c343adc6fb1afc9b280f7ed6d51c44d99aa293))
* **mcp:** wait for events with `wait_for_events` ([#308](https://github.com/buggregator/trap/issues/308)) ([d2c28f1](https://github.com/buggregator/trap/commit/d2c28f1bf86fb21f53c224fa8caf4c73c68d56b1))
* **profiler:** analyze profiles over MCP ([#309](https://github.com/buggregator/trap/issues/309)) ([af45a79](https://github.com/buggregator/trap/commit/af45a7916354654debba4bd967ee10b50b7107ed))
* **sentry:** show Sentry events to agents and delete events by id ([#310](https://github.com/buggregator/trap/issues/310)) ([3c8360f](https://github.com/buggregator/trap/commit/3c8360ffb960545be5c50507cba92c74011e671a))
* **server:** accept TLS connections on the listened ports, next to plain traffic ([f403472](https://github.com/buggregator/trap/commit/f4034729994b3e6a670d9ed4328dc6bac573ee45)), closes [#302](https://github.com/buggregator/trap/issues/302)
* **server:** share one event buffer between the web UI and the agent ([85c343a](https://github.com/buggregator/trap/commit/85c343adc6fb1afc9b280f7ed6d51c44d99aa293))
* ship the `trap` agent skill for llm/skills ([3d97845](https://github.com/buggregator/trap/commit/3d97845a7ff1ed42bc436366113d0b25247e2b8c)), closes [#305](https://github.com/buggregator/trap/issues/305)
* **tracing:** filter traces by time, service, name, duration and text ([e3dafad](https://github.com/buggregator/trap/commit/e3dafade1eb1b701a7a314e535e1a6521d29c3d3))
* **tracing:** read OpenTelemetry traces over MCP with `list_traces` and `get_trace` ([4e4b698](https://github.com/buggregator/trap/commit/4e4b6981a069d4ddc27e9c6e5d2ee2ad5c4aec37))


### Bug Fixes

* **console:** show the keys of map values in rendered headers ([#333](https://github.com/buggregator/trap/issues/333)) ([486c57a](https://github.com/buggregator/trap/commit/486c57a333f98afc17ceac5b036449880b11c785))
* **http:** answer requests with an empty body instead of waiting for one ([#327](https://github.com/buggregator/trap/issues/327)) ([252fc8e](https://github.com/buggregator/trap/commit/252fc8e367a74348ca648bc6dee01173cd8f4a83)), closes [#315](https://github.com/buggregator/trap/issues/315)
* **http:** decode chunked request bodies ([#350](https://github.com/buggregator/trap/issues/350)) ([545239f](https://github.com/buggregator/trap/commit/545239fbdedc7fd0a7f253500e4f9af71ba828b2))
* **mailer:** convert mail text by iconv when mbstring can't, flush the decoding filters of attached files ([#362](https://github.com/buggregator/trap/issues/362)) ([5fdc434](https://github.com/buggregator/trap/commit/5fdc434e5caa97bbab468b77bf0cd56d396b9649))
* **mailer:** decode encoded headers, split address lists by quotes, merge the sender ([#361](https://github.com/buggregator/trap/issues/361)) ([8d8f4b2](https://github.com/buggregator/trap/commit/8d8f4b25e3a8dba998ddc56e6784f89e35ca62eb))
* **mailer:** reply to every SMTP command, read verbs in any case ([8ecb241](https://github.com/buggregator/trap/commit/8ecb241f4269cd14e9046d589b1283c0f540bd67))
* **mcp:** fail a tool call with an argument the tool doesn't declare ([#338](https://github.com/buggregator/trap/issues/338)) ([ba6ffa3](https://github.com/buggregator/trap/commit/ba6ffa364b9ba9379e2ea88cb262940cf3f39027))
* **mcp:** stop repeating the label in var-dump summaries ([#334](https://github.com/buggregator/trap/issues/334)) ([1ea5908](https://github.com/buggregator/trap/commit/1ea5908d414d67e190f8dcd320c56edcc016be00))
* **profiler:** cap the unfolded call tree and prune it by calls without wall time ([af45a79](https://github.com/buggregator/trap/commit/af45a7916354654debba4bd967ee10b50b7107ed))
* **profiler:** keep the MCP profile tools linear on crafted profiles and show root branches ([af45a79](https://github.com/buggregator/trap/commit/af45a7916354654debba4bd967ee10b50b7107ed))
* **profiler:** keep watching profiler directories after a file fails to import, and warn about it ([#335](https://github.com/buggregator/trap/issues/335)) ([66cd0b6](https://github.com/buggregator/trap/commit/66cd0b6040f5194bae5e09b94c67b47f6e3c022d))
* **profiler:** let other fibers run while a profile is compacted and its percentages are set ([b97d529](https://github.com/buggregator/trap/commit/b97d529fc10e1446ea60e1664fc01be418f2a744))
* **profiler:** read all-digit function names as strings ([#325](https://github.com/buggregator/trap/issues/325)) ([4856a9b](https://github.com/buggregator/trap/commit/4856a9bfd50dcf5133566a46d1d3e505cba4b39e)), closes [#317](https://github.com/buggregator/trap/issues/317)
* **profiler:** read Xdebug profiles of code that runs fibers ([#336](https://github.com/buggregator/trap/issues/336)) ([f3e9364](https://github.com/buggregator/trap/commit/f3e936446b98a63f4581c3f482bd340e0ddb20e6))
* **profiler:** saturate profile costs past the integer range ([#322](https://github.com/buggregator/trap/issues/322)) ([7e31714](https://github.com/buggregator/trap/commit/7e317145090f0551e55ff5e907d41e5c60783fab)), closes [#318](https://github.com/buggregator/trap/issues/318)
* **profiler:** stop the hot path walk on call graph cycles ([af45a79](https://github.com/buggregator/trap/commit/af45a7916354654debba4bd967ee10b50b7107ed))
* **sentry:** read a single exception with only a value and skip objects of other keys in the MCP view ([a749459](https://github.com/buggregator/trap/commit/a749459eededd7341a0c2dc7329fcb4a00364692))
* **server:** read queued chunks of a line without waiting for new data ([#355](https://github.com/buggregator/trap/issues/355)) ([0d27d3c](https://github.com/buggregator/trap/commit/0d27d3c04313f9fe583645d413761f2574ff9194)), closes [#352](https://github.com/buggregator/trap/issues/352)
* **server:** stop taking requests read late by a busy server for SMTP ([#337](https://github.com/buggregator/trap/issues/337)) ([b97d529](https://github.com/buggregator/trap/commit/b97d529fc10e1446ea60e1664fc01be418f2a744))
* **server:** treat a peer closing the connection as a disconnect, not a read error ([d2c28f1](https://github.com/buggregator/trap/commit/d2c28f1bf86fb21f53c224fa8caf4c73c68d56b1))
* **smtp:** attach text parts that are not a message body, like a `text/calendar` invitation ([e8f7e22](https://github.com/buggregator/trap/commit/e8f7e224621acce383b98a64dfa6c24418d066f6))
* **smtp:** decode a quoted-printable text part turned into an attachment ([e8f7e22](https://github.com/buggregator/trap/commit/e8f7e224621acce383b98a64dfa6c24418d066f6))
* **smtp:** decode the transfer encoding of email text bodies ([#354](https://github.com/buggregator/trap/issues/354)) ([3f82dd6](https://github.com/buggregator/trap/commit/3f82dd6cc9743280e64629e662e41319ae523128))
* **smtp:** detect an embedded file by an `inline` disposition or `image/` type in any case ([3f82dd6](https://github.com/buggregator/trap/commit/3f82dd6cc9743280e64629e662e41319ae523128))
* **smtp:** end mail data at the dot line only ([#349](https://github.com/buggregator/trap/issues/349)) ([4057413](https://github.com/buggregator/trap/commit/4057413acbcb47be0510be3613cba3c8cedbf042))
* **smtp:** keep a single-part body that is not text as an attachment ([3f82dd6](https://github.com/buggregator/trap/commit/3f82dd6cc9743280e64629e662e41319ae523128))
* **smtp:** parse nested multipart emails ([#351](https://github.com/buggregator/trap/issues/351)) ([e8f7e22](https://github.com/buggregator/trap/commit/e8f7e224621acce383b98a64dfa6c24418d066f6))


### Performance Improvements

* **tracing:** collect the shown children of a parent once per console frame ([#347](https://github.com/buggregator/trap/issues/347)) ([a864c68](https://github.com/buggregator/trap/commit/a864c6866073422cdf8a597e76b2448960a74fda))


### Documentation

* add AGENTS.md with the starting context for agents ([3e69a25](https://github.com/buggregator/trap/commit/3e69a255d7eebfaf4b1f9a8131f77ef198aa2ef4))
* describe the `trap` agent skill and its installation with llm/skills ([f05c655](https://github.com/buggregator/trap/commit/f05c65530b41813042b9f9fbf43648fb672480d3))
* describe TLS on the listened ports and its certificates ([19b6144](https://github.com/buggregator/trap/commit/19b61449f97891d3cb86dd5b17a221c73df31ec6)), closes [#302](https://github.com/buggregator/trap/issues/302)
* describe waiting for events over MCP ([d2c28f1](https://github.com/buggregator/trap/commit/d2c28f1bf86fb21f53c224fa8caf4c73c68d56b1))
* introduce the agent skill in the README ([94d7eb0](https://github.com/buggregator/trap/commit/94d7eb02ed4beb8712270096c879b11f327b1910))
* introduce the MCP server in the README ([1741de4](https://github.com/buggregator/trap/commit/1741de475369bb552fc0bab4b32274b8d6a28130))
* **mcp:** fix markdownlint errors in `docs/mcp.md` ([ef70faf](https://github.com/buggregator/trap/commit/ef70faf31afd942f7bc01a805c06dd7bc79d8ea9))
* **skill:** tell agents about TLS on the ports, its certificate and the plain-only dumps ([4a18bc2](https://github.com/buggregator/trap/commit/4a18bc2ea4ed11d4487bba049830676eeaa2e61b))

## [1.19.1](https://github.com/buggregator/trap/compare/1.19.0...1.19.1) (2026-11-18)


### Bug Fixes

* **http:** handle request paths with a colon where URIs are still parsed with parse_url ([#326](https://github.com/buggregator/trap/issues/326)) ([6222dae](https://github.com/buggregator/trap/commit/6222daef755d7190890c5c57ea003ae1dddfa2c6)), closes [#319](https://github.com/buggregator/trap/issues/319)
* **profiler:** stop the console hot path at a cycle of the call graph ([#328](https://github.com/buggregator/trap/issues/328)) ([efcbeb1](https://github.com/buggregator/trap/commit/efcbeb1eea5901f523476cafb3d51bf319549346)), closes [#316](https://github.com/buggregator/trap/issues/316)
* **sentry:** accept envelopes sent as text/plain by the browser SDK ([#323](https://github.com/buggregator/trap/issues/323)) ([4d544f3](https://github.com/buggregator/trap/commit/4d544f31e7a242a0e0b194a86caaeaa22f5f4748)), closes [#312](https://github.com/buggregator/trap/issues/312)
* **sentry:** render exceptions of envelope events in the console ([#321](https://github.com/buggregator/trap/issues/321)) ([ca68c0d](https://github.com/buggregator/trap/commit/ca68c0dbc9fb7dae5a5bf123fe021e6d14dbef52)), closes [#313](https://github.com/buggregator/trap/issues/313)
* **server:** listen on IPv6 addresses ([#324](https://github.com/buggregator/trap/issues/324)) ([5be544e](https://github.com/buggregator/trap/commit/5be544ec837a3eb50bb09865a8e5ab6658440f04)), closes [#314](https://github.com/buggregator/trap/issues/314)

## [1.19.0](https://github.com/buggregator/trap/compare/1.18.0...1.19.0) (2026-11-14)


### Features

* add `--port` and `--host` options to `trap test` ([#277](https://github.com/buggregator/trap/issues/277)) ([7c0cacd](https://github.com/buggregator/trap/commit/7c0cacdd452f312e708e5a0f2e0b96c7966e0854))
* **frontend:** keep the call graph paths through the functions hidden by the threshold ([ff677d4](https://github.com/buggregator/trap/commit/ff677d45d5fd7c73961633f7c0d940a80b4a4121))
* **frontend:** sort Top functions by any metric, color the flame chart and the call graph ([ff677d4](https://github.com/buggregator/trap/commit/ff677d45d5fd7c73961633f7c0d940a80b4a4121))
* profile code with `trap()::profile()` and receive Excimer profiles ([bc88e7b](https://github.com/buggregator/trap/commit/bc88e7b9e450a2bcc46e2f67cb4eb5925167c645))
* **profiler:** add `Format::Spx`, the native SPX report as a tar ([6e10c6b](https://github.com/buggregator/trap/commit/6e10c6b4accffe4e4435339c188a515ec7970d57))
* **profiler:** build profiles on a call graph, keeping every caller of a function ([ff677d4](https://github.com/buggregator/trap/commit/ff677d45d5fd7c73961633f7c0d940a80b4a4121))
* **profiler:** let file observers skip files complete before Trap's start ([060e696](https://github.com/buggregator/trap/commit/060e69686d91a415b8a53af6c2115e8b385b2673))
* **profiler:** profile code with SPX via `trap()::profile(new Spx())` ([6e10c6b](https://github.com/buggregator/trap/commit/6e10c6b4accffe4e4435339c188a515ec7970d57))
* **profiler:** receive SPX full reports from files and over HTTP ([060e696](https://github.com/buggregator/trap/commit/060e69686d91a415b8a53af6c2115e8b385b2673))
* **profiler:** receive Xdebug profiles over HTTP and from `xdebug.output_dir` ([ff677d4](https://github.com/buggregator/trap/commit/ff677d45d5fd7c73961633f7c0d940a80b4a4121))
* **profiler:** send and receive pprof profiles ([d8d5db5](https://github.com/buggregator/trap/commit/d8d5db54a1f47e8f89bc22924f07f48acf78a73e))
* **profiler:** show top functions and hot path in the console ([#293](https://github.com/buggregator/trap/issues/293)) ([fd9ad49](https://github.com/buggregator/trap/commit/fd9ad4986dd123a3ce6068561a9c4bceeb7b8196))
* **ray:** receive Ray payloads as Ray events and support execution locks ([#278](https://github.com/buggregator/trap/issues/278)) ([95df9e0](https://github.com/buggregator/trap/commit/95df9e00cfb32daad0f24ffe44c4f46edb80ab1c))
* **server:** configure the gzip body limit with `TRAP_HTTP_MAX_INFLATED_SIZE` ([#298](https://github.com/buggregator/trap/issues/298)) ([edcd824](https://github.com/buggregator/trap/commit/edcd824f04abe15d19e03e67c53c7b91203eb6a2))
* update the UI to buggregator/frontend 1.23.2 ([#137](https://github.com/buggregator/trap/issues/137)) ([ff677d4](https://github.com/buggregator/trap/commit/ff677d45d5fd7c73961633f7c0d940a80b4a4121))


### Bug Fixes

* answer 413 to gzip request bodies inflating past 64 MB ([#290](https://github.com/buggregator/trap/issues/290)) ([29f91e5](https://github.com/buggregator/trap/commit/29f91e59b4276fc848847ee8eada78f9a3f17ef9))
* **command:** keep `trap test` going when a payload file cannot be opened ([#285](https://github.com/buggregator/trap/issues/285)) ([9dbc975](https://github.com/buggregator/trap/commit/9dbc975cc2cf2791bfed9f4e2bca3c122d9521aa))
* give each concurrent stream reader its own position ([#292](https://github.com/buggregator/trap/issues/292)) ([4a056e6](https://github.com/buggregator/trap/commit/4a056e6f8a8969436e43873c21b98f6cb477c880))
* **log:** hide socket warnings of `TrapLogger` from user error handlers and fall back to `error_log()` when STDERR is closed or unwritable ([3378140](https://github.com/buggregator/trap/commit/33781405b57f5e012db06cbdccd4acad0c6e865d))
* **profiler:** bound pprof builds and follow the pprof defaults ([f724ead](https://github.com/buggregator/trap/commit/f724ead8fefff8dffd60c0496d25ad3fd18f1d73))
* **profiler:** harden profile builds and the client after review ([499dcad](https://github.com/buggregator/trap/commit/499dcade4c5742603259d4d6b47d5b278abd4d10))
* **profiler:** keep warnings visible under a throwing error handler ([#296](https://github.com/buggregator/trap/issues/296)) ([3378140](https://github.com/buggregator/trap/commit/33781405b57f5e012db06cbdccd4acad0c6e865d))
* **profiler:** log delivery errors of every destination ([6185ef4](https://github.com/buggregator/trap/commit/6185ef490cc7d267f0a9470148191b0dadc65618))
* **profiler:** never throw from delivery and prefer formats a profiler can produce ([b2044ce](https://github.com/buggregator/trap/commit/b2044cee7d0042cc8627a353300aa7b250b46aa2))
* **profiler:** read a corrupted SPX trace with its own error under a throwing error handler ([#297](https://github.com/buggregator/trap/issues/297)) ([71342b9](https://github.com/buggregator/trap/commit/71342b9e9479ff24d16f855f3cefa3c160e392db))
* **profiler:** read, move aside, put back and delete SPX reports out of reach of user error handlers ([3378140](https://github.com/buggregator/trap/commit/33781405b57f5e012db06cbdccd4acad0c6e865d))
* **profiler:** set the HTTP delivery socket timeouts out of reach of user error handlers ([71342b9](https://github.com/buggregator/trap/commit/71342b9e9479ff24d16f855f3cefa3c160e392db))
* **router:** honor the name given in `#[QueryParam]` ([#284](https://github.com/buggregator/trap/issues/284)) ([a5f220f](https://github.com/buggregator/trap/commit/a5f220f8e269645e45abe2f991939122a726b640))
* **server:** use the timer duration passed to Buffer ([#301](https://github.com/buggregator/trap/issues/301)) ([9a61f33](https://github.com/buggregator/trap/commit/9a61f33f204c112daa504ef0e51cc4bcf305ee1c))


### Performance Improvements

* **profiler:** build call trees faster and in less memory ([c680706](https://github.com/buggregator/trap/commit/c680706a9dab6ae98f70c43b2b6b576315346c14))
* **server:** collect garbage cycles from the main loop ([3fd7660](https://github.com/buggregator/trap/commit/3fd7660be485a1ca2856eb092a061b24cf9c62d0))
* **server:** raise the default `TRAP_MAIN_LOOP_INTERVAL` from 100 to 1000 µs ([0ac3ca2](https://github.com/buggregator/trap/commit/0ac3ca2cf6d30ea7163aac309264bc8c32948b95))
* **server:** run the next loop iteration at once while fibers report progress, and wait on the sockets with `socket_select()` when idle ([0ac3ca2](https://github.com/buggregator/trap/commit/0ac3ca2cf6d30ea7163aac309264bc8c32948b95))
* **server:** stop oversleeping the main loop on Windows ([#295](https://github.com/buggregator/trap/issues/295)) ([0ac3ca2](https://github.com/buggregator/trap/commit/0ac3ca2cf6d30ea7163aac309264bc8c32948b95))


### Documentation

* describe `TRAP_MAIN_LOOP_INTERVAL` ([edcd824](https://github.com/buggregator/trap/commit/edcd824f04abe15d19e03e67c53c7b91203eb6a2))
* describe profiling in the readme ([dec485f](https://github.com/buggregator/trap/commit/dec485feba43b465e8eedbe8c39919421133b20f))
* describe SPX profiling ([a9b4208](https://github.com/buggregator/trap/commit/a9b42084dd6f99ed47dd76547eb167651e5b470b))
* move the documentation into docs/ and rewrite the README as a landing page ([7bacafa](https://github.com/buggregator/trap/commit/7bacafac24c1017812be043d3dda242fe65d104d))
* tell what a profile file write killed half way leaves behind ([a9b4208](https://github.com/buggregator/trap/commit/a9b42084dd6f99ed47dd76547eb167651e5b470b))


### Code Refactoring

* **client:** move TrapLogger into the client namespace ([#269](https://github.com/buggregator/trap/issues/269)) ([bab9a31](https://github.com/buggregator/trap/commit/bab9a31dd0853c39c43f37342b1dd7aa0444d90c))
* **config:** remove the unused `TRAP_XHPROF_SORT` option ([ff677d4](https://github.com/buggregator/trap/commit/ff677d45d5fd7c73961633f7c0d940a80b4a4121))
* **core:** feed frame types, renderers, UI and senders from the modules ([5d4be22](https://github.com/buggregator/trap/commit/5d4be226b3f4c3795ce369b752cf5d4b179c09d7))
* **core:** map UI events of frame subclasses, require the sender container ([aa3eaaf](https://github.com/buggregator/trap/commit/aa3eaaf27454430a320a9bd088912ce9462e6597))
* **core:** module contract for dispatchers, HTTP middlewares and file observers ([#274](https://github.com/buggregator/trap/issues/274)) ([340d264](https://github.com/buggregator/trap/commit/340d2647822c874f40afc3c5e34da18b0c66335c))
* **core:** reject modules taking a sender name, a UI mapper or event type already taken ([163f01b](https://github.com/buggregator/trap/commit/163f01b175a4f4e7db284e4715ddc5ec32c303c9))
* fix psalm 7.3 findings ([#283](https://github.com/buggregator/trap/issues/283)) ([88dcfe3](https://github.com/buggregator/trap/commit/88dcfe3fd953204882f6833db57c4d62db38669d))
* **frontend:** mark UI responses with the core no-dump header ([#271](https://github.com/buggregator/trap/issues/271)) ([768e116](https://github.com/buggregator/trap/commit/768e11677c9bdc360b068ef76d5d65a18b3f51f0))
* **frontend:** move the frontend sender into the Frontend module ([#270](https://github.com/buggregator/trap/issues/270)) ([271d06b](https://github.com/buggregator/trap/commit/271d06b46b3699cf63ab3228845c37c56bf0f3ed))
* **frontend:** skip binary frames the UI has no event type for ([f06785b](https://github.com/buggregator/trap/commit/f06785bd6cae166ab9d709f4ddc94f9f71d2f0aa))
* **frontend:** turn module UI endpoints into controller classes ([#275](https://github.com/buggregator/trap/issues/275)) ([416d153](https://github.com/buggregator/trap/commit/416d1538139aee4218ddf22d9d969d322ecc43b7))
* gather VarDumper and Monolog into modules ([#265](https://github.com/buggregator/trap/issues/265)) ([1ebd726](https://github.com/buggregator/trap/commit/1ebd726577db0244770bafc9788f5884ef52c2fe))
* inflate gzip request bodies with ext-zlib ([#289](https://github.com/buggregator/trap/issues/289)) ([7dac39a](https://github.com/buggregator/trap/commit/7dac39ab04c2094b0598243cad793fc307803757))
* **mailer:** gather the mailer into a module ([#264](https://github.com/buggregator/trap/issues/264)) ([45678c2](https://github.com/buggregator/trap/commit/45678c263e101a6047660a100c52723c7c8c6253))
* make channels modules with their own senders and HTTP endpoints ([6a76653](https://github.com/buggregator/trap/commit/6a766536fbbaa967819ead91c7189b5d63fc16e3))
* move the core into the `Server` namespace ([842d562](https://github.com/buggregator/trap/commit/842d562711b9d39d75e179feeced0b6563accd73))
* move the HTTP dump into a module that ends the HTTP pipeline ([68d5b72](https://github.com/buggregator/trap/commit/68d5b7209842d09271ae671583fad9a955845b1f))
* **profiler:** gather the profiler into a module ([#263](https://github.com/buggregator/trap/issues/263)) ([8c94937](https://github.com/buggregator/trap/commit/8c9493783f955e55d20bd36920bb845a12ceb205))
* **proto:** replace the ProtoType enum with frame type constants ([#273](https://github.com/buggregator/trap/issues/273)) ([f110784](https://github.com/buggregator/trap/commit/f1107843372b7c5a63db5db879c14cb397e10d8b))
* **ray:** gather Ray support into a module ([#268](https://github.com/buggregator/trap/issues/268)) ([d038d23](https://github.com/buggregator/trap/commit/d038d230b2e308d871a40b75e985f2978eeaedc1))
* **sentry:** gather Sentry into a module ([#262](https://github.com/buggregator/trap/issues/262)) ([a88efc4](https://github.com/buggregator/trap/commit/a88efc43caf40a8132a032193d8c37fc92ae2101))
* **server:** remove `TRAP_TCP_POLLING_INTERVAL` and the polling period of the socket servers and clients from the configuration ([0ac3ca2](https://github.com/buggregator/trap/commit/0ac3ca2cf6d30ea7163aac309264bc8c32948b95))
* **tracing:** gather OpenTelemetry tracing into a module ([#267](https://github.com/buggregator/trap/issues/267)) ([f2ce5ab](https://github.com/buggregator/trap/commit/f2ce5abb38906c8bbe0fd5866cd6e21fc5c88ad2))

## [1.18.0](https://github.com/buggregator/trap/compare/1.17.1...1.18.0) (2026-10-15)


### Features

* require PHP 8.2, migrate tests to Testo ([#229](https://github.com/buggregator/trap/issues/229)) ([6c26ae5](https://github.com/buggregator/trap/commit/6c26ae5e9ca814d695668470302f7ad5539b8196))


### Bug Fixes

* decode base64 bodies correctly when a chunk splits a 4-character group ([#258](https://github.com/buggregator/trap/issues/258)) ([5c4d84c](https://github.com/buggregator/trap/commit/5c4d84c705af1409f0a3e0149eb3ef035b97eacc))
* dump a Monolog record sent after a pause as Monolog, not binary ([#255](https://github.com/buggregator/trap/issues/255)) ([e717fae](https://github.com/buggregator/trap/commit/e717faee72938baadcbd062cce2c097d716ed24c))
* keep every body of one batch in its own file in BodyToFileSender ([#254](https://github.com/buggregator/trap/issues/254)) ([11f7cec](https://github.com/buggregator/trap/commit/11f7cec5a72296d716a47a1e970f580d55fbbfdd))
* keep parsing Sentry envelope items after an item with explicit length ([#246](https://github.com/buggregator/trap/issues/246)) ([ed88322](https://github.com/buggregator/trap/commit/ed88322a7cefcba92da34d4d9102c09bf4e90f48))
* render Sentry attachment items in the console instead of a render error ([#248](https://github.com/buggregator/trap/issues/248)) ([f4c804f](https://github.com/buggregator/trap/commit/f4c804fa1a3b832d112941f82374e4030bd14186))
* report trap run startup errors and exit with a non-zero code ([#256](https://github.com/buggregator/trap/issues/256)) ([f5f7615](https://github.com/buggregator/trap/commit/f5f761551229e52c53346b5b8733213918479270))
* restore uploaded files of an Http frame from its string form ([#259](https://github.com/buggregator/trap/issues/259)) ([a0f8b40](https://github.com/buggregator/trap/commit/a0f8b40c30190509cc28e500bc2bea0691f2b10c))
* set the parent of a profiler tree node added before its parent ([#257](https://github.com/buggregator/trap/issues/257)) ([eca830e](https://github.com/buggregator/trap/commit/eca830e2b839a9f5fbc91366c26468163ac82102))
* show the right minutes in tr() deltas over a minute ([#250](https://github.com/buggregator/trap/issues/250)) ([8b1eb6d](https://github.com/buggregator/trap/commit/8b1eb6d494f23312461157b4898abc9175600b7d))
* stop the undefined key warning on Sentry events without sdk ([#249](https://github.com/buggregator/trap/issues/249)) ([3208adf](https://github.com/buggregator/trap/commit/3208adfa1e4e730e333f1028cc78dc186bcdc283))
* store Sentry attachment payload as a stream instead of its byte count ([#247](https://github.com/buggregator/trap/issues/247)) ([6f53cda](https://github.com/buggregator/trap/commit/6f53cdaa56040be68c11a7c47bdf48a01842ef8e))
* throw JsonException instead of TypeError on an invalid Monolog frame ([#251](https://github.com/buggregator/trap/issues/251)) ([b66a282](https://github.com/buggregator/trap/commit/b66a282f27a5ac5c27e89d9a4deeb4986851f6e2))
* throw the intended RuntimeException when BodyToFileSender cannot create the file ([#252](https://github.com/buggregator/trap/issues/252)) ([16d725e](https://github.com/buggregator/trap/commit/16d725e52245708cecabb3c6735af3859cfa2712))


### Documentation

* point the sponsor badge and link to Boosty ([a4734d1](https://github.com/buggregator/trap/commit/a4734d11b8ea4067a60affebb8bf35fc9e2d4f23))

## [1.17.1](https://github.com/buggregator/trap/compare/1.17.0...1.17.1) (2026-10-14)


### Bug Fixes

* stop the zlib warning on broken gzip OTLP bodies ([#235](https://github.com/buggregator/trap/issues/235))

## [1.17.0](https://github.com/buggregator/trap/compare/1.16.1...1.17.0) (2026-10-14)


### Features

* receive OpenTelemetry traces over OTLP/HTTP ([#221](https://github.com/buggregator/trap/issues/221))


### Bug Fixes

* make `trap run` start again and respect the Composer bin proxy autoloader ([#220](https://github.com/buggregator/trap/issues/220))


### Performance Improvements

* index OTLP traces in the span store for console rendering ([#227](https://github.com/buggregator/trap/issues/227))

## [1.16.1](https://github.com/buggregator/trap/compare/1.16.0...1.16.1) (2026-09-08)


### Code Refactoring

* replace the in-tree DI container with internal/container ([#218](https://github.com/buggregator/trap/issues/218))

## [1.16.0](https://github.com/buggregator/trap/compare/1.15.2...1.16.0) (2026-06-16)


### Features

* add PSR-3 Trap logger with STDERR fallback ([#212](https://github.com/buggregator/trap/issues/212))

## [1.15.2](https://github.com/buggregator/trap/compare/1.15.1...1.15.2) (2026-04-07)


### Bug Fixes

* **socket:** handle partial writes for large WebSocket payloads ([#213](https://github.com/buggregator/trap/issues/213))


### Documentation

* add Awesome PHP badge to README ([#192](https://github.com/buggregator/trap/issues/192))

## [1.15.1](https://github.com/buggregator/trap/compare/1.15.0...1.15.1) (2025-12-27)


### Bug Fixes

* fix Symfony 8 compatibility ([#210](https://github.com/buggregator/trap/issues/210))

## [1.15.0](https://github.com/buggregator/trap/compare/1.14.0...1.15.0) (2025-11-30)


### Dependencies

* update dependencies ([#208](https://github.com/buggregator/trap/issues/208))

## [1.14.0](https://github.com/buggregator/trap/compare/1.13.18...1.14.0) (2025-11-20)


### Features

* use empty senders list ([#200](https://github.com/buggregator/trap/issues/200))


### Bug Fixes

* fix WS frame packing for large packets ([#202](https://github.com/buggregator/trap/issues/202))

## [1.13.18](https://github.com/buggregator/trap/compare/1.13.17...1.13.18) (2025-09-08)


### Dependencies

* use `internal/destroy` ([#194](https://github.com/buggregator/trap/issues/194))
* remove termwind ([#196](https://github.com/buggregator/trap/issues/196))

## [1.13.17](https://github.com/buggregator/trap/compare/1.13.16...1.13.17) (2025-09-05)


### Bug Fixes

* use `getenv()` for getting environment variable values ([#193](https://github.com/buggregator/trap/issues/193))


### Documentation

* add CONTRIBUTING.md ([#189](https://github.com/buggregator/trap/issues/189))

## [1.13.16](https://github.com/buggregator/trap/compare/1.13.15...1.13.16) (2025-06-09)


### Features

* add casters for new public protobuf RepeatedField DTO ([#187](https://github.com/buggregator/trap/issues/187))

## [1.13.15](https://github.com/buggregator/trap/compare/1.13.14...1.13.15) (2025-06-08)

## [1.13.14](https://github.com/buggregator/trap/compare/1.13.13...1.13.14) (2025-06-05)


### Bug Fixes

* fix Sentry envelope detection ([#183](https://github.com/buggregator/trap/issues/183))

## [1.13.13](https://github.com/buggregator/trap/compare/1.13.12...1.13.13) (2025-04-16)


### Features

* build binaries for macOS ([#180](https://github.com/buggregator/trap/issues/180))

## [1.13.12](https://github.com/buggregator/trap/compare/1.13.11...1.13.12) (2025-04-03)

## [1.13.11](https://github.com/buggregator/trap/compare/1.13.10...1.13.11) (2025-04-03)

## [1.13.10](https://github.com/buggregator/trap/compare/1.13.9...1.13.10) (2025-04-03)

## [1.13.9](https://github.com/buggregator/trap/compare/1.13.8...1.13.9) (2025-04-03)

## [1.13.8](https://github.com/buggregator/trap/compare/1.13.7...1.13.8) (2025-04-03)

## [1.13.7](https://github.com/buggregator/trap/compare/1.13.6...1.13.7) (2025-04-03)

## [1.13.6](https://github.com/buggregator/trap/compare/1.13.5...1.13.6) (2025-04-03)


### Miscellaneous

* maintenance ([#170](https://github.com/buggregator/trap/issues/170))

## [1.13.5](https://github.com/buggregator/trap/compare/1.13.4...1.13.5) (2025-03-22)


### Bug Fixes

* fix PHAR building ([#167](https://github.com/buggregator/trap/issues/167))

## [1.13.4](https://github.com/buggregator/trap/compare/1.13.3...1.13.4) (2025-03-06)


### Bug Fixes

* use `$_ENV` to get `VAR_DUMPER` envs ([#163](https://github.com/buggregator/trap/issues/163))

## [1.13.3](https://github.com/buggregator/trap/compare/1.13.2...1.13.3) (2025-01-23)


### Bug Fixes

* **smtp:** improve parsing of multiline headers ([#160](https://github.com/buggregator/trap/issues/160))

## [1.13.2](https://github.com/buggregator/trap/compare/1.13.1...1.13.2) (2025-01-23)


### Performance Improvements

* make senders lazy ([#158](https://github.com/buggregator/trap/issues/158))

## [1.13.1](https://github.com/buggregator/trap/compare/1.13.0...1.13.1) (2025-01-19)


### Bug Fixes

* allow `_` in email names in MailToFileSender ([#155](https://github.com/buggregator/trap/issues/155))

## [1.13.0](https://github.com/buggregator/trap/compare/1.12.0...1.13.0) (2025-01-19)


### Features

* add MailToFile sender ([#151](https://github.com/buggregator/trap/issues/151))
* support multiple emails in one SMTP connection ([#153](https://github.com/buggregator/trap/issues/153))

## [1.12.0](https://github.com/buggregator/trap/compare/1.11.1...1.12.0) (2025-01-15)


### Features

* expose `trap --version` command ([#147](https://github.com/buggregator/trap/issues/147))
* support custom listening hosts ([#148](https://github.com/buggregator/trap/issues/148))

## [1.11.1](https://github.com/buggregator/trap/compare/1.11.0...1.11.1) (2024-12-07)


### Bug Fixes

* resolve PHP 8.4 deprecations ([#144](https://github.com/buggregator/trap/issues/144))

## [1.11.0](https://github.com/buggregator/trap/compare/1.10.2...1.11.0) (2024-09-25)


### Features

* add config for main loop interval and socket polling interval ([#141](https://github.com/buggregator/trap/issues/141))

## [1.10.2](https://github.com/buggregator/trap/compare/1.10.1...1.10.2) (2024-09-24)


### Features

* separate polling intervals for sockets ([#140](https://github.com/buggregator/trap/issues/140))


### Code Refactoring

* fix Psalm issues ([#131](https://github.com/buggregator/trap/issues/131))

## [1.10.1](https://github.com/buggregator/trap/compare/1.10.0...1.10.1) (2024-06-23)


### Bug Fixes

* better HTTP/SMTP multipart parsing ([#128](https://github.com/buggregator/trap/issues/128))

## [1.10.0](https://github.com/buggregator/trap/compare/1.9.0...1.10.0) (2024-06-20)


### Features

* frontend v1.18, XHProf web endpoint and `file-body` sender ([#117](https://github.com/buggregator/trap/issues/117))
* process HTTP events and UI on the same port ([#123](https://github.com/buggregator/trap/issues/123))


### Bug Fixes

* fix docs and ports option ([#124](https://github.com/buggregator/trap/issues/124))


### Documentation

* change the Discord badge to static ([#118](https://github.com/buggregator/trap/issues/118))

## [1.9.0](https://github.com/buggregator/trap/compare/1.8.0...1.9.0) (2024-06-04)


### Features

* add searching for XHProf local files ([#111](https://github.com/buggregator/trap/issues/111))

## [1.8.0](https://github.com/buggregator/trap/compare/v1.7.5...v1.8.0) (2024-05-29)


### Features

* add `tr()` and `td()` functions ([#102](https://github.com/buggregator/trap/issues/102))
* add `trap()->code()` sugar ([#103](https://github.com/buggregator/trap/issues/103))

## [1.7.5](https://github.com/buggregator/trap/compare/v1.7.4...v1.7.5) (2024-05-24)


### Bug Fixes

* fix environments in build-phar-release ([453e522](https://github.com/buggregator/trap/commit/453e522b6c49c6e9d54cd6256137c8f25925939f))

## [1.7.4](https://github.com/buggregator/trap/compare/v1.7.3...v1.7.4) (2024-05-24)


### Bug Fixes

* release asset upload ([#99](https://github.com/buggregator/trap/issues/99)) ([b4616c5](https://github.com/buggregator/trap/commit/b4616c52056cd1803b2d3990178577537a694147))
* suppress warnings if Closure::bind() is run with static callable ([3d72a7e](https://github.com/buggregator/trap/commit/3d72a7ef551bd2f21b0935826e8093a58da0b774))

## [1.7.3](https://github.com/buggregator/trap/compare/v1.7.2...v1.7.3) (2024-05-24)


### Bug Fixes

* remove unnecessary escape symbols from action file for phar building ([b6c628b](https://github.com/buggregator/trap/commit/b6c628b62f7a831a9ccca7c3b62a5834f2aa5453))

## [1.7.2](https://github.com/buggregator/trap/compare/v1.7.1...v1.7.2) (2024-05-24)


### Bug Fixes

* fixed path to keys.asc.gpg to sign phar ([7c80552](https://github.com/buggregator/trap/commit/7c80552635d0703e2cbd15bde3a76eedc5adcb08))

## [1.7.1](https://github.com/buggregator/trap/compare/v1.7.0...v1.7.1) (2024-05-24)


### Bug Fixes

* update release-token ([#94](https://github.com/buggregator/trap/issues/94)) ([51f187b](https://github.com/buggregator/trap/commit/51f187b743941093a33d86daba2ba5c815dd62de))

## [1.7.0](https://github.com/buggregator/trap/compare/1.6.0...v1.7.0) (2024-05-24)


### Features

* add box-project/box, composer-require-checker and composer-normalize PHARs ([d86a1e0](https://github.com/buggregator/trap/commit/d86a1e04d5512f32adfa643d0ac43f3c888aa64a))
* add docker compose support ([d86a1e0](https://github.com/buggregator/trap/commit/d86a1e04d5512f32adfa643d0ac43f3c888aa64a))
* add initial Makefile ([3d1738f](https://github.com/buggregator/trap/commit/3d1738fff0e0784a67930340bee7d493ffeacba5))
* add support for pest-php ([340c5eb](https://github.com/buggregator/trap/commit/340c5eb941bc8b805db1cb39cb2bde7259a42911))
* Makefile now builds trap PHAR locally using `make phar` command ([d86a1e0](https://github.com/buggregator/trap/commit/d86a1e04d5512f32adfa643d0ac43f3c888aa64a))
* use latest version from auto-incrementing file ([f7b9210](https://github.com/buggregator/trap/commit/f7b9210ad152347963956d3bfcd56e2206a44a67))


### Bug Fixes

* add cache into the `Info::version()` method; move version.json into `resources` dir ([eb129ba](https://github.com/buggregator/trap/commit/eb129ba460c95755302890ae910f4649fb27d11b))
* cache version variable ([46b2460](https://github.com/buggregator/trap/commit/46b2460edef7f6239df6d6b2e00b49e82b1d5cdd))
* return experimental, if version is not found ([a39cdd9](https://github.com/buggregator/trap/commit/a39cdd90f401e1c20b9e831bb01f5721edf4a921))
* set `console` renderer by default again. ([b6ad654](https://github.com/buggregator/trap/commit/b6ad65463b55afd0670b46b96b95197f2061e573))
* use .build directory for all development tools ([1f49bb8](https://github.com/buggregator/trap/commit/1f49bb8e0249a01d7080ea6bedeea6b6e6ae80b2))


### Documentation

* fix link to logo in readme; add `support` shield ([#83](https://github.com/buggregator/trap/issues/83)) ([23ebc91](https://github.com/buggregator/trap/commit/23ebc91337ec5a943e7f2245de3ad944abfe4e67))
* replace DIV with P around IMG ([4169ae2](https://github.com/buggregator/trap/commit/4169ae28a11a0e5fd38219612bf79cdaa021d44f))
* replace DIV with P tag to be more readable in packagist page ([9594a1d](https://github.com/buggregator/trap/commit/9594a1dadc6e5d0bdf02ad6f8c5f9ec24be738de))


### Code Refactoring

* github workflows ([a108476](https://github.com/buggregator/trap/commit/a108476c674fac90f08e0576fb480946cc211293))
