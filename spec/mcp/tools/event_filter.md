# The event filter

`events_list`, `events_wait`, `events_clear` and `events_facets` take the same filter. An event must match all the
arguments given.
Schema: [event_filter.json](../schemas/event_filter.json).

| Argument  | Type           | Matches                                                                      |
| --------- | -------------- | ---------------------------------------------------------------------------- |
| `type`    | string or list | Events of this type or of any of these                                       |
| `project` | string or list | Events of this project or of any of these; `default` for those sent without  |
| `from`    | [time](#time)  | Events caught at this time or later                                          |
| `to`      | [time](#time)  | Events caught at this time or earlier                                        |
| `search`  | string         | Events whose summary or text holds these [words](#search)                    |
| `regex`   | boolean        | `true` makes `search` a PCRE pattern without delimiters, matched in any case |
| `where`   | object         | Events whose [fields](#fields) match all the given ones                      |

## Conditions that take nothing

A condition that takes nothing fails the call, an [argument error](../conventions.md#errors), rather than being left
out: an empty list
of `type` or `project`, `where` without fields, `regex` without `search`, a field in `where` no event type has, a
boolean value in `where`. Left out, it would widen the call, and `events_clear` would delete every event.

## Time

`from` and `to` take a time in one of three forms:

- **A number**: a [`timestamp`](../conventions.md#time), Unix seconds, whole or with the microseconds as the
  fraction. It is an exact moment: an event's own `timestamp` passed back takes that event in. A string of digits is
  not a number. A negative number fails the call.
- **ISO 8601**, UTC when without an offset. It stands for the whole span of its last written unit: `to: "2026-12-07"`
  takes the events of that whole day, `to: "2026-12-07T10:00"` those of 10:00 too.
- **A duration** back from now, the unit in lower case: `30s`, `5m`, `2h`, `1d`, `1w`. `5M` fails the call rather than
  meaning 5 minutes; so does a duration over 100 years. `events_wait` counts it back from the start of the wait.

## Search

`search` takes words. Every tool of the contract with a `search` reads its words the same way: here, in
`traces_list` and in `logs_list`. An empty `search` fails the call in all of them, as a condition that takes
nothing.

- Every word must occur in the text, in any order, as a part of a word too: `pay decl` finds `Payment declined`.
- `"quoted text"` is one phrase, matched as written but for case; a quote left unclosed runs to the end.
- Case is ignored for Latin letters; other letters match as written.
- `regex: true` takes `search` whole as a PCRE pattern without delimiters instead, matched in any case.
- `search` looks through the summary and the text of an event as `event_get` gives it without the header line.
- A server MAY search only the start of a long text; Trap searches the first 64 KB.
- A pattern that hits a PCRE limit fails the call with a result of [kind](../conventions.md#error-kinds)
  `limit_exceeded`, and `events_clear` deletes nothing then.

The old `list_events`, `wait_for_events` and `clear_events` of Trap take words too: `clear_events` with
`search: "foo bar"` deletes the events that hold both words anywhere, not only `foo bar` as written.

## Fields

`where` matches the fields of an event: the values a server reads out of its payload, the same that `events_list`
returns in `fields`.

- A string matches the whole value in any case, and `*` stands for any characters. A number matches an equal number.
  A list of values matches when any of them does.
- A field with a list of values, as `to` of a mail, matches when any of its values does.
- An event without the field does not match: a field of another type matches nothing.

Every server of the contract has at least these fields; it MAY have more, and the description of `events_list`
lists all of its own.

| Type        | Fields                                                                                     |
| ----------- | ------------------------------------------------------------------------------------------ |
| `var-dump`  | `label`, `value_type`                                                                      |
| `monolog`   | `level`, `channel`, `trace_id`                                                             |
| `sentry`    | `level`, `exception` (the types of the chain), `environment`, `release`, `trace_id`        |
| `smtp`      | `subject`, `from`, `to`, `cc`, `bcc` (the addresses, or the names without one), `trace_id` |
| `http-dump` | `method`, `path`, `host`, `trace_id`                                                       |
| `profiler`  | `name` (the application or the file), `trace_id`                                           |

The `from` field of a mail is its sender, unrelated to the `from` time.

`trace_id` ties an event to a trace, for [`trace_get`](trace_get.md) and the `trace_id` filter of
[`logs_list`](logs_list.md). It is read, as the web UI reads it:

- of a Monolog record, from `extra.trace_id` or `context.trace_id`;
- of a Sentry event, from its `trace` context;
- of a mail or an HTTP dump, from a `sentry-trace`, `traceparent` or `X-Trace-Id` header, the first in this order that holds a valid trace ID, in lower case;
- of a profile, from the `trace_id` of its metadata, as a Sentry SDK sends it with a transaction.
