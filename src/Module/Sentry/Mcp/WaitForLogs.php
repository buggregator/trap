<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Caller;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\Cursor;
use Buggregator\Trap\Module\Mcp\WaitingTool;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Server\Telemetry\LogJournal;

/**
 * Waits until `logs_list` with the same `since` and filter, `order: oldest` and `limit: count` lists `count` lines,
 * and returns that list.
 *
 * The call suspends the fiber of its request and the server goes on meanwhile. On each resume it checks only that
 * the {@see LogJournal} has changed since the last pass: a line added, or a Monolog record updated in place, gets
 * the list collected again from the original `since`. A pass that runs out of time is followed by another one. A
 * pass stops when the client disconnects.
 *
 * @internal
 *
 * @psalm-import-type LogRow from ListLogs
 * @psalm-import-type LogPage from ListLogs
 */
final class WaitForLogs implements WaitingTool
{
    public const DEFAULT_TIMEOUT = 30.0;

    /**
     * Seconds at most: the common MCP clients give up on a call after 60 seconds, and a wait answered after that
     * is lost.
     */
    public const MAX_TIMEOUT = 50.0;

    public const DEFAULT_COUNT = 1;
    public const MAX_COUNT = 200;

    public function __construct(
        private readonly LogJournal $journal,
        private readonly ListLogs $list,
        private readonly Caller $caller,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'logs_wait';
    }

    #[\Override]
    public function title(): string
    {
        return 'Wait for logs';
    }

    #[\Override]
    public function description(): string
    {
        return \sprintf(
            'Waits until log lines added after `since` match the filter of `logs_list`, instead of polling it: '
            . 'Monolog records, Sentry logs and OpenTelemetry logs alike. Call it after triggering the code, such as '
            . 'sending a request. The result is what `logs_list` with the same arguments and `limit: count` returns '
            . 'once it holds `count` lines; after `timeout` seconds (%d by default, %d at most) it is what that call '
            . 'returns then, possibly no lines, with `timed_out: true`, which is not an error. A Monolog record '
            . 'updated in place by its replace key counts once, at its latest change; a line deleted before the wait '
            . 'returns does not count. The errors of one request: `{"since": cursor, "trace_id": id, "level": '
            . '["error", "fatal"]}`. Without `since` it waits for the lines added after the call starts; to be safe '
            . 'take a `cursor` from `logs_list` with `limit: 0` before triggering the code. Pass the returned '
            . '`cursor` to the next wait or `logs_list` to miss nothing.',
            self::DEFAULT_TIMEOUT,
            self::MAX_TIMEOUT,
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
                    'description' => 'The opaque `cursor` to wait from: the lines added after it count, also the '
                        . 'ones added before this call. When omitted or empty, only the lines added after this call '
                        . 'starts. All the lines for a cursor of an earlier run of Trap; a cursor of another stream, '
                        . 'as of `events_list`, fails the call.',
                ],
                ...LogLineFilter::schema(),
                'count' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_COUNT,
                    'default' => self::DEFAULT_COUNT,
                    'description' => 'The number of matching lines to wait for; the most lines to return.',
                ],
                'timeout' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => self::MAX_TIMEOUT,
                    'default' => self::DEFAULT_TIMEOUT,
                    'description' => 'Seconds to wait at most. To wait longer, call again with the returned cursor.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        $schema = $this->list->outputSchema();
        \assert($schema !== null && \is_array($schema['properties']) && \is_array($schema['required']));
        \assert(\is_array($schema['properties']['logs']));
        $schema['properties']['logs']['description'] = 'The first added first.';
        $schema['properties']['has_more'] = [
            'type' => 'boolean',
            'description' => 'Matching lines were left out: past `count`, or unchecked as the time ran out.',
        ];
        $schema['properties']['timed_out'] = [
            'type' => 'boolean',
            'description' => 'Whether the time ran out, or the client disconnected, before the result held `count` '
                . 'lines; `logs` has those that arrived.',
        ];
        $schema['required'][] = 'timed_out';

        return $schema;
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * Outside a fiber it can't wait: it checks the lines once.
     *
     * @return array{logs: list<LogRow>, total: int<0, max>, cursor: non-empty-string, has_more: bool, timed_out: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        $now = $this->journal->cursor();
        $since = ($arguments['since'] ?? '') === ''
            ? $now
            : Cursor::since($arguments, Cursor::LOGS, $this->journal->id, $now);
        $filter = LogLineFilter::fromArguments($arguments, \microtime(true));
        $count = \max(1, Arguments::integer($arguments, 'count', 1, self::MAX_COUNT) ?? self::DEFAULT_COUNT);
        $timeout = Arguments::number($arguments, 'timeout') ?? self::DEFAULT_TIMEOUT;
        $timeout <= self::MAX_TIMEOUT or throw new \InvalidArgumentException(
            \sprintf('`timeout` must be a number from 0 to %d.', self::MAX_TIMEOUT),
        );

        $deadline = \hrtime(true) + (int) ($timeout * 1e9);
        $canWait = \Fiber::getCurrent() !== null;
        $page = null;
        $disconnected = $this->caller->isDisconnected(...);
        while (true) {
            $seen = $this->journal->cursor();
            $page = $this->list->collect(
                $since,
                $filter,
                $count,
                // The full scan budget: a short `timeout` still gets the backlog of an older `since` checked
                budget: $page === null ? null : (float) \max(0, $deadline - \hrtime(true)) / 1e9,
                stop: $disconnected,
            );
            $complete = \count($page['logs']) >= $count;
            if ($complete || !$canWait || $this->isOver($deadline)) {
                return $this->result($page, !$complete);
            }

            // A pass out of time is followed by another one at once; a line added during a pass moves the cursor
            // past `$seen` and gets a pass too
            do {
                \Fiber::suspend();
            } while (!$page['unchecked'] && $this->journal->cursor() === $seen && !$this->isOver($deadline));

            if ($this->isOver($deadline)) {
                return $this->result($this->withoutGone($page), true);
            }
        }
    }

    private function isOver(int $deadline): bool
    {
        return \hrtime(true) >= $deadline || $this->caller->isDisconnected();
    }

    /**
     * Drops the lines gone since the page was collected, a deleted record or a log pushed out of its store: a line
     * going doesn't move the cursor of the journal, so it wakes no wait.
     *
     * @param LogPage $page
     *
     * @return LogPage
     */
    private function withoutGone(array $page): array
    {
        $logs = [];
        $seqs = [];
        foreach ($page['seqs'] as $i => $seq) {
            // A record updated since stays, as listed
            $row = $page['logs'][$i];
            $record = ($row['source'] ?? null) === LogLine::MONOLOG && \is_string($row['id'] ?? null);
            if ($this->journal->has($seq) || ($record && $this->journal->hasRecord((string) $row['id']))) {
                $logs[] = $page['logs'][$i];
                $seqs[] = $seq;
            }
        }

        $page['total'] = \max(0, $page['total'] - (\count($page['seqs']) - \count($seqs)));
        $page['logs'] = $logs;
        $page['seqs'] = $seqs;

        return $page;
    }

    /**
     * @param LogPage $page
     *
     * @return array{logs: list<LogRow>, total: int<0, max>, cursor: non-empty-string, has_more: bool, timed_out: bool}
     */
    private function result(array $page, bool $timedOut): array
    {
        return [
            'logs' => $page['logs'],
            'total' => $page['total'],
            'cursor' => $this->list->cursor($page['cursor']),
            'has_more' => $page['has_more'],
            'timed_out' => $timedOut,
        ];
    }
}
