---
name: trap
description: Debug or profile a running PHP application through Buggregator Trap and its MCP tools. Use when reading what the application sent at runtime (dumps, logs, exceptions, mails, requests, traces, profiles, CSP violations, cron runs, HTML pages, raw bytes no protocol took), pointing it at Trap, stepping through PHP code with Xdebug, calling Trap MCP tools such as `events_list`, writing a test that reads Trap through trap()::client() or starts it with trap()::serve(), or when code calls trap(), tr() or td().
---

# Trap

Trap is a local debug server: it catches what the application sends and keeps it in memory as **events**, which
the agent reads back through Trap's MCP tools.

## Steps

1. **Detect.** From the project root run `php <skill-dir>/scripts/detect.php`. Done when you know whether Trap is
   installed with MCP support, whether its MCP endpoint answers, which channels the project can send through, and
   which profilers PHP has. The report names the references its findings need. Its port probes may leave an
   empty event in a Trap that listens there.
2. **Start the server** when MCP doesn't answer: run `vendor/bin/trap --mcp` (or the `trap` that detect found) as a
   background process of your shell tool (`run_in_background`, `nohup … &`, `Start-Process`): it runs until
   stopped. Then run detect once more. MCP still silent, Trap missing, or its
   ports held by another process → [server.md](references/server.md); ask the user before changing their setup.
   The events live in that process only: a restart loses them.
3. **Pick the client.** With Trap's tools in your tool list (`events_list`, `event_get`…, often under a prefix such
   as `mcp__trap__`), call them. Otherwise call the same tools with `php <skill-dir>/scripts/mcp.php`, see
   [mcp.md](references/mcp.md#two-clients).
4. **Run the loop**, once per attempt:
   1. `events_list` with `{"limit": 0}` → keep `cursor`, the cursor of now;
   2. trigger the code: the test, the command, the request;
   3. `events_wait` with `{"since": "<cursor>", ...filter}` → the first event, at once if it is there;
   4. once the code has finished, `events_list` with `{"since": "<cursor>"}` → all the events of the run, each
      with its `uuid`; `event_get` with `{"uuid": "<uuid>"}` gives the full text of one.

   What to add to the code or the settings first, and how to read the result, is in the reference for the task.
5. **Clean up.** Done when a grep of the files you touched finds none of the `trap()`, `tr()`, `td()`, `dump()`,
   logger or profiling calls you added, the settings you changed to reach Trap are restored unless the user keeps
   them, and the events of your runs are deleted: `event_delete` by `uuid`, or `events_clear` with `since` set to the
   cursor taken before your first run, and the Trap you started is stopped. The user sees the same events in the
   console and the web UI.

## References

| Reference                                         | Read when                                                                                                                                                  |
| ------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| [mcp.md](references/mcp.md)                       | Reading events, traces and logs of Sentry and OpenTelemetry, N+1 queries, cron jobs: the tools, filters, the script for agents without MCP                 |
| [tests.md](references/tests.md)                   | Writing a PHP test that waits for or asserts on the events, traces or log lines the code sent: `trap()::client()`, marks, `waitFor()`, `trap()::serve()`   |
| [dumps-and-logs.md](references/dumps-and-logs.md) | Seeing values or the code path at runtime: `trap()`, `tr()`, `td()`, `dump()`, `trap()::logger()`                                                          |
| [profiling.md](references/profiling.md)           | Finding why code is slow or takes memory: `trap()::profile()`, the profilers, reading a profile; Xdebug function traces                                    |
| [xdebug.md](references/xdebug.md)                 | Stopping at a line or an exception and stepping through PHP code with Xdebug or PHP Debugger: `--xdebug`, breakpoints, variables, `xdebug_*` tools         |
| [workers.md](references/workers.md)               | Debugging RoadRunner, Swoole, FrankenPHP, Octane or queue workers: reloads, volume, memory leaks                                                           |
| [integrations.md](references/integrations.md)     | Pointing Sentry (Crons and ping URLs too), Monolog, Ray, a mailer, OTel or VarDumper at Trap, a `4xx` they get; a scenario's output; tying logs to a trace |
| [csp.md](references/csp.md)                       | Fixing a Content Security Policy: a Report-Only policy that reports to Trap, reading the violations, browser reports                                       |
| [html.md](references/html.md)                     | Showing the user a page of your own in the web UI, reading a page a job or a tool posted, or bytes no protocol took: `html` events                         |
| [server.md](references/server.md)                 | Installing, starting Trap, its ports, the web UI, TLS, an application in Docker or on another host, the token, limits, `trap.xml`                          |

Edge cases beyond these are in the full documentation: <https://github.com/buggregator/trap/tree/master/docs>.

Events carry request bodies, headers, mails and tokens as sent: quote only what the task needs.
