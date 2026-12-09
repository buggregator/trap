# Receiving profiles

Trap receives profiles of XHProf, Xdebug, Excimer (Speedscope), SPX and pprof, over HTTP or from a directory,
the stack samples of [phpspy and reli-prof](#phpspy-and-reli-prof) over HTTP or from a directory as they grow,
collapsed stacks over HTTP, the profiles [Sentry SDKs](#sentry-profiles) send with their transactions,
and of the [Blackfire probe](blackfire.md) in place of its agent, and shows them in the console and the [web UI](web-ui.md), which also compares two profiles; AI agents analyze them with the [MCP tools](mcp.md#profiles).
To profile your own code, see [Profiling code](profiling.md). Xdebug function traces, every call with its
arguments, are a separate kind: see [Xdebug traces](xdebug-traces.md).

The web UI names the format of a profile and the file it was read from, and its views offer only the metrics the
profile measures: a profile without CPU time or memory doesn't show them, and a memory profile opens on memory.
It names the counts by what they count: calls, samples, the calls SPX saw at its sampling ticks, or the sample type
of a pprof profile, such as `inuse_objects`. A sampled profile (phpspy, reli-prof, collapsed stacks, a sampled
Speedscope profile, pprof counting samples) says so, with the number of samples and the sampling period when known.

The `profiler` events carry this in their payload, for the web UI and the
[Buggregator Server](https://github.com/buggregator/server) alike: `metrics`, the measured ones of `wt`, `cpu`, `mu`
and `pmu`; `sampled: true` when `ct` counts samples, with `samples` and `period_ns` when known; `count_type` when `ct`
counts neither calls nor samples (`sampled calls` of SPX, a pprof sample type).

## Endpoints

Trap receives profiles on any of its ports:

| Endpoint                        | Format                                                                          |
|---------------------------------|---------------------------------------------------------------------------------|
| `POST /api/profiler/store`      | XHProf, as Buggregator Server takes it                                          |
| `POST /api/profiler/xdebug`     | Xdebug cachegrind files                                                         |
| `POST /api/profiler/speedscope` | Speedscope JSON, e.g. from Excimer; also any JSON starting with `$schema`       |
| `POST /api/profiler/pprof`      | pprof, gzipped or not, from any language: Go, Java, Python, Rust and so on      |
| `POST /api/profiler/spx`        | SPX full reports, see [SPX](spx.md#send-a-report)                               |
| `POST /api/profiler/phpspy`     | phpspy and reli-prof traces, gzipped or not, see [below](#phpspy-and-reli-prof) |
| `POST /api/profiler/collapsed`  | Collapsed stacks `frame;frame;frame count`, gzipped or not                      |

Speedscope, pprof, SPX, phpspy and collapsed stacks take the metadata in the query: `name`, `app_name`, `hostname`
and `tags[key]=value`; Speedscope, phpspy and collapsed stacks also take `period`, and Speedscope and collapsed
stacks `clock`. For example, a Go service:

```bash
curl -s http://localhost:6060/debug/pprof/profile?seconds=10 \
  | curl --data-binary @- 'http://127.0.0.1:9912/api/profiler/pprof?app_name=billing'
```

## phpspy and reli-prof

[phpspy](https://github.com/adsr/phpspy) and [reli-prof](https://github.com/reliforp/reli-prof) sample the stack
of a running PHP process from outside, with no extension and no code change. Send their text output to
`/api/profiler/phpspy`:

```bash
phpspy -p <pid> -H 99 -o trace.txt          # or: reli inspector:trace -p <pid> -o trace.txt
curl --data-binary @trace.txt 'http://127.0.0.1:9912/api/profiler/phpspy?period=0.0101&name=worker'
```

- `ct` counts the samples a function is on the stack in. With `period`, the sampling period in seconds
  (`1 / rate`: `0.0101` for phpspy's default 99 Hz), Trap also shows the wall time: the samples times the period.
  Without `period`, a trace with the timestamps of `phpspy -d t` gives it: phpspy writes no sample while the
  process runs no PHP, so Trap takes the shortest time between the successive samples of a process that comes
  five times (twice in a short trace), as of a worker that waits for work most of the time. That takes a process
  that runs PHP for two periods in a row now and then: give `period` for one that wakes only for a moment, for
  a trace of a filter (`-f`), which skips samples, and when phpspy warns `decrease sample rate`.
  A trace of several processes (`-P`) needs `-d tp`, which tells their samples apart.
- Trap reads phpspy's default output and its single-line mode (`-1`), with the metadata phpspy adds (`-r`, `-m`,
  `-d`, `-e` and the like) skipped. A sample longer than phpspy's output buffer (`-b`, 4096 bytes by default, which the
  stack of a framework app often passes) comes in chunks, which Trap puts together; a sample with a lost chunk is
  dropped, as is one whose last chunk doesn't come within 1 000 samples, and one that phpspy truncated keeps the
  frames it has, as a root of its own. A sample cut off at the end of the trace, as by `head -c`, is dropped too.
  reli-prof's `phpspy` and `phpspy_with_opcode` templates are read too.
- File-scope code (`<main>`) at the root of every sample is `main()`, as in XHProf; next to other roots, such as of
  truncated samples, it stays a function of its own under a synthetic `main()`. Functions of the same name in
  different files, such as closures before PHP 8.4 or the file-scope code of included files, are told apart by the
  file: `{closure} (/app/routes.php)`, `<main> (/app/index.php)`.
- A body is up to 8 MB; a gzipped one may decompress to 32 MB: `gzip -c trace.txt | curl --data-binary @- ...`.
  A trace is rejected with `400` past 10 000 frames in a sample, 500 000 samples, 2 000 000 frames in all,
  4 000 000 lines (or records in single-line mode), 100 000 frames waiting in the chunks of unfinished samples,
  a line not ended past 16 MB, or 50 000 functions; fewer functions when Trap's memory runs low, as a kept profile
  takes about 2 KB a function.
- The `format` of the profile in the [MCP tools](mcp.md#profiles) is `Phpspy`.

### Follow the traces as they grow

phpspy and reli-prof write one trace for as long as they run. Trap follows the traces in the `TRAP_PHPSPY_PATH`
directory as they are written, and shows the profile while the process runs:

```bash
TRAP_PHPSPY_PATH=/tmp/phpspy TRAP_PHPSPY_PERIOD=0.0101 vendor/bin/trap --ui
phpspy -p <pid> -o /tmp/phpspy/worker.txt   # or: reli inspector:trace -p <pid> -o /tmp/phpspy/worker.txt
```

- A file is a trace when its first record is a phpspy frame or metadata; the name doesn't matter.
- A trace grows into one profile, updated in place in the web UI and the MCP tools every 5 seconds, or longer when
  its build takes long, up to a minute. Until it ends, the profile has a replace key, its own ID: the web UI marks
  it «live» (see [Events updated in place](web-ui.md#events-updated-in-place)). The event takes the time of its
  latest update, so it stays among the newest. A profile deleted while its trace grows comes back with the next
  update.
- A trace that grows no more for 10 seconds ends its profile, and the console prints it then; so does a trace
  removed. phpspy writes nothing while PHP waits, so a worker idle between requests makes a profile of each burst
  of work: a trace that grows after its end starts a new profile where the last one ended, with the period that
  `-d t` measured before.
- A profile past the limits of the endpoint of samples, frames, lines or functions ends, and the next one goes on
  from there.
- A trace written anew at its path or truncated starts a new profile from its start; so does a trace moved or
  renamed in the directory, at its new path. Trap tells a trace written anew by its file and by its bytes at the
  start and before where it ended: one with the same bytes there, as of a process idle in the same stack without
  `-d t`, is taken for the old one going on.
- At a line that is not phpspy's, past the limits of the frames of a sample, of a line or of the frames waiting in
  chunks, past a limit of the profile before its first sample, or when the profile can't be built, as with
  a `TRAP_PHPSPY_PERIOD` too long for its samples, Trap stops reading the trace, ends its profile with the samples
  read before and warns in the console. The trace is not read again until it is written anew.
- A file Trap can't read, as a trace phpspy writes as root, is skipped with a warning; a trace being read ends its
  profile 10 seconds later, and goes on where it ended when it grows and can be read.
- Up to 8 traces are followed at once; the others wait, with a warning, until one of them ends. Each takes
  an eighth of the memory left when it starts, up to the nodes of a profile sent to the endpoint.
- `TRAP_PHPSPY_PERIOD` is the sampling period in seconds, as `period` of the endpoint; without it, the timestamps
  of `-d t` give it.
- Traces written before Trap started are skipped unless they grow; one that grows is read from its start.

Collapsed stacks, as `stackcollapse-phpspy.pl`, Excimer and other flame graph tools write them, go to
`/api/profiler/collapsed`: a stack from the root and its count per line. The count is of samples; `period` turns it
into time, the wall time, or the CPU time with `clock=cpu`. A root named by a `.php` path, as Excimer names
file-scope code, is `main()`. The limits of lines, frames and functions are the same; the `format` is `Collapsed`.
Collapsed stacks of SPX count microseconds, not samples: send an SPX profile to `/api/profiler/spx`. reli-prof's
`converter:folded` keeps the file and line in every frame, so each line of a function would be a function of its
own: send the reli-prof trace itself to `/api/profiler/phpspy`.

## Sentry profiles

A Sentry SDK with profiling on sends a `profile` item in the envelope of a transaction: the stacks it sampled while
the transaction ran. sentry-php takes them with [Excimer](https://www.mediawiki.org/wiki/Excimer) every 10 ms.
Install `sentry/sentry` and the `excimer` extension, point the DSN at Trap as in [Sentry](sentry.md#receive-events),
and set both sample rates:

```php
\Sentry\init([
    'dsn' => 'http://sentry@127.0.0.1:8000/1',
    'traces_sample_rate' => 1.0,
    'profiles_sample_rate' => 1.0,
]);
```

Trap makes a `profiler` event of the profile, besides the trace of the transaction:

- The `format` is `Sentry` and the name is the transaction's. The tags are `sentry.trace_id`,
  `sentry.transaction_id`, `environment`, `release` and `platform`.
- A sample stands for the wall time until the next one, the last one for the mean interval. There is no CPU time or
  memory, and `ct` counts the samples; samples taken at the same time count once. A profile of fewer than two
  samples, or of samples all taken at once, makes no event.
- Only the samples of the thread of the transaction count, or of the first thread sampled when the profile names
  none. A root named by a `.php` path, file-scope code, is `main()`, as for Excimer's own profiles.
- The web UI labels the profile `sentry`, tells the number of samples and their interval, and hides CPU and memory.
  The trace page of the transaction links to the profile while it is stored.
- The profile lands in the default project, whatever the `X-Buggregator-Project` header of the envelope.

Profiles of the format version 1 are read; continuous profiling (`profile_chunk` items) is not.
A profile that is not valid is dropped with a warning in the console, and the rest of the envelope is kept.
The SDK gets its answer when the profile is built: a profile waits for the other profiles Trap builds, and with
4 builds waiting already it is dropped with a warning.
A `profile` item over 1 MB is not read, nor are the items after it, as for any text item of an envelope; sentry-php
sends the profile after its transaction.

## Recursion in the call graph

The Call graph of the [web UI](web-ui.md) draws a node per recursion level, as XHProf names them: `foo`, `foo@1`,
`foo@2`. The «Collapse recursion» switch, which the UI remembers, draws a node per function instead:

- A function that calls itself has an edge to itself; a call back up a cycle through other functions is drawn
  beside the nodes.
- A node costs as much as the outermost calls of the function, so a recursion does not count many times over.
  When the profile counts calls, not samples, the name adds the recursive ones: `foo (12x, 9 recursive)`.
- An edge sums the calls between two functions the same way. Profiles with a call tree (Xdebug, Speedscope, SPX,
  pprof, phpspy, collapsed stacks) give it exactly. XHProf and Blackfire profiles have only the calls between
  recursion levels, so an edge leaves out a call that went deeper in the recursion through another function.

## Directory watching

Trap also picks up profiler files from a directory:

- `TRAP_XHPROF_PATH` - XHProf files, by default from `xhprof.output_dir`
- `TRAP_XDEBUG_PATH` - Xdebug cachegrind files, compressed (`xdebug.use_compression`) or not, by default from
  `xdebug.output_dir` while `xdebug.mode` includes `profile`
- `TRAP_SPX_PATH` - SPX full reports, by default from `spx.data_dir` when ext-spx is loaded in Trap's PHP;
  see [SPX](spx.md#watch-the-data-directory)
- `TRAP_PHPSPY_PATH` - phpspy and reli-prof traces, followed as they grow; see
  [Follow the traces as they grow](#follow-the-traces-as-they-grow)

The defaults are the INI settings of the PHP that runs Trap. A file Trap can't read is skipped, and a warning
in the console tells why.

## Compaction

Large profiles are compacted to the memory Trap has (see `TRAP_MEMORY_LIMIT` in
[Configuration](configuration.md#server-environment-variables)): calls of the same function
are merged, deep recursion is collapsed and the coldest calls are folded into `(other)` nodes;
the profile metadata tells how much was folded. One profile is built at a time.

## Xdebug and fibers

Xdebug profiles have no record of the fiber a call ran in. Trap tells the fiber stacks apart by the fiber switches
in the profile and restores the call tree of each fiber; the function a fiber runs becomes a root of its own beside
`{main}`, and its time also counts in the `Fiber->start()` or `Fiber->resume()` calls that ran it.
Fibers that make the same calls for the same time can't be told apart, so their calls may be swapped between them.
The `fibers` metadata tells how many roots ended in fiber stacks and their time and memory; the percentages of the
[MCP tools](mcp.md#profiles) leave them out of the total. The count is approximate: a call left without a caller
in a fiber stack counts too.

When Trap can't find the calls a call lists, that call keeps their cost as its own, the calls left without a caller
are shown as roots, and the `unlinked` metadata counts such calls; the log warns about them. The cost of a listed
call that is in the profile then counts twice: in its caller and in its root.
