<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Log\LogLine;
use Buggregator\Trap\Client\Api\Trace\Trace;

/**
 * What tells one stream of items from another for the terminal methods they share: its routes, the parameters it
 * sends them, its items, and how an item is keyed and named.
 *
 * The queries hold the arguments in one form for every stream: the filter, `since`, `limit`, `order` (`newest` or
 * none), `search` with `regex`, and `count` and `timeout` of a wait. A stream turns them into the parameters of its
 * routes.
 *
 * @template T of object
 *
 * @internal
 */
final class Stream
{
    /**
     * @param non-empty-string $list The route of the list.
     * @param non-empty-string $wait The route of the wait.
     * @param positive-int $maxCount The most items one wait call waits for.
     * @param non-empty-string $noun The plural of an item, for messages.
     * @param \Closure(list<array<array-key, mixed>>): list<T> $models The models of the items of an answer.
     * @param \Closure(T): string $key The ID of an item, the same across its versions.
     * @param \Closure(T): string $line One line about an item, for messages.
     * @param \Closure(array<non-empty-string, mixed>, bool): array<non-empty-string, mixed> $parameters The query of
     *        the list, or of the wait when told so, of the arguments.
     */
    public function __construct(
        public readonly string $list,
        public readonly string $wait,
        public readonly int $maxCount,
        public readonly string $noun,
        public readonly \Closure $models,
        public readonly \Closure $key,
        public readonly \Closure $line,
        public readonly \Closure $parameters,
    ) {}

    /**
     * @param int|null $maxLength Reads the text of each event, cut at it: 100 to 50 000.
     *
     * @return self<Event>
     */
    public static function events(Caller $client, ?int $maxLength = null): self
    {
        return new self(
            list: '/api/events',
            wait: '/api/events/wait',
            maxCount: 50,
            noun: 'events',
            models: static fn(array $items): array => \array_map(
                static fn(array $item): Event => Event::fromArray($item, $client, $maxLength),
                $items,
            ),
            key: static fn(Event $event): string => $event->uuid,
            line: static fn(Event $event): string => "{$event->type} {$event->uuid}: {$event->summary}",
            parameters: static function (array $arguments, bool $wait): array {
                $arguments = self::ordered(self::matched($arguments, 'match'), $wait);
                // A wait takes `*` for any type; a list takes pages of 50 by default
                $wait and $arguments += ['type' => '*'];
                $wait or $arguments += ['limit' => 50];

                return $arguments;
            },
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
            list: '/api/traces/find',
            wait: '/api/traces/find/wait',
            maxCount: 50,
            noun: 'traces',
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
            // The routes take the arguments of `traces_list` and `traces_wait` as they are: `spans` as JSON
            parameters: static function (array $arguments, bool $wait): array {
                isset($arguments['spans']) and $arguments['spans'] = \json_encode(
                    $arguments['spans'],
                    \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION,
                );
                isset($arguments['timeout']) and $arguments['timeout'] = self::duration($arguments['timeout']);

                return $arguments;
            },
        );
    }

    /**
     * @return self<LogLine>
     */
    public static function logs(Caller $client): self
    {
        return new self(
            list: '/api/logs',
            wait: '/api/logs/wait',
            maxCount: 100,
            noun: 'log lines',
            models: static fn(array $items): array => \array_map(
                static fn(array $item): LogLine => LogLine::fromArray($item, $client),
                $items,
            ),
            key: static fn(LogLine $line): string => $line->id,
            line: static fn(LogLine $line): string => "{$line->level} {$line->id}: {$line->body}",
            parameters: static function (array $arguments, bool $wait): array {
                // A list of sources or levels is one parameter, its values joined by commas
                foreach (['source', 'level'] as $name) {
                    /** @var mixed $list */
                    $list = $arguments[$name] ?? null;
                    /** @var list<string> $list */
                    \is_array($list) and $arguments[$name] = \implode(',', $list);
                }

                return self::ordered(self::matched($arguments, 'match'), $wait);
            },
        );
    }

    /**
     * A pattern as the parameter of its own the route takes it in, rather than `search` with `regex`.
     *
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return array<non-empty-string, mixed>
     */
    private static function matched(array $arguments, string $name): array
    {
        if (($arguments['regex'] ?? false) === true) {
            /** @psalm-suppress MixedAssignment */
            $arguments[$name] = $arguments['search'];
            unset($arguments['search']);
        }
        unset($arguments['regex']);

        /** @var array<non-empty-string, mixed> */
        return $arguments;
    }

    /**
     * Oldest first unless `newest`: the default of the event and log routes is the newest first. A wait in seconds as
     * the duration the routes take.
     *
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return array<non-empty-string, mixed>
     */
    private static function ordered(array $arguments, bool $wait): array
    {
        $newest = ($arguments['order'] ?? null) === 'newest';
        unset($arguments['order']);
        $wait || !$newest and $arguments['order'] = 'oldest';
        isset($arguments['timeout']) and $arguments['timeout'] = self::duration($arguments['timeout']);

        return $arguments;
    }

    /**
     * Seconds as milliseconds, at least one: the routes take no wait of 0.
     */
    private static function duration(mixed $seconds): string
    {
        /** @var float $seconds The queries hold `timeout` in seconds */
        return \sprintf('%dms', \max(1.0, \round($seconds * 1000.0)));
    }
}
