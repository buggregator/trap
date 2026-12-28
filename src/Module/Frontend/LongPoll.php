<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The long poll of the wait endpoints of the HTTP API, as Buggregator Server answers `GET /api/events/wait`:
 * `count` items, `timeout` to wait for them, `408` on it. A wait refuses a parameter it does not know and an empty
 * one: read as absent, either would widen what the test sees, and it could pass on the wrong items.
 *
 * @internal
 */
final class LongPoll
{
    public const DEFAULT_TIMEOUT = 15.0;
    public const MAX_TIMEOUT = 60.0;
    public const MAX_COUNT = 100;

    /**
     * @param array<non-empty-string, list<string>> $params Of {@see EventQuery::params()}.
     * @param list<non-empty-string> $names
     * @param list<non-empty-string> $filters Names that also take `not.` before them.
     *
     * @throws \InvalidArgumentException
     */
    public static function check(array $params, array $names, array $filters = []): void
    {
        foreach ($params as $name => $values) {
            $filter = \str_starts_with($name, 'not.') ? \substr($name, 4) : $name;
            \in_array($name, $names, true) || \in_array($filter, $filters, true)
                or throw new \InvalidArgumentException("{$name}: unknown parameter");

            foreach ($values as $value) {
                // Else no word of it would be searched for
                \preg_match('//u', $value) === 1 or throw new \InvalidArgumentException("{$name}: not UTF-8");
                self::blank($value) and throw new \InvalidArgumentException("{$name}: empty, leave it out instead");
                [$tag, $tagValue] = \explode(':', $value, 2) + [1 => ''];
                $filter === 'tag' && (self::blank($tag) || self::blank($tagValue))
                    and throw new \InvalidArgumentException(\sprintf('%s: "%s" is not name:value', $name, $value));
            }
        }
    }

    /**
     * Whether a value is blank as a filter reads it: of no character but spaces of any script and NUL bytes, which
     * the reading drops.
     */
    public static function blank(string $value): bool
    {
        // `\s` takes a line break, at the end too
        return \preg_match('/^[\s\x00]*$/u', $value) === 1;
    }

    /**
     * Refuses a parameter given more than once, for a wait whose parameters each take one value: else one of the
     * values would be dropped.
     *
     * @param array<non-empty-string, list<string>> $params Of {@see EventQuery::params()}.
     *
     * @throws \InvalidArgumentException
     */
    public static function once(array $params): void
    {
        foreach ($params as $name => $values) {
            \count($values) === 1 or throw new \InvalidArgumentException("{$name}: given more than once");
        }
    }

    /**
     * @return float Seconds: `15s`, `500ms`, `1m` or plain seconds, at most {@see self::MAX_TIMEOUT}.
     *
     * @throws \InvalidArgumentException
     */
    public static function timeout(?string $value): float
    {
        if ($value === null) {
            return self::DEFAULT_TIMEOUT;
        }

        $units = ['ms' => 0.001, 's' => 1.0, 'm' => 60.0, 'h' => 3600.0];
        // Trimmed: no line break before the end
        $duration = '/^(?<number>\d+(?:\.\d+)?|\.\d+)(?<unit>ms|s|m|h)?$/';
        if (\preg_match($duration, \trim($value), $m) !== 1 || \floatval($m['number']) <= 0) {
            throw new \InvalidArgumentException('timeout: a duration like "15s" or "500ms"');
        }

        return \min(\floatval($m['number']) * $units[$m['unit'] ?? 's'], self::MAX_TIMEOUT);
    }

    /**
     * @return int<1, 100>|null Null when not given: the answer is the one item.
     *
     * @throws \InvalidArgumentException
     */
    public static function count(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!\ctype_digit($value) || \intval($value) < 1 || \intval($value) > self::MAX_COUNT) {
            throw new \InvalidArgumentException(\sprintf('count: a number from 1 to %d', self::MAX_COUNT));
        }

        /** @var int<1, 100> */
        return \intval($value);
    }

    /**
     * Looks for the items each time the stores change, and between the looks lets the other requests run: the
     * request handler runs in a fiber of its own. Outside a fiber it looks once.
     *
     * @template T
     *
     * @param \Closure(): string $state What changes with every change of the stores the items come from.
     * @param \Closure(int<1, 100>): list<T> $find The matching items, as many as it is given or more; the wait ends
     *        once there are that many.
     * @param int<1, 100> $count
     * @param \Closure(): int|null $clock Nanoseconds of a monotonic clock; `hrtime()` by default.
     *
     * @return list<T> What `$find` gave last: `$count` items or more; fewer on the timeout or when the client is gone.
     */
    public static function wait(
        \Closure $state,
        \Closure $find,
        int $count,
        float $timeout,
        ?ServerRequestInterface $request,
        ?\Closure $clock = null,
    ): array {
        $clock ??= static fn(): int => \hrtime(true);
        /** @var mixed $disconnected */
        $disconnected = $request?->getAttribute(Middleware::DISCONNECTED);
        $deadline = $clock() + \intval($timeout * 1e9);
        $seen = null;
        $found = [];
        while (true) {
            $now = $state();
            if ($now !== $seen) {
                $seen = $now;
                $found = $find($count);
                if (\count($found) >= $count) {
                    return $found;
                }
            }

            if (\Fiber::getCurrent() === null
                || $clock() >= $deadline
                || $disconnected instanceof \Closure && $disconnected() === true
            ) {
                return $found;
            }

            \Fiber::suspend();
        }
    }

    /**
     * The `408` of a wait that did not get its items.
     *
     * @param non-empty-string $items What was waited for, as `events`.
     */
    public static function timedOut(int $found, int $count, float $timeout, string $items): Error
    {
        return new Error(\sprintf(
            'timeout: %d of %d matching %s after %ss',
            $found,
            $count,
            $items,
            \rtrim(\rtrim(\sprintf('%.3F', $timeout), '0'), '.'),
        ), 408);
    }
}
