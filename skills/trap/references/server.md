# Server

Full reference: <https://github.com/buggregator/trap/blob/master/docs/configuration.md>.

## Install

Ask the user before installing: it changes their dependencies.

- Composer, as a dev dependency: `composer require --dev buggregator/trap -W`. Gives the server
  (`vendor/bin/trap`) and the functions `trap()`, `tr()`, `td()`.
- Without touching the project: the Phar (`https://github.com/buggregator/trap/releases/latest/download/trap.phar`)
  or the self-contained binary from the releases page. They run the server only: dumps then come from Symfony
  `dump()` or the integrations, as `trap()` is not installed. The binary has no ext-zlib: a module that takes a
  compressed request (a Sentry SDK compresses by default) answers `415`, and the HTTP dump stores one as sent; take
  Composer or the Phar for those.

## Start

```bash
vendor/bin/trap --mcp            # console output, the MCP server on port 8000
vendor/bin/trap --mcp --ui       # plus the web UI at http://127.0.0.1:8000 for the user to watch
vendor/bin/trap --mcp -s         # no console output: the agent reads only through MCP
```

Run it as a background process and keep it for the session: events live in its memory and a restart drops them.
The buffer keeps the last 200 events (`maxEvents` of `trap.xml`); a pinned event is pushed out last.
Sentry and OpenTelemetry traces are kept apart from the events, up to 10 000 spans and transactions
(`TRAP_TELEMETRY_MAX_SPANS`), see [mcp.md](mcp.md#traces). Keep the process ID to stop it later:
`vendor/bin/trap --mcp & echo $!` and `kill <pid>` in a POSIX shell; in PowerShell see
[the Windows recipe](#a-trap-of-your-own-in-powershell). Other Traps may run on the machine: stop only yours. `-vv` prints the server's debug messages and errors, such as a port it can't listen on or a profile
it can't import.

## Ports

Every port takes every protocol; the defaults are the ports the clients send to by default.

| Port   | Default port of                                                     |
|--------|---------------------------------------------------------------------|
| `9912` | `trap()`, VarDumper server, `trap()::profile()`                     |
| `9913` | `trap()::logger()`, Monolog socket handler                          |
| `1025` | SMTP                                                                |
| `8000` | HTTP: Sentry, cron pings, Ray, profiles, HTTP dumps, web UI and MCP |
| `4318` | OTLP/HTTP                                                           |
| `9003` | Xdebug step debugging, only with `--xdebug`                         |

- Other ports: `-p9912 -p8000` or `TRAP_TCP_PORTS=9912,8000`; the MCP port: `--mcp=8001` or `TRAP_MCP_PORT`.
  `mcp.php` reads `TRAP_MCP_PORT` too.
- The HTTP API, the `/api/...` routes the UI and [tests.md](tests.md) read, answers on every port Trap takes HTTP on,
  the MCP and UI ports included, with `--ui` or without: a request to one of its routes, as `GET /api/events`, is
  no HTTP dump. `--api=<port>` or `TRAP_API_PORT` keeps it to that port; one that is no TCP port listens on
  `TRAP_API_HOST`, `127.0.0.1` by default. Every run keeps the events for it.
- With the web UI on a TCP port, the UI answers `GET /`, its files, a browser `GET` of a
  UI page (`/smtp`, `/logs`, `/sentry/...`, `/{type}/{uuid}`) and any `/api/...` call from a UI page; every other
  request, an `OPTIONS` too, stays an HTTP dump. The UI sends no CORS headers: open it from Trap itself.
  The UI's `/api/...` routes, event files and WebSocket answer only the UI's own pages and clients without an
  `Origin` header: a page of another origin (another port too) gets `403 origin_foreign`, one with `Origin: null`
  (the sandboxed frame of an `html` event, `file://`) `403 origin_null`. Without `Sec-Fetch-Site` (plain HTTP on a
  LAN or Docker IP) the `Origin` has to match `Host`: a reverse proxy there keeps the browser's `Host` with its port
  (nginx `proxy_set_header Host $http_host;`), else the WebSocket and changes get `403`. Their events, Sentry's
  `/api/{project}/envelope/` too, are taken as before.
  The UI on a port of its own (`--ui=8080`) takes no HTTP events, though its setup guide shows that port in the
  DSNs: send HTTP to a TCP port, `8000` by default. With `--xdebug` the setup guide shows the debugger port too.
- A Trap of your own beside the user's: one port takes everything,
  `TRAP_TCP_PORTS=18000 TRAP_MCP_PORT=18000 vendor/bin/trap --mcp`. Point the clients at it:
  `VAR_DUMPER_SERVER=127.0.0.1:18000`, `TRAP_MONOLOG_PORT=18000`, `TRAP_PROFILER_PORT=18000`, and the URLs of the
  integrations. Add `--xdebug=19003` to step through code beside the user's IDE on `9003`.
- A port another process holds: Trap prints `Can't listen on port <port>: <reason>. Retrying every second.` once,
  keeps retrying it and works on the others. `4318` is often held by an OpenTelemetry Collector or Jaeger: leave it
  out with `TRAP_TCP_PORTS=1025,8000,9912,9913`. On Windows and macOS Trap binds `127.0.0.1:4318` while that process
  holds `0.0.0.0:4318`, and then takes the local traffic meant for it.
- The ports held but MCP not answering: a Trap or Buggregator Server of the user runs without `--mcp`. Ask the user
  to restart it with `--mcp`, or run yours on other ports and point the application there.

### A Trap of your own in PowerShell

```powershell
Get-NetTCPConnection -State Listen -LocalPort 18000, 19003 -ErrorAction SilentlyContinue   # nothing: both free
$php = php -r 'echo PHP_BINARY;'   # php may be a .bat wrapper: its PID would be cmd's, and stopping it leaves PHP
$log = Join-Path ([IO.Path]::GetTempPath()) 'trap-18000'
$env:TRAP_TCP_PORTS = '18000'; $env:TRAP_MCP_PORT = '18000'
$trap = Start-Process $php 'vendor/bin/trap','--mcp','--xdebug=19003' -PassThru -WindowStyle Hidden `
    -RedirectStandardOutput "$log.out" -RedirectStandardError "$log.err"
Remove-Item Env:TRAP_TCP_PORTS, Env:TRAP_MCP_PORT   # $env: lasts for the rest of the shell
# ... the runs ...
Stop-Process -Id $trap.Id
```

- `Start-Process` takes the environment of the shell: set the variables before it, remove them after, or the next
  commands of the shell, the application among them, get them too.
- The console output goes to the temp directory, out of the project: `Get-Content "$log.out" -Tail 20`.
- Code to step through blocks at its breakpoints: start it the same way, in the background, with
  `'-d','xdebug.mode=debug','-d','xdebug.client_port=19003','-d','xdebug.start_with_request=yes'` before the script.

## TLS

Every port also takes TLS, so an application set up for `https://`, `smtps://` or `tls://` reaches Trap without
changes to its scheme. With ext-openssl Trap generates a self-signed certificate for `localhost`, `127.0.0.1` and
`::1` and prints its path at startup (`TLS  Self-signed certificate: …`).

- Clients check the certificate by default: turn the check off in the client (`verify_peer=0` in a Symfony Mailer
  DSN, `'http_ssl_verify_peer' => false` in sentry-php), or ask the user for a trusted one, e.g. from mkcert, and
  start Trap with `TRAP_TLS_CERT` and `TRAP_TLS_KEY`.
- TLS 1.2 only, HTTP/1.1 only. Details: <https://github.com/buggregator/trap/blob/master/docs/tls.md>.

## Another host

An application in Docker, WSL or a VM reaches Trap on the host only when Trap listens beyond the loopback:

```bash
export TRAP_MCP_TOKEN="$(openssl rand -hex 32)"
TRAP_TCP_HOST=0.0.0.0 vendor/bin/trap --mcp --api=8001
```

- In the container, the host is `host.docker.internal` (Docker Desktop; on Linux add
  `--add-host=host.docker.internal:host-gateway`): `VAR_DUMPER_SERVER=host.docker.internal:9912`,
  `TRAP_MONOLOG_HOST=host.docker.internal`, a DSN with that host.
- With a token set, every MCP request carries `Authorization: Bearer <token>`; `mcp.php` sends `TRAP_MCP_TOKEN`.
  A token keeps others on the network out of the MCP tools, which read and delete every event.
- The HTTP API and the web UI ask for no token: on a non-loopback host anyone who reaches their port reads and
  deletes the events, and drives the Xdebug debugger when it runs. Keep the API on a loopback port of its own (`--api=8001`, as above), and the UI off or on a
  loopback port of its own (`TRAP_UI_PORT`, `TRAP_UI_HOST`). Trap warns at startup of both.

## Settings

Environment variables win over CLI options, which win over `trap.xml` of the package
(`vendor/buggregator/trap/trap.xml`). Server variables of note: `TRAP_TCP_PORTS`, `TRAP_TCP_HOST`, `TRAP_MCP_PORT`,
`TRAP_MCP_HOST`, `TRAP_MCP_TOKEN`, `TRAP_API_PORT`, `TRAP_API_HOST`, `TRAP_UI_PORT`, `TRAP_UI_HOST`, `TRAP_TLS_CERT`, `TRAP_TLS_KEY`,
`TRAP_MEMORY_LIMIT` (512M, for large profiles), `TRAP_HTTP_MAX_BODY_SIZE` (128M; a request body past it, counted plain
as sent, chunked by its data without the framing, and compressed after decoding, gets `413` and the connection is
closed; its former name `TRAP_HTTP_MAX_INFLATED_SIZE` still works, and the new name wins when both are set),
`TRAP_XDEBUG_PATH`, `TRAP_XHPROF_PATH`, `TRAP_SPX_PATH` (the directories of profiles to pick up), `TRAP_PHPSPY_PATH`,
`TRAP_PHPSPY_PERIOD` (phpspy traces followed as they grow, see [profiling.md](profiling.md#profile-from-outside)),
`XDEBUG_PROXY_ENABLED` (`true` turns the debugger on as `--xdebug` does), `TRAP_XDEBUG_PORT`, `TRAP_XDEBUG_IDE`,
`TRAP_XDEBUG_MODE`, `TRAP_XDEBUG_ALLOW_EVAL`, `TRAP_XDEBUG_ALLOW_CONTROL` (the debugger of `--xdebug`, see
[xdebug.md](xdebug.md)), `TRAP_XDEBUG_TRACE_PATH`, `TRAP_XDEBUG_TRACE_MAX_UPLOAD`, `_MAX_SIZE`, `_KEEP` (Xdebug
traces, see [profiling.md](profiling.md#trace-the-calls)), `TRAP_TRACES_MAX_SPANS`, `TRAP_TRACES_TTL` (the
OpenTelemetry spans the console keeps to print a trace as a tree), `TRAP_TELEMETRY_MAX_SPANS`, `_MAX_LOGS`,
`_MAX_METRICS` (the traces, logs and metrics of the web UI's Sentry pages and of `traces_list`). `TRAP_LIFELINE`, or
the `--lifeline` option `trap()::serve()` passes: Trap stops once the last connection that presented its token closes,
or with none in 60 s, see [tests.md](tests.md#setup-and-cleanup).
