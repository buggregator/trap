<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Internal\Check;

/**
 * One condition of {@see TraceQuery::spans()}: a trace matches when a span of it matches all the fields given.
 *
 * A match value is a non-empty string, matched against the whole field in any case with `*` for any characters, a
 * number, matched by an equal number, or a non-empty list of them, matched when any matches. A span without the
 * field does not match. Every transaction counts as a span here, the root too.
 *
 * ```php
 * new SpanCondition(op: 'db.sql.query', description: 'SELECT * FROM orders*', attributes: ['db.system' => 'mysql']);
 * ```
 *
 * @see spec/mcp/tools/traces_list.md#span-conditions
 */
final class SpanCondition
{
    private const SOURCES = ['sentry', 'otel'];
    private const PEER_TYPES = ['db', 'http', 'cache', 'queue', 'unknown'];
    private const KEYS = ['op', 'description', 'service_name', 'source', 'peer_type', 'is_error', 'attributes'];

    /** @var non-empty-array<non-empty-string, mixed> The condition as the server takes it. */
    private readonly array $fields;

    /**
     * @param string|int|float|list<string|int|float>|null $op The operation, as `db.sql.query`.
     * @param string|int|float|list<string|int|float>|null $description The SQL or the URL of a Sentry span; the name
     *        of an OpenTelemetry span; the name of a transaction.
     * @param string|int|float|list<string|int|float>|null $serviceName
     * @param string|list<string>|null $source `sentry` or `otel`.
     * @param string|list<string>|null $peerType What the span called: `db`, `http`, `cache`, `queue`, `unknown`.
     * @param bool|null $isError `true` for a failed span, `false` for another.
     * @param array<non-empty-string, string|int|float|list<string|int|float>>|null $attributes Each attribute given
     *        must match.
     *
     * @throws \InvalidArgumentException Without a field, or for a value that takes nothing, as an empty string.
     */
    public function __construct(
        string|int|float|array|null $op = null,
        string|int|float|array|null $description = null,
        string|int|float|array|null $serviceName = null,
        string|array|null $source = null,
        string|array|null $peerType = null,
        ?bool $isError = null,
        ?array $attributes = null,
    ) {
        $fields = [];
        $op === null or $fields['op'] = Check::match($op, 'spans.op');
        $description === null or $fields['description'] = Check::match($description, 'spans.description');
        $serviceName === null or $fields['service_name'] = Check::match($serviceName, 'spans.service_name');
        $source === null or $fields['source'] = $this->oneOf($source, self::SOURCES, 'spans.source');
        $peerType === null or $fields['peer_type'] = $this->oneOf($peerType, self::PEER_TYPES, 'spans.peer_type');
        $isError === null or $fields['is_error'] = $isError;
        $attributes === null or $fields['attributes'] = Check::where($attributes, 'spans.attributes');
        $fields === [] and throw new \InvalidArgumentException('A span condition takes one field at least.');

        /** @var non-empty-array<non-empty-string, mixed> $fields */
        $this->fields = $fields;
    }

    /**
     * A condition by the keys of the contract: `op`, `description`, `service_name`, `source`, `peer_type`,
     * `is_error`, `attributes`.
     *
     * @param array<array-key, mixed> $fields
     *
     * @throws \InvalidArgumentException For another key, or a value of another type than the constructor takes.
     */
    public static function fromArray(array $fields): self
    {
        foreach (\array_keys($fields) as $key) {
            \in_array($key, self::KEYS, true) or throw new \InvalidArgumentException(\sprintf(
                'A span condition takes %s; got `%s`.',
                \implode(', ', self::KEYS),
                $key,
            ));
        }

        $match = static function (string $key) use ($fields): string|int|float|array|null {
            /** @var mixed $value */
            $value = $fields[$key] ?? null;
            $value === null || \is_string($value) || \is_int($value) || \is_float($value) || \is_array($value)
                or throw new \InvalidArgumentException("`spans.{$key}` takes a match value, got " . \get_debug_type($value) . '.');

            /** @var string|int|float|list<string|int|float>|null */
            return $value;
        };
        $strings = static function (string $key) use ($fields): string|array|null {
            /** @var mixed $value */
            $value = $fields[$key] ?? null;
            $value === null || \is_string($value) || \is_array($value)
                or throw new \InvalidArgumentException("`spans.{$key}` takes a string or a list, got " . \get_debug_type($value) . '.');

            /** @var string|list<string>|null */
            return $value;
        };
        /** @var mixed $isError */
        $isError = $fields['is_error'] ?? null;
        $isError === null || \is_bool($isError) or throw new \InvalidArgumentException('`spans.is_error` takes one boolean.');
        /** @var mixed $attributes */
        $attributes = $fields['attributes'] ?? null;
        $attributes === null || \is_array($attributes) or throw new \InvalidArgumentException('`spans.attributes` takes a map.');

        /** @var array<non-empty-string, string|int|float|list<string|int|float>>|null $attributes */
        return new self(
            $match('op'),
            $match('description'),
            $match('service_name'),
            $strings('source'),
            $strings('peer_type'),
            $isError,
            $attributes,
        );
    }

    /**
     * @internal
     *
     * @return non-empty-array<non-empty-string, mixed> The condition as the server takes it.
     */
    public function toArray(): array
    {
        return $this->fields;
    }

    /**
     * @param string|array<array-key, mixed> $value
     * @param non-empty-list<non-empty-string> $allowed
     *
     * @return non-empty-string|non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException
     */
    private function oneOf(string|array $value, array $allowed, string $name): string|array
    {
        if (\is_string($value)) {
            return Check::oneOf([$value], $allowed, $name)[0];
        }

        \array_is_list($value) or throw new \InvalidArgumentException("`{$name}` takes a value or a list of values.");
        foreach ($value as $item) {
            \is_string($item) or throw new \InvalidArgumentException("`{$name}` takes strings, got " . \get_debug_type($item) . '.');
        }

        /** @var list<string> $value */
        return Check::oneOf($value, $allowed, $name);
    }
}
