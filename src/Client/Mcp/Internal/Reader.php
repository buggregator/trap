<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Mcp\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Client\Mcp\Page;
use Buggregator\Trap\Client\Mcp\WaitResult;

/**
 * The terminal methods every stream shares: pages, the whole stream, the first item, the cursor of now and waits.
 *
 * The arguments it takes are the query's own, with durations already fixed as timestamps; it adds `since`, `limit`,
 * `order`, `count` and `timeout` as each call needs them.
 *
 * @see spec/mcp/conventions.md#reading-a-stream
 *
 * @template T of object
 *
 * @internal
 */
final class Reader
{
    /** The most items {@see WaitTimeout::describe()} lists. */
    private const DESCRIBE_LIMIT = 50;

    /**
     * @param Stream<T> $stream
     */
    public function __construct(
        private readonly Caller $client,
        private readonly Stream $stream,
    ) {}

    /**
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return Page<T>
     *
     * @throws McpException
     */
    public function page(array $arguments): Page
    {
        return $this->list($arguments);
    }

    /**
     * One page, and the answer it came in, for the fields a stream adds to a page.
     *
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return array{Page<T>, array<array-key, mixed>}
     *
     * @throws McpException
     */
    public function pageAndAnswer(array $arguments): array
    {
        $answer = $this->client->structured($this->stream->list, $arguments, Limits::SCAN);

        return [new Page(...$this->read($answer, $this->stream->list)), $answer];
    }

    /**
     * Pages in oldest order until no matching item is left. An item changed while paging is listed again; it keeps
     * the place of its first version, with the data of its latest.
     *
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return list<T>
     *
     * @throws McpException
     */
    public function all(array $arguments): array
    {
        $items = [];
        do {
            $page = $this->list($arguments);
            foreach ($page->items as $item) {
                $items[($this->stream->key)($item)] = $item;
            }
            $arguments['since'] = $page->cursor;
        } while ($page->hasMore);

        return \array_values($items);
    }

    /**
     * The first match, going on through the empty pages a server's time limit cuts.
     *
     * In newest order the returned cursor stays at the latest change and would skip the items left out, so the same
     * call repeats, with the query's own `since`, until the client's timeout runs out.
     *
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return T|null
     *
     * @throws ScanIncomplete
     * @throws McpException
     */
    public function first(array $arguments, bool $newest): ?object
    {
        $arguments['limit'] = 1;
        $deadline = \microtime(true) + $this->client->timeout;
        while (true) {
            $page = $this->list($arguments);
            if ($page->items !== []) {
                return $page->items[0];
            }
            if (!$page->hasMore) {
                return null;
            }

            if ($newest) {
                \microtime(true) < $deadline or throw new ScanIncomplete(
                    "`{$this->stream->list}` in newest order got only pages cut by the server's time limit within "
                    . "{$this->client->timeout} s: a match may be left unchecked. Narrow the filter, or take a "
                    . 'client with a longer timeout.',
                    $this->stream->list,
                    $arguments,
                );
                continue;
            }

            $arguments['since'] = $page->cursor;
        }
    }

    /**
     * The cursor of now: `limit: 0` and nothing else.
     *
     * @return non-empty-string
     *
     * @throws McpException
     */
    public function mark(): string
    {
        return $this->list(['limit' => 0])->cursor;
    }

    /**
     * One wait call.
     *
     * @param array<non-empty-string, mixed> $arguments With `since`.
     * @param float $timeout Seconds, 0 to 50.
     *
     * @return WaitResult<T>
     *
     * @throws McpException
     */
    public function wait(array $arguments, int $count, float $timeout): WaitResult
    {
        return $this->waitAndAnswer($arguments, $count, $timeout)[0];
    }

    /**
     * One wait call, and the answer it came in, for the fields a stream adds to a wait result.
     *
     * @param array<non-empty-string, mixed> $arguments With `since`.
     * @param float $timeout Seconds, 0 to 50.
     *
     * @return array{WaitResult<T>, array<array-key, mixed>}
     *
     * @throws McpException
     */
    public function waitAndAnswer(array $arguments, int $count, float $timeout): array
    {
        $answer = $this->client->structured(
            $this->stream->wait,
            $arguments + ['count' => $count, 'timeout' => $timeout],
            $timeout + Limits::SCAN,
        );
        [$items, $cursor, $hasMore] = $this->read($answer, $this->stream->wait);
        $timedOut = Data::bool($answer, 'timed_out', "the result of `{$this->stream->wait}`");

        return [new WaitResult($items, $cursor, $hasMore, $timedOut), $answer];
    }

    /**
     * Waits until `$count` distinct items passed `$until`, in calls that each wait for the items still missing.
     *
     * Every new version of an item goes through `$until` again: passing, it takes the place of the older version
     * among the matched items; failing, the item moves to the rejected ones.
     *
     * Past the deadline, the calls go on with `timeout: 0` and the largest `count` while an answer brings items and
     * `has_more`: the stored matches are read, not waited for. An answer of no items with `has_more`, a check the
     * server's time limit cut, gets one more call. The overrun is at most the call in flight at the deadline, plus
     * the client's timeout of reading on, plus one server check of the last call started within it.
     *
     * @template R of object
     *
     * @param array<non-empty-string, mixed> $arguments The filter, without `since`.
     * @param non-empty-string $since
     * @param positive-int $count
     * @param float $timeout Seconds; a soft deadline for the whole wait.
     * @param string $filter The filter as the message of a timeout names it.
     * @param \Closure(T): (R|null) $resolve What `$until` gets and the wait returns for a listed item, as the tree of
     *        a trace row; null drops the item, an earlier version included, as a trace gone before it was read.
     * @param \Closure(R): string $line One line about a resolved item, for the message of a timeout.
     * @param (\Closure(R): bool)|null $until
     *
     * @return list<R>
     *
     * @throws WaitTimeout<R>
     * @throws McpException
     */
    public function waitFor(
        array $arguments,
        string $since,
        int $count,
        float $timeout,
        string $filter,
        \Closure $resolve,
        \Closure $line,
        ?\Closure $until = null,
    ): array {
        $deadline = \microtime(true) + $timeout;
        /** @var array<string, R> $matched */
        $matched = [];
        /** @var array<string, R> $rejected */
        $rejected = [];
        /** @param T $item */
        $take = function (object $item, string $key) use (
            $resolve,
            $until,
            &$matched,
            &$rejected,
            $timeout,
            $count,
            $since,
            $filter,
            $line,
        ): void {
            try {
                $resolved = $resolve($item);
            } catch (ConnectionFailed $connectionFailed) {
                throw $this->timedOut($connectionFailed, $timeout, $count, $since, $filter, $matched, $rejected, $line);
            }

            if ($resolved === null) {
                unset($matched[$key], $rejected[$key]);
            } elseif (!$until instanceof \Closure || $until($resolved)) {
                unset($rejected[$key]);
                $matched[$key] = $resolved;
            } else {
                unset($matched[$key]);
                $rejected[$key] = $resolved;
            }
        };
        $cursor = $since;
        $followUp = false;
        while (true) {
            $wait = \min(\max(0.0, $deadline - \microtime(true)), Limits::WAIT);
            // Before the deadline a call waits for the items still missing; past it, it reads as many as it may
            $missing = $wait > 0.0 ? $count - \count($matched) : $this->stream->maxCount;
            $arguments['since'] = $cursor;
            // A request of the wait that hits its HTTP timeout ends the wait; a call made by `$until` is the caller's
            try {
                $answer = $this->client->structured(
                    $this->stream->wait,
                    $arguments + ['count' => \min($missing, $this->stream->maxCount), 'timeout' => $wait],
                    $wait + Limits::SCAN,
                );
            } catch (ConnectionFailed $e) {
                throw $this->timedOut($e, $timeout, $count, $since, $filter, $matched, $rejected, $line);
            }

            [$items, $cursor, $hasMore] = $this->read($answer, $this->stream->wait);
            // A new version of an item seen before always goes through `$until`; a new item only while matches are
            // missing, so a read past the deadline resolves no more of them than it needs
            $deferred = [];
            foreach ($items as $item) {
                $key = ($this->stream->key)($item);
                if (\count($matched) >= $count && !isset($matched[$key]) && !isset($rejected[$key])) {
                    $deferred[] = $item;
                    continue;
                }

                $take($item, $key);
            }

            foreach ($deferred as $item) {
                if (\count($matched) >= $count) {
                    break;
                }

                $take($item, ($this->stream->key)($item));
            }

            if (\count($matched) >= $count) {
                return \array_slice(\array_values($matched), 0, $count);
            }

            $now = \microtime(true);
            if ($now >= $deadline) {
                // Items with `has_more`: the count cut the answer, and the rest is stored, read without waiting.
                // No items with `has_more`: the time limit cut the check, which one more call goes on with.
                // A producer faster than the calls would keep them going: the client's timeout bounds the read-on.
                $items === [] or $followUp = false;
                if ($hasMore && ($items !== [] || !$followUp) && $now < $deadline + $this->client->timeout) {
                    $items === [] and $followUp = true;
                    continue;
                }

                throw $this->timeout($timeout, $count, $since, $filter, $matched, $rejected, $line);
            }
        }
    }

    /**
     * @template I of object
     *
     * @param array<array-key, I> $items
     * @param \Closure(I): string $line
     */
    private function lines(string $title, array $items, \Closure $line): string
    {
        if ($items === []) {
            return '';
        }

        $text = $title === '' ? '' : "\n{$title}:";
        foreach ($items as $item) {
            $text .= "\n  - " . \str_replace(["\r", "\n"], ' ', $line($item));
        }

        return $text;
    }

    private function seconds(float $seconds): string
    {
        return \rtrim(\rtrim(\number_format($seconds, 3, '.', ''), '0'), '.');
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return Page<T>
     *
     * @throws McpException
     */
    private function list(array $arguments): Page
    {
        return $this->pageAndAnswer($arguments)[0];
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @return array{list<T>, non-empty-string, bool}
     *
     * @throws McpException
     */
    private function read(array $answer, string $tool): array
    {
        $where = "the result of `{$tool}`";
        $cursor = Data::string($answer, 'cursor', $where);
        $cursor === '' and throw new ProtocolError("`{$tool}` returned an empty cursor.");

        return [
            ($this->stream->models)(Data::objects($answer, $this->stream->items, $where)),
            $cursor,
            Data::bool($answer, 'has_more', $where),
        ];
    }

    /**
     * A request that got no answer in time ends the wait; any other connection failure is rethrown.
     *
     * @template R of object
     *
     * @param array<string, R> $matched
     * @param array<string, R> $rejected
     * @param \Closure(R): string $line
     *
     * @return WaitTimeout<R>
     *
     * @throws ConnectionFailed
     */
    private function timedOut(
        ConnectionFailed $e,
        float $timeout,
        int $count,
        string $since,
        string $filter,
        array $matched,
        array $rejected,
        \Closure $line,
    ): WaitTimeout {
        $e->timedOut or throw $e;

        return $this->timeout($timeout, $count, $since, $filter, $matched, $rejected, $line, $e);
    }

    /**
     * @template R of object
     *
     * @param array<string, R> $matched
     * @param array<string, R> $rejected
     * @param \Closure(R): string $line
     *
     * @return WaitTimeout<R>
     */
    private function timeout(
        float $timeout,
        int $count,
        string $since,
        string $filter,
        array $matched,
        array $rejected,
        \Closure $line,
        ?\Throwable $previous = null,
    ): WaitTimeout {
        $message = \sprintf(
            'Waited %s s for %d %s matching %s since the cursor %s: %d matched',
            $this->seconds($timeout),
            $count,
            $this->stream->noun,
            $filter,
            $since,
            \count($matched),
        );
        $message .= $rejected === [] ? '.' : \sprintf(', %d turned down by `until`.', \count($rejected));
        !$previous instanceof \Throwable or $message .= ' The last call got no answer in time: ' . $previous->getMessage();
        $message .= $this->lines('Matched', $matched, $line) . $this->lines('Turned down by `until`', $rejected, $line);

        return new WaitTimeout(
            $message,
            $timeout,
            \array_values($matched),
            \array_values($rejected),
            fn(): string => $this->describe($since),
            $previous,
        );
    }

    /**
     * One page of the whole stream since the mark, without the filter.
     */
    private function describe(string $since): string
    {
        try {
            $answer = $this->client->structured(
                $this->stream->list,
                ['since' => $since, 'limit' => self::DESCRIBE_LIMIT],
                Limits::SCAN,
            );
            [$items, , $hasMore] = $this->read($answer, $this->stream->list);
        } catch (McpException $mcpException) {
            return "Reading the {$this->stream->noun} since the mark failed: {$mcpException->getMessage()}";
        }

        if ($items === []) {
            return "No {$this->stream->noun} came since the mark" . ($hasMore ? ' within the time limit of the server.' : '.');
        }

        return \sprintf(
            'Since the mark came%s %d %s, matching or not:%s',
            $hasMore ? ' more than' : '',
            \count($items),
            $this->stream->noun,
            $this->lines('', $items, $this->stream->line),
        );
    }
}
