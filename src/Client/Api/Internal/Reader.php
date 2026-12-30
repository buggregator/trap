<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

use Buggregator\Trap\Client\Api\Exception\ApiException;
use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Exception\ScanIncomplete;
use Buggregator\Trap\Client\Api\Exception\WaitTimeout;
use Buggregator\Trap\Client\Api\Page;
use Buggregator\Trap\Client\Api\WaitResult;

/**
 * The terminal methods every stream shares: pages, the whole stream, the first item, the cursor of now and waits.
 *
 * The arguments it takes are the query's own, with durations already fixed as timestamps; it adds `since`, `limit`,
 * `order`, `count` and `timeout` as each call needs them, and the stream turns them into the parameters of its routes.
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
     * The cursor of now of `GET /api/events/cursor`, of every stream: it holds the place in all the stores.
     *
     * @return non-empty-string
     *
     * @throws ApiException
     */
    public static function cursorOfNow(Caller $client): string
    {
        $answer = $client->json('GET', '/api/events/cursor');
        $cursor = Data::string($answer, 'cursor', 'the answer of `GET /api/events/cursor`');
        $cursor === '' and throw new ProtocolError('`GET /api/events/cursor` answered an empty cursor.');

        return $cursor;
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return Page<T>
     *
     * @throws ApiException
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
     * @throws ApiException
     */
    public function pageAndAnswer(array $arguments): array
    {
        $answer = $this->listAnswer($arguments);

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
     * @throws ApiException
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
     * @throws ApiException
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
                    "`GET {$this->stream->list}` in newest order got only pages cut by the server's time limit within "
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
     * The cursor of now, of every stream.
     *
     * @return non-empty-string
     *
     * @throws ApiException
     */
    public function mark(): string
    {
        return self::cursorOfNow($this->client);
    }

    /**
     * One wait call.
     *
     * @param array<non-empty-string, mixed> $arguments With `since`.
     * @param float $timeout Seconds, 0 to 50.
     *
     * @return WaitResult<T>
     *
     * @throws ApiException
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
     * @throws ApiException
     */
    public function waitAndAnswer(array $arguments, int $count, float $timeout): array
    {
        [$items, $cursor, $hasMore, $timedOut, $answer] = $this->exchange($arguments, $count, $timeout);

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
     * @param (\Closure(R): bool)|null $until
     * @param (\Closure(T): (R|null))|null $resolve What `$until` gets and the wait returns for a listed item, as the
     *        tree of a trace row; the item itself without it. Null drops the item, an earlier version included, as
     *        a trace gone before it was read.
     *
     * @return list<R>
     *
     * @throws WaitTimeout<R>
     * @throws ApiException
     */
    public function waitFor(
        array $arguments,
        string $since,
        int $count,
        float $timeout,
        string $filter,
        ?\Closure $until = null,
        ?\Closure $resolve = null,
    ): array {
        $deadline = \microtime(true) + $timeout;
        /** @var WaitState<T, R> $wait */
        $wait = new WaitState($count, $timeout, $since, $filter, $until);
        $cursor = $since;
        $followUp = false;
        while (true) {
            $seconds = \min(\max(0.0, $deadline - \microtime(true)), Limits::WAIT);
            // Before the deadline a call waits for the items still missing; past it, it reads as many as it may
            $missing = $seconds > 0.0 ? $wait->missing() : $this->stream->maxCount;
            $arguments['since'] = $cursor;
            // A request of the wait that hits its HTTP timeout ends the wait; a call made by `$until` is the caller's
            try {
                [$items, $cursor, $hasMore] = $this->exchange($arguments, \min($missing, $this->stream->maxCount), $seconds);
            } catch (ConnectionFailed $e) {
                throw $this->timedOut($wait, $e);
            }

            // A new version of a match always goes through `$until`, as it may take the match back; any other item
            // only while matches are missing, so a read past the deadline resolves no more of them than it needs
            $deferred = [];
            foreach ($items as $item) {
                $key = ($this->stream->key)($item);
                if ($wait->isMet() && !$wait->isMatched($key)) {
                    $deferred[] = $item;
                    continue;
                }

                $this->take($wait, $item, $key, $resolve);
            }

            foreach ($deferred as $item) {
                if ($wait->isMet()) {
                    break;
                }

                $this->take($wait, $item, ($this->stream->key)($item), $resolve);
            }

            if ($wait->isMet()) {
                return \array_slice($wait->matched(), 0, $count);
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

                throw $this->timeout($wait);
            }
        }
    }

    /**
     * A line cut to 200 characters: a log line's body may hold a whole stack trace.
     */
    private function cut(string $line): string
    {
        return \preg_match('/^.{200}(?=.)/su', $line, $match) === 1 ? $match[0] . '…' : $line;
    }

    /**
     * @param list<T> $items
     */
    private function lines(string $title, array $items): string
    {
        if ($items === []) {
            return '';
        }

        $text = $title === '' ? '' : "\n{$title}:";
        foreach ($items as $item) {
            $text .= "\n  - " . $this->cut(\str_replace(["\r", "\n"], ' ', ($this->stream->line)($item)));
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
     * @throws ApiException
     */
    private function list(array $arguments): Page
    {
        return $this->pageAndAnswer($arguments)[0];
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return array<array-key, mixed>
     *
     * @throws ApiException
     */
    private function listAnswer(array $arguments): array
    {
        return $this->client->json('GET', $this->stream->list, ($this->stream->parameters)($arguments, false), null, Limits::SCAN);
    }

    /**
     * One wait: the items, the cursor, `has_more`, whether it ran out, and the answer. A wait of no time reads the
     * list, oldest first, up to `$count`: the routes of the waits take none.
     *
     * @param array<non-empty-string, mixed> $arguments With `since`.
     * @param int $count 1 or more.
     *
     * @return array{list<T>, non-empty-string, bool, bool, array<array-key, mixed>}
     *
     * @throws ApiException
     */
    private function exchange(array $arguments, int $count, float $seconds): array
    {
        if ($seconds <= 0.0) {
            $answer = $this->listAnswer(['limit' => $count] + $arguments);
            [$items, $cursor, $hasMore] = $this->read($answer, $this->stream->list);

            return [$items, $cursor, $hasMore, \count($items) < $count, $answer];
        }

        [$answer, $timedOut] = $this->client->wait(
            $this->stream->wait,
            ($this->stream->parameters)($arguments + ['count' => $count, 'timeout' => $seconds], true),
            $seconds + Limits::SCAN,
        );

        return [...$this->read($answer, $this->stream->wait), $timedOut, $answer];
    }

    /**
     * The items, `meta.cursor` and `meta.has_more` of an answer.
     *
     * @param array<array-key, mixed> $answer
     *
     * @return array{list<T>, non-empty-string, bool}
     *
     * @throws ApiException
     */
    private function read(array $answer, string $route): array
    {
        $where = "the answer of `GET {$route}`";
        $meta = Data::array($answer, 'meta', $where);
        $cursor = Data::string($meta, 'cursor', "`meta` of {$where}");
        $cursor === '' and throw new ProtocolError("`GET {$route}` answered an empty cursor.");

        return [
            ($this->stream->models)(Data::objects($answer, 'data', $where)),
            $cursor,
            Data::bool($meta, 'has_more', "`meta` of {$where}"),
        ];
    }

    /**
     * @template R of object
     *
     * @param WaitState<T, R> $wait
     * @param T $item
     * @param (\Closure(T): (R|null))|null $resolve
     *
     * @throws WaitTimeout<R>
     * @throws ApiException
     */
    private function take(WaitState $wait, object $item, string $key, ?\Closure $resolve): void
    {
        try {
            /** @var R|null $resolved */
            $resolved = $resolve instanceof \Closure ? $resolve($item) : $item;
        } catch (ConnectionFailed $connectionFailed) {
            throw $this->timedOut($wait, $connectionFailed);
        }

        $wait->put($key, $item, $resolved);
    }

    /**
     * A request that got no answer in time ends the wait; any other connection failure is rethrown.
     *
     * @template R of object
     *
     * @param WaitState<T, R> $wait
     *
     * @return WaitTimeout<R>
     *
     * @throws ConnectionFailed
     */
    private function timedOut(WaitState $wait, ConnectionFailed $e): WaitTimeout
    {
        $e->timedOut or throw $e;

        return $this->timeout($wait, $e);
    }

    /**
     * @template R of object
     *
     * @param WaitState<T, R> $wait
     *
     * @return WaitTimeout<R>
     */
    private function timeout(WaitState $wait, ?\Throwable $previous = null): WaitTimeout
    {
        $matched = $wait->matched();
        $rejected = $wait->rejected();
        $message = \sprintf(
            'Waited %s s for %d %s matching %s since the cursor %s: %d matched',
            $this->seconds($wait->timeout),
            $wait->count,
            $this->stream->noun,
            $wait->filter,
            $wait->since,
            \count($matched),
        );
        $message .= $rejected === [] ? '.' : \sprintf(', %d turned down by `until`.', \count($rejected));
        !$previous instanceof \Throwable or $message .= ' The last call got no answer in time: ' . $previous->getMessage();
        $message .= $this->lines('Matched', $wait->matchedRows())
            . $this->lines('Turned down by `until`', $wait->rejectedRows());
        return new WaitTimeout(
            $message,
            $wait->timeout,
            $matched,
            $rejected,
            fn(): string => $this->describe($wait->since),
            $previous,
        );
    }

    /**
     * One page of the whole stream since the mark, without the filter.
     */
    private function describe(string $since): string
    {
        try {
            $answer = $this->listAnswer(['since' => $since, 'limit' => self::DESCRIBE_LIMIT]);
            [$items, , $hasMore] = $this->read($answer, $this->stream->list);
        } catch (ApiException $apiException) {
            return "Reading the {$this->stream->noun} since the mark failed: {$apiException->getMessage()}";
        }

        if ($items === []) {
            return "No {$this->stream->noun} came since the mark" . ($hasMore ? ' within the time limit of the server.' : '.');
        }

        return \sprintf(
            'Since the mark came%s %d %s, matching or not:%s',
            $hasMore ? ' more than' : '',
            \count($items),
            $this->stream->noun,
            $this->lines('', $items),
        );
    }
}
