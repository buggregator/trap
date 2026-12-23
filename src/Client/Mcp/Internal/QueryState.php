<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * The state and the checks every query builder shares: `since`, the filter, the times, the order and the limit.
 *
 * A builder is immutable: each method changes a clone. A condition given again throws rather than replacing the
 * first one, which would widen the query.
 *
 * @internal
 */
trait QueryState
{
    /** @var non-empty-string|null */
    private ?string $since = null;

    /** @var array<non-empty-string, mixed> The filter arguments but the times. */
    private array $filter = [];

    private float|string|null $from = null;
    private float|string|null $to = null;
    private bool $newest = false;
    private ?int $limit = null;

    /**
     * @param int<1, max> $maxCount
     *
     * @throws \InvalidArgumentException
     */
    private static function checkWait(int $count, int $maxCount, ?float $timeout): void
    {
        Check::range($count, 1, $maxCount, 'count');
        $timeout === null || $timeout >= 0.0 && $timeout <= Limits::WAIT or throw new \InvalidArgumentException(
            'The timeout of one wait() is 0 to 50 seconds: waitFor() waits longer.',
        );
    }

    /**
     * @psalm-assert positive-int $count
     *
     * @throws \InvalidArgumentException
     */
    private static function checkWaitFor(int $count, ?float $timeout): void
    {
        $count >= 1 or throw new \InvalidArgumentException("`count` takes 1 or more, got {$count}.");
        $timeout === null || $timeout >= 0.0 && \is_finite($timeout) or throw new \InvalidArgumentException(
            'The timeout of waitFor() is 0 seconds or more.',
        );
    }

    /**
     * The filter as the message of a wait that runs out names it.
     *
     * @param array<non-empty-string, mixed> $filter
     */
    private static function describeFilter(array $filter): string
    {
        return $filter === []
            ? 'any filter'
            : \json_encode($filter, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @throws \InvalidArgumentException For an empty cursor.
     */
    private function withSince(string $since): self
    {
        $since === '' and throw new \InvalidArgumentException(
            '`since` must not be empty: take a mark before the code runs, with $mcp->mark().',
        );

        return $this->with(static fn(self $query): string => $query->since = $since);
    }

    /**
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    private function withSearch(string $words): self
    {
        return $this->withFilter('search', Check::words($words));
    }

    /**
     * @throws \LogicException For a query that has a search or a pattern already.
     */
    private function withMatch(string $pattern): self
    {
        $query = $this->withFilter('search', Check::string($pattern, 'match'));
        $query->filter['regex'] = true;

        return $query;
    }

    /**
     * @throws \LogicException For a query that has a `from` already.
     */
    private function withFrom(float|int|\DateTimeInterface|string $time): self
    {
        $time = Time::check($time, 'from');
        $this->from === null or throw $this->alreadySet('from');

        return $this->with(static fn(self $query): float|string => $query->from = $time);
    }

    /**
     * @throws \LogicException For a query that has a `to` already.
     */
    private function withTo(float|int|\DateTimeInterface|string $time): self
    {
        $time = Time::check($time, 'to');
        $this->to === null or throw $this->alreadySet('to');

        return $this->with(static fn(self $query): float|string => $query->to = $time);
    }

    private function withNewest(): self
    {
        return $this->with(static fn(self $query): true => $query->newest = true);
    }

    private function withLimit(int $limit, int $max): self
    {
        $limit = Check::range($limit, 1, $max, 'limit');

        return $this->with(static fn(self $query): int => $query->limit = $limit);
    }

    /**
     * @param \Closure(self): mixed $change
     */
    private function with(\Closure $change): self
    {
        $query = clone $this;
        $change($query);

        return $query;
    }

    /**
     * @param non-empty-string $name
     *
     * @throws \LogicException For a filter the query holds already.
     */
    private function withFilter(string $name, mixed $value): self
    {
        \array_key_exists($name, $this->filter) and throw $this->alreadySet($name === 'search' && isset($this->filter['regex']) ? 'match' : $name);
        $query = clone $this;
        /** @psalm-suppress MixedAssignment */
        $query->filter[$name] = $value;

        return $query;
    }

    private function alreadySet(string $name): \LogicException
    {
        return new \LogicException("The query has `{$name}` already: build a new query for another one.");
    }

    /**
     * @param non-empty-string $terminal As `traces()->wait()`, for the message.
     *
     * @throws \LogicException
     */
    private function refuseState(string $terminal, bool $newest = false, bool $limit = false): void
    {
        $newest && $this->newest and throw new \LogicException("{$terminal} can't send newest().");
        $limit && $this->limit !== null and throw new \LogicException("{$terminal} can't send limit().");
    }

    /**
     * The filter, with a duration of `from` or `to` fixed as the timestamp it counts back to from `$now`.
     *
     * @return array<non-empty-string, mixed>
     */
    private function filterArguments(float $now): array
    {
        $arguments = $this->filter;
        $this->from === null or $arguments['from'] = Time::fix($this->from, $now);
        $this->to === null or $arguments['to'] = Time::fix($this->to, $now);

        return $arguments;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    private function listArguments(float $now): array
    {
        $arguments = $this->filterArguments($now);
        $this->since === null or $arguments['since'] = $this->since;
        $this->newest and $arguments['order'] = 'newest';
        $this->limit === null or $arguments['limit'] = $this->limit;

        return $arguments;
    }
}
