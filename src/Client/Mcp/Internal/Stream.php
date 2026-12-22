<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Mcp\Event;
use Buggregator\Trap\Client\Mcp\LogLine;
use Buggregator\Trap\Client\Mcp\Mark;
use Buggregator\Trap\Client\Mcp\Trace;

/**
 * What tells one stream of items from another for the terminal methods they share: its tools, its items, and how
 * an item is keyed and named.
 *
 * @template T of object
 *
 * @internal
 */
final class Stream
{
    /**
     * @param non-empty-string $list The `*_list` tool.
     * @param non-empty-string $wait The `*_wait` tool.
     * @param non-empty-string $items The key of the items in the output.
     * @param positive-int $maxCount The most items one wait call waits for.
     * @param non-empty-string $noun The plural of an item, for messages.
     * @param \Closure(Mark): non-empty-string $cursor The cursor of the stream in a mark.
     * @param \Closure(list<array<array-key, mixed>>): list<T> $models The models of the items of an answer.
     * @param \Closure(T): string $key The ID of an item, the same across its versions.
     * @param \Closure(T): string $line One line about an item, for messages.
     */
    public function __construct(
        public readonly string $list,
        public readonly string $wait,
        public readonly string $items,
        public readonly int $maxCount,
        public readonly string $noun,
        public readonly \Closure $cursor,
        public readonly \Closure $models,
        public readonly \Closure $key,
        public readonly \Closure $line,
    ) {}

    /**
     * @return self<Event>
     */
    public static function events(Caller $client): self
    {
        return new self(
            list: 'events_list',
            wait: 'events_wait',
            items: 'events',
            maxCount: 50,
            noun: 'events',
            cursor: static fn(Mark $mark): string => $mark->events,
            models: static fn(array $items): array => \array_map(
                static fn(array $item): Event => Event::fromArray($item, $client),
                $items,
            ),
            key: static fn(Event $event): string => $event->uuid,
            line: static fn(Event $event): string => "{$event->type} {$event->uuid}: {$event->summary}",
        );
    }

    /**
     * @param non-empty-string|null $project The single project of the query: the rows read that part of a trace.
     *
     * @return self<Trace>
     */
    public static function traces(Caller $client, ?string $project): self
    {
        return new self(
            list: 'traces_list',
            wait: 'traces_wait',
            items: 'traces',
            maxCount: 50,
            noun: 'traces',
            cursor: static fn(Mark $mark): string => $mark->traces,
            models: static fn(array $items): array => \array_map(
                static fn(array $item): Trace => Trace::fromArray($item, $client, $project),
                $items,
            ),
            key: static fn(Trace $trace): string => $trace->traceId,
            line: static fn(Trace $trace): string => \sprintf(
                '%s %s: %d spans, %s',
                $trace->traceId,
                $trace->transactionName ?? '(no root)',
                $trace->spanCount,
                $trace->status,
            ),
        );
    }

    /**
     * @return self<LogLine>
     */
    public static function logs(Caller $client): self
    {
        return new self(
            list: 'logs_list',
            wait: 'logs_wait',
            items: 'logs',
            maxCount: 200,
            noun: 'log lines',
            cursor: static fn(Mark $mark): string => $mark->logs,
            models: static fn(array $items): array => \array_map(
                static fn(array $item): LogLine => LogLine::fromArray($item, $client),
                $items,
            ),
            key: static fn(LogLine $line): string => $line->id,
            line: static fn(LogLine $line): string => "{$line->level} {$line->id}: {$line->body}",
        );
    }
}
