<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\Tool\EventFilterArguments;

/**
 * A condition of the `spans` argument of `traces_list`: the fields a span of `trace_get` must all match, a
 * string in any case with `*` for any characters, a number an equal number, a list any of its values.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Mcp
 *
 * @psalm-import-type SpanJson from SpanObject
 */
final class SpanCondition
{
    public const FIELDS = ['op', 'description', 'service_name', 'source', 'peer_type', 'is_error', 'attributes'];
    private const CHOICES = [
        'source' => ['sentry', 'otel'],
        'peer_type' => ['db', 'http', 'cache', 'queue', 'unknown'],
    ];

    /**
     * @param array<non-empty-string, non-empty-list<\Closure(scalar): bool>> $fields
     * @param array<non-empty-string, non-empty-list<\Closure(scalar): bool>> $attributes
     */
    private function __construct(
        private readonly array $fields,
        private readonly ?bool $isError,
        private readonly array $attributes,
    ) {}

    /**
     * @return array<non-empty-string, mixed> The property of the input schema.
     */
    public static function schema(): array
    {
        $value = ['anyOf' => [['type' => 'string', 'minLength' => 1], ['type' => 'number']]];
        $match = ['anyOf' => [$value, ['type' => 'array', 'items' => $value, 'minItems' => 1]]];
        $choice = static fn(array $values): array => ['anyOf' => [
            ['type' => 'string', 'enum' => $values],
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $values], 'minItems' => 1],
        ]];
        $condition = [
            'type' => 'object',
            'properties' => [
                'op' => $match,
                'description' => $match,
                'service_name' => $match,
                'source' => $choice(self::CHOICES['source']),
                'peer_type' => $choice(self::CHOICES['peer_type']),
                'is_error' => ['type' => 'boolean'],
                'attributes' => [
                    'type' => 'object',
                    'minProperties' => 1,
                    'additionalProperties' => $match,
                ],
            ],
            'minProperties' => 1,
            'additionalProperties' => false,
        ];

        return [
            'description' => 'Only the traces where each condition is met by a span, every transaction included, the root too; two '
                . 'conditions may be met by the same span. A condition holds fields of a span of `trace_get`, all of '
                . 'which the span must match: `op`, `description` (an OpenTelemetry span\'s name), `service_name`, '
                . '`source` (`sentry`, `otel`), `peer_type` (`db`, `http`, `cache`, `queue`, `unknown`), `is_error` '
                . 'and `attributes`, an object of attribute values. A string matches the whole value in any case, '
                . 'with `*` for any characters; a number an equal number; a list any of its values. Such as '
                . '`[{"op": "http.server", "description": "POST /checkout"}, {"op": "db*", "attributes": '
                . '{"db.system": "mysql"}}]`.',
            'anyOf' => [$condition, ['type' => 'array', 'items' => $condition, 'minItems' => 1]],
        ];
    }

    /**
     * Reads the `spans` argument.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @return list<self> Empty without the argument.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArguments(array $arguments): array
    {
        /** @var mixed $spans */
        $spans = $arguments['spans'] ?? null;
        if ($spans === null) {
            return [];
        }

        $message = '`spans` must be a condition, an object of span fields such as `{"op": "db*"}`, or a non-empty '
            . 'list of them.';
        \is_array($spans) && $spans !== [] or throw new \InvalidArgumentException($message);
        $conditions = \array_is_list($spans) ? $spans : [$spans];
        $result = [];
        /** @var mixed $condition */
        foreach ($conditions as $condition) {
            \is_array($condition) && $condition !== [] && !\array_is_list($condition)
                or throw new \InvalidArgumentException($message);
            $result[] = self::parse($condition);
        }

        return $result;
    }

    /**
     * @param SpanJson $span
     */
    public function matches(array $span): bool
    {
        if ($this->isError !== null && $span['is_error'] !== $this->isError) {
            return false;
        }

        foreach ($this->fields as $name => $checks) {
            if (!self::any($span[$name] ?? null, $checks)) {
                return false;
            }
        }

        foreach ($this->attributes as $name => $checks) {
            if (!self::any($span['attributes'][$name] ?? null, $checks)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param non-empty-list<\Closure(scalar): bool> $checks
     */
    private static function any(mixed $value, array $checks): bool
    {
        /** @var mixed $item */
        foreach (\is_array($value) && \array_is_list($value) ? $value : [$value] as $item) {
            if (!\is_scalar($item)) {
                continue;
            }

            foreach ($checks as $check) {
                if ($check($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $condition
     *
     * @throws \InvalidArgumentException
     */
    private static function parse(array $condition): self
    {
        $fields = $attributes = [];
        $isError = null;
        /** @var mixed $value */
        foreach ($condition as $name => $value) {
            $name = (string) $name;
            switch ($name) {
                case 'is_error':
                    \is_bool($value) or throw new \InvalidArgumentException('`spans.is_error` must be a boolean.');
                    $isError = $value;
                    break;
                case 'attributes':
                    \is_array($value) && $value !== [] && !\array_is_list($value) or throw new \InvalidArgumentException(
                        '`spans.attributes` must be an object of at least one attribute name and value, such as '
                        . '`{"db.system": "mysql"}`.',
                    );
                    /** @var mixed $expected */
                    foreach ($value as $attribute => $expected) {
                        $attribute = (string) $attribute;
                        $attribute === '' and throw new \InvalidArgumentException(
                            'An attribute name in `spans.attributes` is empty.',
                        );
                        $attributes[$attribute] = self::checks("spans.attributes.$attribute", $expected);
                    }
                    break;
                case 'op':
                case 'description':
                case 'service_name':
                case 'source':
                case 'peer_type':
                    $fields[$name] = self::checks("spans.$name", $value, self::CHOICES[$name] ?? null);
                    break;
                default:
                    throw new \InvalidArgumentException(\sprintf(
                        'Unknown field `%s` in `spans`; a condition takes: `%s`.',
                        $name,
                        \implode('`, `', self::FIELDS),
                    ));
            }
        }

        return new self($fields, $isError, $attributes);
    }

    /**
     * @param list<non-empty-string>|null $choices The values a field takes, as of `source`.
     *
     * @return non-empty-list<\Closure(scalar): bool>
     *
     * @throws \InvalidArgumentException
     */
    private static function checks(string $name, mixed $value, ?array $choices = null): array
    {
        $values = \is_array($value) ? $value : [$value];
        $valid = $values !== [] && \array_is_list($values) && \array_filter(
            $values,
            static fn(mixed $item): bool => $choices === null
                ? \is_string($item) || \is_int($item) || \is_float($item)
                : \in_array($item, $choices, true),
        ) === $values;
        $valid or throw new \InvalidArgumentException(
            $choices === null
                ? "`$name` must be a string, a number or a non-empty list of them."
                : \sprintf('`%s` must be one of %s, or a non-empty list of them.', $name, \implode(', ', $choices)),
        );
        /** @var non-empty-list<string|int|float> $values */
        \in_array('', $values, true) and throw new \InvalidArgumentException(
            "`$name` has an empty string, which takes nothing: match any value with `*`.",
        );

        return \array_map(EventFilterArguments::check(...), $values);
    }
}
