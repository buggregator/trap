# `events_facets`

Counts the values of the events that match a [filter](event_filter.md): of `type`, `project` and each
[field](event_filter.md#fields), the most frequent first. It shows what there is before `events_list` narrows to it.

Before the contract: none in Trap; `events_facets` in Server, which counted its own facets (machines, environments,
users, channels, levels, releases, tags) with filter arguments of its own.
Schemas: [input](../schemas/events_facets.input.json), [output](../schemas/events_facets.output.json).

## Arguments

| Argument | Type              | Default | Meaning                                                             |
| -------- | ----------------- | ------- | ------------------------------------------------------------------- |
| filter   |                   |         | The arguments of [the event filter](event_filter.md)                |
| `fields` | string or list    | all     | The facets to count: `type`, `project` or names of the event fields |
| `limit`  | integer, 1 to 100 | 20      | The most values of each facet                                       |

A name in `fields` that is neither `type`, `project` nor a field of any event type, and an empty `fields`, are
[argument errors](../conventions.md#errors).

## Output

```json
{
    "total": 3,
    "facets": {
        "type": {"values": [{"value": "monolog", "count": 3}], "distinct": 1},
        "project": {"values": [{"value": "default", "count": 3}], "distinct": 1},
        "level": {"values": [{"value": "ERROR", "count": 2}, {"value": "INFO", "count": 1}], "distinct": 2},
        "channel": {"values": [{"value": "app", "count": 3}], "distinct": 1}
    },
    "complete": true
}
```

- `total` is the number of matching events.
- `facets` has a facet for each name counted that a matching event has; none has the others. A facet lists its
  `values` by `count`, the highest first, equal counts by the bytes of the value; `distinct` is the number of
  different values, the ones past `limit` too.
- `count` is the number of matching events that have the value. An event counts once for a value its field lists
  twice, as `exception` does for a chain of two exceptions of one type.
- `complete: false` tells that the call ran out of time, as `events_list` does on its
  [time limit](events_list.md#time-limit), before checking all the events: the counts are of the events checked.
- An event changed while the call counts, as by its `replace_key`, is counted as it is now; an event added meanwhile
  may be left out.

## Counting as `where` matches

A value of a field is counted as [`where`](event_filter.md#fields) matches it, so passing it back lists its `count`
events:

- Strings that differ only in case are one value, as `where` matches in any case. One final line break is no
  difference either. The output gives the spelling most of its events have, without that line break unless it is the whole value.
- A server folds case as its `where` does; Trap folds with simple Unicode case folding, which merges a few rare
  letters PCRE keeps apart, as U+0390 and U+1FD3.
- A number is one value with equal numbers. Where a field holds numbers and numeric strings both, a number passed
  back also matches the numeric strings equal to it, and a string the numbers whose decimal form it is.
- A value that is not valid UTF-8 is output with U+FFFD in place of the bad bytes, and passed back it matches
  nothing.

`type` and `project` are counted as their arguments match them, as written: projects `Shop` and `shop` are two
values.

`events_list` with `{"where": {"level": "ERROR"}}` and the same filter lists the 2 events of `level` above.

## Not in the count

- Traces, logs of `logs_list`, user feedback and cron check-ins are not events and are not counted.
- A value with `*` passed back to `where` is a pattern there: it may match more than `count` events.
