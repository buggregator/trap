<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * One {@see Reader::waitFor()}: what it waits for, and the items so far, matched or turned down by `until`.
 *
 * Each item keeps the row it was listed as beside what it resolved to: the message of a timeout names the rows, as
 * the stream lines them.
 *
 * @template T of object
 * @template R of object
 *
 * @internal
 */
final class WaitState
{
    /** @var array<string, array{T, R}> */
    private array $matched = [];

    /** @var array<string, array{T, R}> */
    private array $rejected = [];

    /**
     * @param positive-int $count
     * @param float $timeout Seconds.
     * @param non-empty-string $since
     * @param string $filter The filter as the message of a timeout names it.
     * @param (\Closure(R): bool)|null $until
     */
    public function __construct(
        public readonly int $count,
        public readonly float $timeout,
        public readonly string $since,
        public readonly string $filter,
        private readonly ?\Closure $until,
    ) {}

    public function isMet(): bool
    {
        return \count($this->matched) >= $this->count;
    }

    public function missing(): int
    {
        return $this->count - \count($this->matched);
    }

    public function isMatched(string $key): bool
    {
        return isset($this->matched[$key]);
    }

    /**
     * A new version of an item: passing `until`, it takes the place of an older one among the matched items;
     * failing, the item moves to the rejected ones; resolved to null, it leaves both.
     *
     * @param T $row
     * @param R|null $resolved
     */
    public function put(string $key, object $row, ?object $resolved): void
    {
        if ($resolved === null) {
            unset($this->matched[$key], $this->rejected[$key]);
        } elseif (!$this->until instanceof \Closure || ($this->until)($resolved)) {
            unset($this->rejected[$key]);
            $this->matched[$key] = [$row, $resolved];
        } else {
            unset($this->matched[$key]);
            $this->rejected[$key] = [$row, $resolved];
        }
    }

    /**
     * @return list<R>
     */
    public function matched(): array
    {
        return \array_values(\array_map(static fn(array $item): object => $item[1], $this->matched));
    }

    /**
     * @return list<R>
     */
    public function rejected(): array
    {
        return \array_values(\array_map(static fn(array $item): object => $item[1], $this->rejected));
    }

    /**
     * @return list<T>
     */
    public function matchedRows(): array
    {
        return \array_values(\array_map(static fn(array $item): object => $item[0], $this->matched));
    }

    /**
     * @return list<T>
     */
    public function rejectedRows(): array
    {
        return \array_values(\array_map(static fn(array $item): object => $item[0], $this->rejected));
    }
}
