<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\Caller;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\Cursor;
use Buggregator\Trap\Module\Mcp\WaitingTool;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

/**
 * Waits until `traces_list` with the same `since` and filter, `order: oldest` and `limit: count` lists `count`
 * traces, and returns that list.
 *
 * The call suspends the fiber of its request and the server goes on meanwhile. On each resume it checks only that
 * the trace store has changed since the last pass: a change of a trace, as a batch of its spans or an error of it,
 * gets the list collected again from the original `since`. A trace counts once a change makes it match the filter,
 * so the filter is the condition to wait for, as `has_root: true` for a service done with the request. A pass that
 * runs out of time is followed by another one. A pass stops when the client disconnects.
 *
 * @internal
 *
 * @psalm-import-type TraceRow from ListTraces
 * @psalm-import-type TracePage from ListTraces
 */
final class WaitForTraces implements WaitingTool
{
    public const DEFAULT_TIMEOUT = 30.0;

    /**
     * Seconds at most: the common MCP clients give up on a call after 60 seconds, and a wait answered after that
     * is lost.
     */
    public const MAX_TIMEOUT = 50.0;

    public const DEFAULT_COUNT = 1;
    public const MAX_COUNT = 50;

    public function __construct(
        private readonly TelemetryStore $store,
        private readonly ListTraces $list,
        private readonly Caller $caller,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'traces_wait';
    }

    #[\Override]
    public function title(): string
    {
        return 'Wait for traces';
    }

    #[\Override]
    public function description(): string
    {
        return \sprintf(
            'Waits until traces changed after `since` match the filter of `traces_list`, instead of polling it. '
            . 'Call it after triggering the code, such as sending a request. The result is what `traces_list` with '
            . 'the same arguments and `limit: count` returns once it holds `count` traces; after `timeout` seconds '
            . '(%d by default, %d at most) it is what that call returns then, possibly no traces, with '
            . '`timed_out: true`, which is not an error. A trace comes in parts, as an SDK sends its spans in '
            . 'batches and each service of a distributed trace its own: a trace counts once a change makes it match '
            . 'the filter, so put the condition to wait for in the filter: `has_root: true` for the root of the '
            . 'service, a sign that it is done with the request; `spans` for the spans you need, as '
            . '`{"op": "db*"}`; `min_spans`; `has_errors: true`. Such as `{"since": cursor, "trace_id": id, '
            . '"has_root": true}`, then read the trace with `trace_get` and `format: spans`. Without `since` it waits '
            . 'for the traces changed after the call starts; to be safe take a `cursor` from `traces_list` with '
            . '`limit: 0` before triggering the code. Pass the returned `cursor` to the next wait or `traces_list` '
            . 'to miss nothing.',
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
                    'description' => 'The opaque `cursor` to wait from: the traces changed after it count, also the '
                        . 'ones that changed before this call. When omitted or empty, only the traces changed after '
                        . 'this call starts. All the traces for a cursor of an earlier run of Trap; a cursor of '
                        . 'another stream, as of `events_list`, fails the call.',
                ],
                ...TraceFilterArguments::schema(),
                'count' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_COUNT,
                    'default' => self::DEFAULT_COUNT,
                    'description' => 'The number of matching traces to wait for; the most traces to return.',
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
        \assert(\is_array($schema['properties']['traces']));
        $schema['properties']['traces']['description'] = 'Oldest change first.';
        $schema['properties']['has_more'] = [
            'type' => 'boolean',
            'description' => 'Matching traces were left out: past `count`, or unchecked as the time ran out.',
        ];
        $schema['properties']['timed_out'] = [
            'type' => 'boolean',
            'description' => 'Whether the time ran out, or the client disconnected, before the result held `count` '
                . 'traces; `traces` has those that changed.',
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
     * Outside a fiber it can't wait: it checks the traces once.
     *
     * @return array{traces: list<TraceRow>, cursor: non-empty-string, has_more: bool, timed_out: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        $now = $this->store->cursor();
        $since = ($arguments['since'] ?? '') === ''
            ? $now
            : Cursor::since($arguments, Cursor::TRACES, $this->store->id, $now);
        $filter = TraceFilterArguments::fromArguments($arguments, \microtime(true));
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
            $seen = $this->store->cursor();
            $page = $this->list->collect(
                $since,
                $filter,
                $count,
                // The full scan budget: a short `timeout` still gets the backlog of an older `since` checked
                budget: $page === null ? null : (float) \max(0, $deadline - \hrtime(true)) / 1e9,
                stop: $disconnected,
            );
            $complete = \count($page['traces']) >= $count;
            if ($complete || !$canWait || $this->isOver($deadline)) {
                return $this->result($page, !$complete);
            }

            // A pass out of time is followed by another one at once; a change during a pass moves the cursor past
            // `$seen` and gets a pass too
            do {
                \Fiber::suspend();
            } while (!$page['unchecked'] && $this->store->cursor() === $seen && !$this->isOver($deadline));

            if ($this->isOver($deadline)) {
                return $this->result($this->withoutEvicted($page), true);
            }
        }
    }

    private function isOver(int $deadline): bool
    {
        return \hrtime(true) >= $deadline || $this->caller->isDisconnected();
    }

    /**
     * Drops the traces gone from the store since the page was collected: a clear of the web UI doesn't move the
     * cursor of the store, so it wakes no wait.
     *
     * @param TracePage $page
     *
     * @return TracePage
     */
    private function withoutEvicted(array $page): array
    {
        $page['traces'] = \array_values(\array_filter(
            $page['traces'],
            fn(array $trace): bool => $this->store->trace($trace['trace_id']) !== null,
        ));

        return $page;
    }

    /**
     * @param TracePage $page
     *
     * @return array{traces: list<TraceRow>, cursor: non-empty-string, has_more: bool, timed_out: bool}
     */
    private function result(array $page, bool $timedOut): array
    {
        return [
            'traces' => $page['traces'],
            'cursor' => $this->list->cursor($page['cursor']),
            'has_more' => $page['has_more'],
            'timed_out' => $timedOut,
        ];
    }
}
