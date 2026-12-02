<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * A replace key: an event with one updates the stored event of the same project, type and key in place,
 * see {@see EventStore::add()}. As Buggregator Server 2.17 takes it.
 *
 * @internal
 */
final class ReplaceKey
{
    /** HTTP and mail header that carries the key. */
    public const HEADER = 'X-Buggregator-Replace-Key';

    /** Bytes of a key at most: a longer one is cut. */
    public const MAX_BYTES = 200;

    /**
     * @return non-empty-string|null The key trimmed and cut to {@see self::MAX_BYTES}; null when the value is not
     *         a string or is blank.
     */
    public static function of(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }

        $key = \mb_strcut(\trim($value), 0, self::MAX_BYTES, 'UTF-8');
        return $key === '' ? null : $key;
    }

    /**
     * Only `true` makes an event sticky: `"yes"` or `1` does not.
     */
    public static function isSticky(mixed $value): bool
    {
        return $value === true;
    }
}
