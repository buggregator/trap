<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * The checks of the query builders: a condition that takes nothing fails the call on the server, so it fails at
 * the line that made it instead.
 *
 * @see spec/mcp/conventions.md#arguments
 *
 * @internal
 */
final class Check
{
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
     * A field condition: a non-empty string, where `*` stands for any characters, or a number; or a non-empty list
     * of them.
     *
     * @param array<array-key, mixed> $fields
     *
     * @return array<non-empty-string, string|int|float|non-empty-list<string|int|float>>
     *
     * @throws \InvalidArgumentException
     */
    public static function where(array $fields): array
    {
        $fields === [] and throw new \InvalidArgumentException('`where` takes one field at least.');
        $checked = [];
        /** @var mixed $value */
        foreach ($fields as $field => $value) {
            \is_string($field) && $field !== '' or throw new \InvalidArgumentException(
                '`where` takes a map of field names to values.',
            );
            self::utf8($field, '`where` field name');
            if (\is_array($value)) {
                $value === [] || !\array_is_list($value) and throw new \InvalidArgumentException(
                    "`where` takes a non-empty list of values for `{$field}`.",
                );
                $list = [];
                /** @var mixed $item */
                foreach ($value as $item) {
                    $list[] = self::value($item, $field);
                }
                $checked[$field] = $list;
                continue;
            }

            $checked[$field] = self::value($value, $field);
        }

        return $checked;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function range(int $value, int $min, int $max, string $name): int
    {
        $value >= $min && $value <= $max or throw new \InvalidArgumentException(
            "`{$name}` takes {$min} to {$max}, got {$value}.",
        );

        return $value;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function value(mixed $value, string $field): string|int|float
    {
        \is_string($value) || \is_int($value) || \is_float($value) && \is_finite($value)
            or throw new \InvalidArgumentException(\sprintf(
                '`where` takes a string or a number for `%s`, got %s.',
                $field,
                \get_debug_type($value),
            ));
        $value === '' and throw new \InvalidArgumentException(
            "`where` has an empty string for `{$field}`, which takes nothing: match any value with `*`.",
        );
        \is_string($value) and self::utf8($value, "`where` value of `{$field}`");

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
