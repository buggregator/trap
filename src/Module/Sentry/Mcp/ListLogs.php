<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\Cursor;
use Buggregator\Trap\Module\Mcp\Tool\Scan;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogFilter;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogJournal;
use Buggregator\Trap\Support\TimeSlice;

/**
 * The one log stream of `/api/logs` for agents, read by cursor: Monolog records, Sentry logs and OpenTelemetry logs
 * in the order the {@see LogJournal} numbers them, under the {@see LogLineFilter}.
 *
 * @internal
 *
 * @psalm-type LogRow = array<non-empty-string, mixed>
 * @psalm-type LogPage = array{
 *     logs: list<LogRow>,
 *     seqs: list<int<1, max>>,
 *     total: int<0, max>,
 *     cursor: int<0, max>,
 *     has_more: bool,
 *     unchecked: bool,
 * }
 */
final class ListLogs implements Tool
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 200;

    public function __construct(
        private readonly LogJournal $journal,
        private readonly Scan $scan,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'logs_list';
    }

    #[\Override]
    public function title(): string
    {
        return 'List logs';
    }

    #[\Override]
    public function description(): string
    {
        return 'Lists the application logs of every source in one stream: Monolog records, Sentry logs and '
            . 'OpenTelemetry logs. A line has its `source` (`monolog`, `sentry`, `otel`), a `level` of one '
            . 'vocabulary (`trace`, `debug`, `info`, `warn`, `error`, `fatal`; Monolog `WARNING` is `warn`, `NOTICE` '
            . '`info`, `CRITICAL`, `ALERT` and `EMERGENCY` `fatal`) with the level as sent in `level_name`, the '
            . 'message in `body`, the Monolog `channel` or the `service_name` of a Sentry or OpenTelemetry log, '
            . '`trace_id` and `span_id` when known, `attributes`: `context` and `extra` of a Monolog record, the '
            . 'attributes of the others as sent, and `timestamp`: when the line was made, Unix seconds, the '
            . 'microseconds as the fraction. The `id` of a Monolog line is its event UUID for `event_get`. Returns '
            . 'the lines added after the `since` cursor, the first added first, and a new opaque `cursor`: to see '
            . 'only the lines of the code you run next, call it with `limit: 0` for the cursor of now, run the code, '
            . 'then call it with `since` set to that cursor, or wait for them with `logs_wait`. A Monolog record '
            . 'updated in place by its replace key is listed again with the same `id`. When `has_more` is true, call '
            . 'again with the returned cursor to get the rest. `order: newest` gives the latest `limit` lines by '
            . '`timestamp`, newest first, those without one last. `total` counts all the matching lines. All the '
            . 'logs of one request: `trace_id`, the ID `trace_get` reads. Narrow by `source`, `level`, `channel`, '
            . '`service`, `trace_id`, `span_id`, `project`, the time the line was made (`from`, `to`, such as `15m` '
            . 'for the last 15 minutes) and `search`. '
            . \sprintf(
                'A call stops checking lines after %s seconds, as a long search may take longer: then `has_more` is '
                . 'true, and with `order: oldest` the returned cursor goes on from the first unchecked line.',
                \round($this->scan->budget, 3),
            );
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => [
                    'type' => 'string',
                    'description' => 'The opaque `cursor` of a previous call: only the lines added or changed after '
                        . 'it. All the lines when omitted or empty, and for a cursor of an earlier run of Trap; a '
                        . 'cursor of another stream, as of `events_list`, fails the call.',
                ],
                ...LogLineFilter::schema(),
                'order' => [
                    'type' => 'string',
                    'enum' => ['oldest', 'newest'],
                    'default' => 'oldest',
                    'description' => '`oldest`: the lines in the order they were added, to page with `cursor`. '
                        . '`newest`: the latest `limit` lines by `timestamp`, newest first, those without one last; '
                        . '`has_more` tells that others were left out, and `cursor` still gives only the lines added '
                        . 'after this call.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'The most lines to return. `0` returns no lines, only the `cursor` of the latest '
                        . 'line added or changed, to read or wait for the lines after it; it takes no other argument.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        $nullableString = ['type' => ['string', 'null']];

        return [
            'type' => 'object',
            'properties' => [
                'logs' => [
                    'type' => 'array',
                    'description' => 'The first added first; with `order: newest` the newest `timestamp` first.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'source' => ['type' => 'string', 'enum' => LogFilter::SOURCES],
                            'id' => [
                                'type' => 'string',
                                'description' => 'Of a Monolog line, its event UUID for `event_get`.',
                            ],
                            'level' => [
                                'type' => 'string',
                                'description' => 'Of the vocabulary, or the level as sent in lower case when it has '
                                    . 'no match there.',
                            ],
                            'level_name' => ['type' => 'string', 'description' => 'The level as sent.'],
                            'body' => ['type' => 'string', 'description' => 'The message.'],
                            'channel' => $nullableString + ['description' => 'Of a Monolog record.'],
                            'service_name' => $nullableString + ['description' => 'Of a Sentry or OpenTelemetry log.'],
                            'trace_id' => $nullableString,
                            'span_id' => $nullableString,
                            'timestamp' => [
                                'type' => ['number', 'null'],
                                'description' => 'When the line was made, for a Monolog record when Trap received it: '
                                    . 'Unix seconds, the microseconds as the fraction; passed back as `from` or `to`, '
                                    . 'it takes this line in. Null when the line was sent without a time, or with one '
                                    . 'before 1970 or past the year 9999.',
                            ],
                            'project' => ['type' => 'string'],
                            'attributes' => [
                                'description' => '`context` and `extra` of a Monolog record; the attributes of a '
                                    . 'Sentry or OpenTelemetry log as sent, null for none.',
                            ],
                        ],
                        'required' => [
                            'source', 'id', 'level', 'level_name', 'body', 'channel', 'service_name', 'trace_id',
                            'span_id', 'timestamp', 'project', 'attributes',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'total' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'description' => 'All the lines of the stream that match the filter, whatever `since`, `order` '
                        . 'and `limit`; a lower bound when the time ran out.',
                ],
                'cursor' => ['type' => 'string', 'description' => 'The `since` of the next call.'],
                'has_more' => [
                    'type' => 'boolean',
                    'description' => 'Matching lines were left out: past `limit`, or unchecked as the time ran out.',
                ],
            ],
            'required' => ['logs', 'total', 'cursor', 'has_more'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * @return array{logs: list<LogRow>, total: int<0, max>, cursor: non-empty-string, has_more: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        $limit = Arguments::integer($arguments, 'limit', 0, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;
        if ($limit === 0) {
            $other = \array_diff(\array_map(\strval(...), \array_keys($arguments)), ['limit']);
            $other === [] or throw new \InvalidArgumentException(\sprintf(
                '`limit: 0` returns only the cursor of the latest line and takes no other argument; got `%s`.',
                \implode('`, `', $other),
            ));

            $cursor = $this->journal->cursor();

            return [
                'logs' => [],
                'total' => \count($this->journal->entries()),
                'cursor' => $this->cursor($cursor),
                'has_more' => false,
            ];
        }

        $since = Cursor::since($arguments, Cursor::LOGS, $this->journal->id, $this->journal->cursor());
        $filter = LogLineFilter::fromArguments($arguments, \microtime(true));
        $newest = Arguments::choice($arguments, 'order', ['oldest', 'newest']) === 'newest';
        $page = $this->collect($since, $filter, $limit, $newest);

        return [
            'logs' => $page['logs'],
            'total' => $page['total'],
            'cursor' => $this->cursor($page['cursor']),
            'has_more' => $page['has_more'],
        ];
    }

    /**
     * The matching lines added or changed after a cursor, as {@see self::call()} lists them, and the count of all the
     * matching lines.
     *
     * @param int<0, max> $since
     * @param int<1, max> $limit
     * @param float|null $budget Seconds to check lines for, when fewer than the {@see Scan} budget.
     * @param (\Closure(): bool)|null $stop Whether to stop checking lines before the time runs out.
     *
     * @return LogPage `unchecked`: the time ran out, or `$stop` said so, before all the lines after `$since` were
     *         checked; `seqs` are the numbers of the listed lines.
     *
     * @throws ToolError When the regular expression of the search fails on a line.
     */
    public function collect(
        int $since,
        LogLineFilter $filter,
        int $limit,
        bool $newest = false,
        ?float $budget = null,
        ?\Closure $stop = null,
    ): array {
        $start = $this->journal->cursor();
        $entries = $this->journal->entries();
        $after = \array_filter($entries, static fn(int $seq): bool => $seq > $since, \ARRAY_FILTER_USE_KEY);
        $before = \array_diff_key($entries, $after);
        $newest and $after = \array_reverse($after, true);

        $budget = \max(0.0, \min($this->scan->budget, $budget ?? $this->scan->budget));
        $deadline = \hrtime(true) + (int) ($budget * 1e9);
        $slice = new TimeSlice(Scan::SLICE, checkEvery: 16);
        // Out of time, the first line is still checked, so a call going on from an interrupted one makes progress
        $checked = 0;

        /** @var list<array{int<1, max>, LogLine, float|null}> $matched */
        $matched = [];
        $total = 0;
        $pastLimit = false;
        $unchecked = null;
        foreach ($after as $seq => $entry) {
            if ($checked++ > 0 && (\hrtime(true) >= $deadline || ($stop !== null && $stop()))) {
                $unchecked = $seq;
                break;
            }

            $line = $this->match($seq, $entry, $filter);
            $slice->tick();
            if ($line === null) {
                continue;
            }

            ++$total;
            if ($newest || \count($matched) < $limit) {
                $matched[] = [$seq, $line, self::time($line)];
            } else {
                // Walked on for `total` only
                $pastLimit = true;
            }
        }

        if ($newest) {
            // Stable: among equal times, the later added first, as walked
            \usort($matched, static fn(array $a, array $b): int => ($a[2] === null) <=> ($b[2] === null)
                ?: ($b[2] ?? 0.0) <=> ($a[2] ?? 0.0));
            $pastLimit = \count($matched) > $limit;
            $matched = \array_slice($matched, 0, $limit);
        }

        // `newest` leaves out the lines past `limit` for good; `oldest` goes on after the last listed line, else
        // after the last checked one
        $cursor = match (true) {
            $newest => $start,
            $pastLimit => $matched[$limit - 1][0],
            $unchecked !== null => \max($since, $unchecked - 1),
            default => $start,
        };
        $hasMore = $pastLimit || $unchecked !== null;

        // The lines before `since` count in `total` only, while the time lasts
        if ($unchecked === null) {
            foreach ($before as $seq => $entry) {
                if ($checked++ > 0 && (\hrtime(true) >= $deadline || ($stop !== null && $stop()))) {
                    break;
                }

                $this->match($seq, $entry, $filter) === null or ++$total;
                $slice->tick();
            }
        }

        return [
            'logs' => \array_map(static fn(array $match): array => self::row($match[1], $match[2]), $matched),
            'seqs' => \array_column($matched, 0),
            'total' => $total,
            'cursor' => $cursor,
            'has_more' => $hasMore,
            'unchecked' => $unchecked !== null,
        ];
    }

    /**
     * @param int<0, max> $seq
     *
     * @return non-empty-string
     */
    public function cursor(int $seq): string
    {
        return Cursor::encode(Cursor::LOGS, $this->journal->id, $seq);
    }

    /**
     * @return LogRow
     */
    private static function row(LogLine $line, ?float $time): array
    {
        $json = $line->json();
        $json['timestamp'] = $time;

        return $json;
    }

    /**
     * The timestamp of a line; null for a line without a time, and for one that no time argument takes, before
     * 1970 or past the year 9999, so that a listed timestamp passed back as `from` or `to` never fails.
     */
    private static function time(LogLine $line): ?float
    {
        return $line->time === null || $line->time < 0.0 || $line->time > Time::MAX_TIMESTAMP
            ? null
            : $line->time;
    }

    /**
     * @return LogLine|null Null for a line the filter leaves out, or one gone while the walk was suspended.
     */
    private function match(int $seq, Event|Log $entry, LogLineFilter $filter): ?LogLine
    {
        if (!$this->journal->has($seq)) {
            return null;
        }

        if ($entry instanceof Log) {
            if (!$filter->wants($entry->source->value)) {
                return null;
            }
            $line = LogLine::fromLog($entry);
        } else {
            $line = LogLine::fromEvent($entry);
            if ($line === null) {
                return null;
            }
        }

        return $filter->matches($line, self::time($line)) ? $line : null;
    }
}
