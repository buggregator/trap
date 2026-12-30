<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

/**
 * The checks of the query builders: a condition that takes nothing fails the call on the server, so it fails at
 * the line that made it instead.
 *
 * @internal
 */
final class Check
{
    /** The largest number the routes take: 18 digits. */
    public const MAX_NUMBER = 999_999_999_999_999_999;

    /**
     * @param list<string> $values
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException
     */
    public static function strings(array $values, string $name): array
    {
        $values === [] and throw new \InvalidArgumentException("`{$name}` takes one value at least.");
        $checked = [];
        foreach ($values as $value) {
            $checked[] = self::string($value, $name);
        }

        return $checked;
    }

    /**
     * @return non-empty-string
     *
     * @throws \InvalidArgumentException
     */
    public static function string(string $value, string $name): string
    {
        $value === '' and throw new \InvalidArgumentException("`{$name}` must not be empty.");
        self::utf8($value, "`{$name}`");

        return $value;
    }

    /**
     * Values of a fixed vocabulary, in any case; returned in lower case, as the server lists them.
     *
     * @param list<string> $values
     * @param non-empty-list<non-empty-string> $allowed
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException
     */
    public static function oneOf(array $values, array $allowed, string $name): array
    {
        $checked = [];
        foreach (self::strings($values, $name) as $value) {
            $lower = \strtolower($value);
            \in_array($lower, $allowed, true) or throw new \InvalidArgumentException(\sprintf(
                '`%s` takes %s; got `%s`.',
                $name,
                \implode(', ', $allowed),
                $value,
            ));
            $checked[] = $lower;
        }

        return $checked;
    }

    /**
     * Words of a search: a search of only spaces or quotes takes nothing.
     *
     * @return non-empty-string
     *
     * @throws \InvalidArgumentException
     */
    public static function words(string $words): string
    {
        $words = self::string($words, 'search');
        // The spaces the server splits words at
        $rest = \preg_replace('/[\s"\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', '', $words);
        $rest === '' and throw new \InvalidArgumentException(
            '`search` holds no words: leave it out to take any text.',
        );

        return $words;
    }

    /**
     * Field conditions, as `where` of events or `attributes` of a span condition: a map of names to match values.
     *
     * @param array<array-key, mixed> $fields
     *
     * @return array<non-empty-string, string|int|float|non-empty-list<string|int|float>>
     *
     * @throws \InvalidArgumentException
     */
    public static function where(array $fields, string $name = 'where'): array
    {
        $fields === [] and throw new \InvalidArgumentException("`{$name}` takes one field at least.");
        $checked = [];
        /** @var mixed $value */
        foreach ($fields as $field => $value) {
            \is_string($field) && $field !== '' or throw new \InvalidArgumentException(
                "`{$name}` takes a map of field names to values.",
            );
            self::utf8($field, "`{$name}` field name");
            $checked[$field] = self::match($value, "{$name}.{$field}");
        }

        return $checked;
    }

    /**
     * A match value: a non-empty string, where `*` stands for any characters, or a number; or a non-empty list of
     * them.
     *
     * @return string|int|float|non-empty-list<string|int|float>
     *
     * @throws \InvalidArgumentException
     */
    public static function match(mixed $value, string $name): string|int|float|array
    {
        if (!\is_array($value)) {
            return self::value($value, $name);
        }

        $value === [] || !\array_is_list($value) and throw new \InvalidArgumentException(
            "`{$name}` takes a value or a non-empty list of values.",
        );
        $list = [];
        /** @var mixed $item */
        foreach ($value as $item) {
            $list[] = self::value($item, $name);
        }

        return $list;
    }

    /**
     * @param int $max {@see self::MAX_NUMBER} for no upper bound but the one of the routes.
     *
     * @throws \InvalidArgumentException
     */
    public static function range(int $value, int $min, int $max, string $name): int
    {
        $value >= $min && $value <= $max or throw new \InvalidArgumentException(
            $max === self::MAX_NUMBER
                ? "`{$name}` takes {$min} or more, got {$value}."
                : "`{$name}` takes {$min} to {$max}, got {$value}.",
        );

        return $value;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function value(mixed $value, string $name): string|int|float
    {
        \is_string($value) || \is_int($value) || \is_float($value) && \is_finite($value)
            or throw new \InvalidArgumentException(\sprintf(
                '`%s` takes a string or a number, got %s.',
                $name,
                \get_debug_type($value),
            ));
        $value === '' and throw new \InvalidArgumentException(
            "`{$name}` has an empty string, which takes nothing: match any value with `*`.",
        );
        \is_string($value) and self::utf8($value, "`{$name}`");

        return $value;
    }

    /**
     * JSON, of the call and of the message of a wait that runs out, takes UTF-8 only.
     *
     * @throws \InvalidArgumentException
     */
    private static function utf8(string $value, string $what): void
    {
        \preg_match('//u', $value) === 1 or throw new \InvalidArgumentException("{$what} is not valid UTF-8.");
    }
}
