# `event_get`

Reads one event by its UUID: as text to read, by default, or as the structured event the web UI gets, for code.

Before the contract: `get_event` in Trap, `event_get` with the raw payload in Server.
Schemas: [input](../schemas/event_get.input.json), [output](../schemas/event_get.output.json).

## Arguments

| Argument     | Type                  | Default | Meaning                                                    |
| ------------ | --------------------- | ------- | ---------------------------------------------------------- |
| `uuid`       | string, required      |         | The UUID of the event, from `events_list` or `events_wait` |
| `format`     | `text` or `payload`   | `text`  | What to return                                             |
| `max_length` | integer, 100 or more  | 50 000  | `text` only: the length to cut the text at                 |

- `max_length` with `format: payload` fails the call: it would cut nothing.

## `format: text`

One text item in `content`, no `structuredContent`. So the tool declares no `outputSchema`; see
[Structured output](../conventions.md#structured-output). The text holds:

1. The header line: the type, the UUID, the time in ISO 8601 UTC, the project; then `updated in place by replace key
   …`, `sticky` and `pinned` when they hold. Line breaks, other control characters and backticks of the key are
   spaces, so the header stays one line.
2. The summary of the event, as `events_list` gives it.
3. An empty line, then the text of the event: as the server renders the event type for a reader, as a Sentry event
   with its exception chain or a dump as the console prints it.

- A text longer than `max_length` characters is cut, and the text says so.
- An asset is a line of the text with its name, type and size; the text holds no bytes.

```text
smtp event 0b9e4a1c-... at 2026-12-07T10:10:42.033+00:00, project default, pinned
Order confirmed from shop@example.com to ann@example.com

...
```

## `format: payload`

The event as an object in `structuredContent`, with the [event fields](../conventions.md#event-fields) and these:

| Field             | Type   | Present                       | Meaning                                                         |
| ----------------- | ------ | ----------------------------- | --------------------------------------------------------------- |
| `summary`         | string | always                        | The summary of the event, as `events_list` gives it             |
| `fields`          | object | when the event has fields     | The fields `events_list` filters by with `where`                |
| `payload`         | object | unless omitted                | The payload of the event type, as the web UI reads it           |
| `payload_omitted` | object | when the payload is left out  | Why; see below                                                  |
| `assets`          | array  | when the event has assets     | Its [assets](../conventions.md#assets): attachments, raw bytes  |

```json
{
    "uuid": "0b9e4a1c-...",
    "type": "smtp",
    "project": "default",
    "timestamp": 1765102242.033412,
    "is_pinned": true,
    "summary": "Order confirmed from shop@example.com to ann@example.com",
    "fields": {"subject": "Order confirmed", "from": ["shop@example.com"], "to": ["ann@example.com"]},
    "payload": {"subject": "Order confirmed", "html": "<p>...</p>", "text": "...", "attachments": ["..."]},
    "assets": [
        {
            "uri": "buggregator://events/0b9e4a1c-.../assets/7f3e...",
            "name": "invoice.pdf",
            "mime_type": "application/pdf",
            "size": 48213
        }
    ]
}
```

- `payload` is the whole payload, not the preview the web UI gets in its list.
- `payload` has the shape the web UI reads for the event type; the contract does not fix it beyond being an object.
- A link to an asset that the web UI payload holds, as the URL of a mail attachment, is the asset URI in `payload`
  too, so the client reads it over MCP with the same token.
- Binary data that no protocol took has its metadata in `payload` (size, guessed format, entropy) and its bytes in
  `assets`.
- `content` holds a `resource_link` for each asset, and the JSON copy of the object only when the server is asked to
  send it; see [Structured output](../conventions.md#structured-output). A client of protocol `2025-03-26` gets
  no `resource_link`, which that version lacks: the JSON copy, with the URIs in `assets`, is all it gets.

### Large payloads

A payload whose JSON is larger than 1 MiB is left out: the result has the other fields, `assets` among them, and

```json
"payload_omitted": {"reason": "too_large", "size": 13002342, "limit": 1048576}
```

`size` is the size of the payload's JSON in bytes. `format: text` still reads such an event, cut to `max_length`.

## Errors

- No event of the `uuid`: deleted, pushed out by newer events, or mistyped: a result with `isError: true` of
  [kind](../conventions.md#error-kinds) `not_found` that tells to call `events_list` for the current UUIDs.
- No `uuid`, an unknown `format`, `max_length` below 100 or with `format: payload`, an argument the tool does not
  take: an [argument error](../conventions.md#errors).

## Annotations

`readOnlyHint: true`, `openWorldHint: false`.

## The old route

`get_event` in Trap is a [renamed tool](../conventions.md#renamed-tools) of `event_get`:

- It takes `id` for `uuid`, and `max_length`; not `format`.
- It returns the text, as `format: text` does.
- The Server's `event_get` with the raw payload has no old route: its name is the new one. Its clients get the text
  by default and pass `format: payload`, whose `payload` field is what the old tool returned in the `payload` of the
  event, with two changes:
  - links to assets in the payload, as `/api/smtp/attachments/<uuid>/preview/<attachment>` in the HTML of a mail,
    are [asset URIs](../conventions.md#assets) now, read with `resources/read`;
  - a payload larger than 1 MiB is left out, with `payload_omitted`, where Server 2.21 returned it whole.
