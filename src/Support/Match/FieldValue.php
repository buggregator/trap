<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support\Match;

/**
 * A value a field of an event or a span is matched against, as `where` does.
 *
 * @internal
 */
final class FieldValue
{
    /**
     * A check of a value: a string matches the whole value in any case, with `*` for any characters, a number an
     * equal number.
     *
     * @return \Closure(scalar): bool
     */
    public static function check(int|float|string $expected): \Closure
    {
        if (!\is_string($expected)) {
            return static fn(bool|int|float|string $value): bool => !\is_bool($value)
                && \is_numeric($value)
                && (float) $value === (float) $expected;
        }

        $pattern = Wildcard::compile($expected);

        return static fn(bool|int|float|string $value): bool => $pattern->matches(match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        });
    }
}
