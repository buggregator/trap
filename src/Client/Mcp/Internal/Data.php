<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;

/**
 * Typed reads of a decoded answer: a value of another type than the contract gives is the server's fault.
 *
 * @internal
 */
final class Data
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function string(array $data, string $key, string $where): string
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        \is_string($value) or throw self::invalid($key, 'a string', $where);

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function optionalString(array $data, string $key, string $where): ?string
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        $value === null || \is_string($value) or throw self::invalid($key, 'a string', $where);

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function float(array $data, string $key, string $where): float
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        \is_int($value) || \is_float($value) or throw self::invalid($key, 'a number', $where);

        return (float) $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function optionalFloat(array $data, string $key, string $where): ?float
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        $value === null || \is_int($value) || \is_float($value) or throw self::invalid($key, 'a number', $where);

        return $value === null ? null : (float) $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function optionalInt(array $data, string $key, string $where): ?int
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        $value === null || \is_int($value) or throw self::invalid($key, 'an integer', $where);

        return $value;
    }

    /**
     * An object or a list, or null.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>|null
     *
     * @throws ProtocolError
     */
    public static function optionalArray(array $data, string $key, string $where): ?array
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        $value === null || \is_array($value) or throw self::invalid($key, 'an object or an array', $where);

        return $value;
    }

    /**
     * A list of strings; `[]` when absent.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     *
     * @throws ProtocolError
     */
    public static function strings(array $data, string $key, string $where): array
    {
        $items = [];
        /** @var mixed $item */
        foreach (self::array($data, $key, $where) as $item) {
            \is_string($item) or throw self::invalid($key, 'a list of strings', $where);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function int(array $data, string $key, string $where, ?int $default = null): int
    {
        /** @var mixed $value */
        $value = $data[$key] ?? $default;
        \is_int($value) or throw self::invalid($key, 'an integer', $where);

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ProtocolError
     */
    public static function bool(array $data, string $key, string $where, ?bool $default = null): bool
    {
        /** @var mixed $value */
        $value = $data[$key] ?? $default;
        \is_bool($value) or throw self::invalid($key, 'a boolean', $where);

        return $value;
    }

    /**
     * An object or a list; `[]` when absent.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     *
     * @throws ProtocolError
     */
    public static function array(array $data, string $key, string $where): array
    {
        /** @var mixed $value */
        $value = $data[$key] ?? [];
        \is_array($value) or throw self::invalid($key, 'an object or an array', $where);

        return $value;
    }

    /**
     * A list of objects; `[]` when absent.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws ProtocolError
     */
    public static function objects(array $data, string $key, string $where): array
    {
        $items = [];
        /** @var mixed $item */
        foreach (self::array($data, $key, $where) as $item) {
            \is_array($item) or throw self::invalid($key, 'a list of objects', $where);
            $items[] = $item;
        }

        return $items;
    }

    private static function invalid(string $key, string $type, string $where): ProtocolError
    {
        return new ProtocolError("`{$key}` of {$where} is not {$type}.");
    }
}
