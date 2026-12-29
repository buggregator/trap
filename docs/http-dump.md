# HTTP dumps

Trap dumps any HTTP request that no other module takes: the method, the URI, the headers, the cookies, the query and
the body, with uploaded files. Use it to see what a webhook, a browser form or an HTTP client really sends.

## Receive requests

Send the request to any port of Trap, e.g. `8000`:

```bash
curl -X POST 'http://127.0.0.1:8000/webhook?source=billing' -H 'Content-Type: application/json' -d '{"paid":true}'
```

Trap answers a dumped request with `404`.

To try it in a browser, open `http://127.0.0.1:8000/_debug`: any path ending with `_debug` shows a test form,
which posts to `/_debug/bar`. That request is dumped and answered with `200`. The form is a sandboxed page without
an origin: it can't call the HTTP API.

![http-dump](https://github.com/buggregator/trap/assets/4152481/48201ce6-7756-4402-8954-76a27489b632)

## Notes

- The requests of Sentry, [cron pings](sentry.md#crons) to `/ping/...`, Ray, the profilers, OpenTelemetry and
  [CSP reports](csp.md) and [HTML pages](html.md) go to their modules and are not dumped.
- The [HTTP API](http-api.md#port) answers its `/api/...` routes, e.g. `/api/events`, on every port unless it is
  kept to one. When the [web UI](web-ui.md) runs on the same port, it answers `/`, the paths of its files, e.g.
  `/favicon.ico`, and a browser opening a page of the UI, e.g. `/smtp`: see [Port](web-ui.md#port).
- The web UI lists the first 20 files uploaded with a request and downloads them. A file name and a media type keep
  their first KiB. When a file is left off the list or a name or type is cut, `request.files_truncated` is `true`.
- A body may be up to `TRAP_HTTP_MAX_BODY_SIZE` (default `128M`): a plain body as sent, a chunked one by its data
  without the chunk framing, and a compressed one after decoding too; a bigger one gets `413`, and so does a zstd
  frame that declares more content or a larger window: libzstd would allocate the window outside PHP's memory limit.
  A `Content-Length` past the limit is answered before the body is read. Trap then reads and drops the rest of the
  body for up to 2 seconds and closes the connection, so a client that sends the whole body before it reads still
  gets the `413`; the `400` and `501` below are answered the same way. See
  [Configuration](configuration.md#server-environment-variables).
- A `Content-Length` that is not a single number, e.g. empty, a list or a repeated header, gets `400` on any
  request, whatever its method and even with `Transfer-Encoding: chunked`, and the connection is closed the same way.
- A body with `Content-Encoding` is dumped decoded, with the headers as sent: `gzip`, `x-gzip`, `deflate` and `zlib`
  (the OpenTelemetry Collector's name for `deflate`) take ext-zlib, `br` ext-brotli and `zstd` ext-zstd. The header
  may list several codings, on one line or several, in any case; `identity` is skipped. A gzip body may hold several
  members.
- A body in a coding Trap can't decode, unknown (as Web Push `aes128gcm`) or without its extension, is dumped as
  sent, raw bytes and headers, under the same cut as any body below. A module that takes such a request (Sentry, Ray,
  the profilers, OpenTelemetry, the HTTP API, MCP and the others) answers `415 Unsupported Media Type` with
  `Accept-Encoding` naming the codings this Trap decodes, and the console tells why. A `Content-Encoding` that names
  no coding at all, as `utf-8` some clients send on a plain body, counts as unknown: the dump stores the body as
  sent, and a module answers `415`.
- A body that is not valid data of its coding, corrupted, cut short, or in another coding, gets `400` on every path.
  A `br` body cut short can't be told from a whole one: ext-brotli doesn't report it, and the decoded part is kept.
- An event keeps the first 128 KiB of a body, and the feed of the web UI gets the first 32 KiB; a longer body is
  cut there, with `request.body_truncated` set to `true` and the size of the whole body in `request.body_size`. The
  web UI shows the whole size with «cut» on the card of the feed and says where the body is cut; its cURL copy and
  raw request carry only that start of the body and open with a comment line that says so. The console prints the
  first 256 bytes. A cut doesn't split a UTF-8 character.
- The fields of a form, url-encoded or multipart, go to `request.post` with `request.body` left empty, under the
  same limits: their names and values together, in their order, up to 128 KiB in the event and 32 KiB in the feed,
  and 1000 fields at most, nested ones included. The value at the limit keeps its start, the fields after it are
  dropped, and `request.post_truncated` is `true`; the web UI then says the form fields are cut, as it says for
  `request.files_truncated` that the file list is. Uploaded files are kept whole. A url-encoded body over 4 MB is
  not parsed: it stays in `request.body`, cut as any other body, and `request.post` is empty.
- A body sent with `Transfer-Encoding: chunked` is dumped decoded, with `Content-Length` in place of `Transfer-Encoding`;
  `Transfer-Encoding` wins over a `Content-Length` sent with it. Before `chunked` it may list `gzip`, `x-gzip` and
  `deflate`, decoded with ext-zlib. Any other transfer coding, or these without ext-zlib, gets `501 Not Implemented`,
  and a `Transfer-Encoding` that doesn't end with `chunked` gets `400`, on every request: transfer codings belong to
  the connection, not to what the application sent.
